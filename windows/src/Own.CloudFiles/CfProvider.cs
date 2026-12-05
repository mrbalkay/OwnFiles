using System.Collections.Concurrent;
using System.Runtime.CompilerServices;
using System.Runtime.InteropServices;
using Windows.Win32;
using Windows.Win32.Foundation;
using Windows.Win32.Storage.CloudFilters;

namespace Own.CloudFiles;

/// <summary>Hidrasyon isteği: <see cref="Offset"/>/<see cref="Length"/> 4096 bayta hizalı (son blok dosya sonuna kadar).</summary>
public sealed record FetchRequest(string RelPath, string NodeId, long Version, long FileSize, long Offset, long Length);

/// <summary>Hidrasyon verisinin yazıldığı yer (sıralı yazım beklenir).</summary>
public interface IFetchSink
{
    ValueTask WriteAsync(ReadOnlyMemory<byte> data, CancellationToken ct);
}

/// <summary>Yer tutucu sürümü sunucudakinden eski: hidrasyon reddedilir, uzak eşitleme tetiklenir (§4.4).</summary>
public sealed class StalePlaceholderException(string nodeId, long expected, long actual)
    : IOException($"Yer tutucu sürümü eski ({nodeId}: {expected} ≠ {actual})")
{
    public string NodeId { get; } = nodeId;
}

/// <summary>Cloud Files geri çağrılarının iş mantığı (motor tarafı).</summary>
public interface ICfHandler
{
    /// <summary>Veriyi <paramref name="sink"/>'e yazar; istisna → hidrasyon hata koduyla biter.</summary>
    Task FetchAsync(FetchRequest request, IFetchSink sink, CancellationToken ct);
    bool AllowDelete(string relPath, bool isDir);
    /// <param name="to">null = eşitleme kökü dışına.</param>
    bool AllowRename(string from, string? to, bool isDir);
    bool AllowDehydrate(string relPath);
    void OnDeleted(string relPath, bool isDir);
    void OnRenamed(string from, string? to, bool isDir);
    void OnFetchFailed(string relPath, Exception error);
}

/// <summary>
/// <c>CfConnectSyncRoot</c> bağlantısı ve geri çağrıları (§4.4–4.6). Geri çağrı içinde ağ beklenmez: FETCH_DATA ayrı bir göreve
/// alınır ve veri <c>CfExecute(TRANSFER_DATA)</c> ile 4096 hizalı, 1 MB'lık bloklarla aktarılır; her blokta
/// <c>CfReportProviderProgress</c>. Silme/ad değiştirme bildirimleri hemen onaylanır (ya da reddedilir) ve motora tetik gider.
/// Own'un kendi süreci yaptığı işlemler (<c>ProcessId</c>) tetik üretmez.
/// </summary>
public sealed unsafe partial class CfProvider : IDisposable
{
    private const int FlushBlock = 1024 * 1024;

    private readonly string _root;
    private readonly string _volumeRelativeRoot;
    private readonly ICfHandler _handler;
    private readonly ConcurrentDictionary<long, CancellationTokenSource> _fetches = new();
    private readonly CancellationTokenSource _shutdown = new();
    private GCHandle _self;
    private Native.CallbackRegistration* _table;
    private CF_CONNECTION_KEY _key;
    private bool _connected;

    public CfProvider(string root, ICfHandler handler)
    {
        _root = Path.GetFullPath(root).TrimEnd('\\');
        _handler = handler;
        var pathRoot = Path.GetPathRoot(_root) ?? "";
        _volumeRelativeRoot = "\\" + _root[pathRoot.Length..].TrimStart('\\');
    }

    public bool Connected => _connected;

    public static int OwnProcessId { get; } = Environment.ProcessId;

    public void Connect()
    {
        if (_connected) return;
        _self = GCHandle.Alloc(this);
        const int n = 6;
        _table = (Native.CallbackRegistration*)NativeMemory.AllocZeroed((nuint)(sizeof(Native.CallbackRegistration) * n));
        _table[0] = new() { Type = CF_CALLBACK_TYPE.CF_CALLBACK_TYPE_FETCH_DATA, Callback = &OnFetchData };
        _table[1] = new() { Type = CF_CALLBACK_TYPE.CF_CALLBACK_TYPE_CANCEL_FETCH_DATA, Callback = &OnCancelFetchData };
        _table[2] = new() { Type = CF_CALLBACK_TYPE.CF_CALLBACK_TYPE_NOTIFY_DELETE, Callback = &OnNotifyDelete };
        _table[3] = new() { Type = CF_CALLBACK_TYPE.CF_CALLBACK_TYPE_NOTIFY_RENAME, Callback = &OnNotifyRename };
        _table[4] = new() { Type = CF_CALLBACK_TYPE.CF_CALLBACK_TYPE_NOTIFY_DEHYDRATE, Callback = &OnNotifyDehydrate };
        _table[5] = new() { Type = CF_CALLBACK_TYPE.CF_CALLBACK_TYPE_NONE, Callback = null }; // tablo sonu
        CF_CONNECTION_KEY key;
        int hr;
        fixed (char* path = _root)
        {
            hr = Native.CfConnectSyncRoot(path, _table, (void*)GCHandle.ToIntPtr(_self),
                CF_CONNECT_FLAGS.CF_CONNECT_FLAG_REQUIRE_PROCESS_INFO | CF_CONNECT_FLAGS.CF_CONNECT_FLAG_REQUIRE_FULL_FILE_PATH
                | CF_CONNECT_FLAGS.CF_CONNECT_FLAG_BLOCK_SELF_IMPLICIT_HYDRATION, &key);
        }
        if (hr < 0)
        {
            FreeNative();
            throw new CloudFilesException("CfConnectSyncRoot", hr);
        }
        _key = key;
        _connected = true;
    }

    public void Disconnect()
    {
        if (!_connected) return;
        _connected = false;
        _shutdown.Cancel();
        foreach (var cts in _fetches.Values) cts.Cancel();
        PInvoke.CfDisconnectSyncRoot(_key);
        FreeNative();
    }

    private void FreeNative()
    {
        if (_table is not null)
        {
            NativeMemory.Free(_table);
            _table = null;
        }
        if (_self.IsAllocated) _self.Free();
    }

    public void Dispose() => Disconnect();

    /// <summary>Kök düzeyi durum metni (ör. "Eşitleme duraklatıldı"); null = temizle.</summary>
    public void ReportSyncStatus(string? message, bool error)
    {
        if (message is null)
        {
            PInvoke.CfReportSyncStatus(_root, null);
            return;
        }
        // CF_SYNC_STATUS + UTF-16 açıklama (sona eklenmiş, NUL ile)
        var desc = (message + "\0").ToCharArray();
        var size = sizeof(CF_SYNC_STATUS) + desc.Length * sizeof(char);
        var buf = (byte*)NativeMemory.AllocZeroed((nuint)size);
        try
        {
            var st = (CF_SYNC_STATUS*)buf;
            st->StructSize = (uint)size;
            st->Code = error ? 0x80000000u : 0u;
            st->DescriptionOffset = (uint)sizeof(CF_SYNC_STATUS);
            st->DescriptionLength = (uint)(desc.Length * sizeof(char));
            fixed (char* d = desc) Buffer.MemoryCopy(d, buf + sizeof(CF_SYNC_STATUS), size - sizeof(CF_SYNC_STATUS), desc.Length * sizeof(char));
            fixed (char* path = _root) PInvoke.CfReportSyncStatus(path, st);
        }
        finally
        {
            NativeMemory.Free(buf);
        }
    }

    // ================================================================== yol

    /// <summary>Birim göreli yolu ("\Users\a\OwnFiles\x.txt") eşitleme köküne göre yola çevirir; kök dışıysa null.</summary>
    internal string? ToRel(string? volumePath)
    {
        if (string.IsNullOrEmpty(volumePath)) return null;
        var p = volumePath;
        if (p.Length >= 2 && p[1] == ':') p = p[2..]; // sürücü harfli tam yol gelirse
        if (string.Equals(p.TrimEnd('\\'), _volumeRelativeRoot, StringComparison.OrdinalIgnoreCase)) return "";
        var prefix = _volumeRelativeRoot + "\\";
        return p.StartsWith(prefix, StringComparison.OrdinalIgnoreCase) ? p[prefix.Length..].TrimEnd('\\') : null;
    }

    private static string? Str(PCWSTR s) => s.Value is null ? null : new string(s.Value);

    private static CfProvider? From(CF_CALLBACK_INFO* info) =>
        info->CallbackContext is null ? null : GCHandle.FromIntPtr((IntPtr)info->CallbackContext).Target as CfProvider;

    private static bool IsSelf(CF_CALLBACK_INFO* info) =>
        info->ProcessInfo is not null && info->ProcessInfo->ProcessId == (uint)OwnProcessId;

    // ================================================================== geri çağrılar

    [UnmanagedCallersOnly(CallConvs = [typeof(CallConvStdcall)])]
    private static void OnFetchData(CF_CALLBACK_INFO* info, CF_CALLBACK_PARAMETERS* p)
    {
        var self = From(info);
        if (self is null) return;
        var t = new Transfer(info->ConnectionKey, info->TransferKey, info->RequestKey);
        try
        {
            var identity = new ReadOnlySpan<byte>(info->FileIdentity, (int)Math.Min(info->FileIdentityLength, (uint)FileIdentity.MaxLength));
            var id = FileIdentity.Decode(identity);
            var rel = self.ToRel(Str(info->NormalizedPath));
            var fd = p->FetchData;
            var fileSize = info->FileSize;
            var start = fd.RequiredFileOffset / Native.CfBlockSize * Native.CfBlockSize;
            var end = Math.Max(fd.RequiredFileOffset + fd.RequiredLength, fd.OptionalLength > 0 ? fd.OptionalFileOffset + fd.OptionalLength : 0);
            end = Math.Min(fileSize, (end + Native.CfBlockSize - 1) / Native.CfBlockSize * Native.CfBlockSize);
            if (id is null || rel is null || end <= start)
            {
                Fail(t, fd.RequiredFileOffset, fd.RequiredLength, Native.STATUS_CLOUD_FILE_UNSUCCESSFUL);
                return;
            }
            var req = new FetchRequest(rel, id.Value.NodeId, id.Value.Version, fileSize, start, end - start);
            var cts = CancellationTokenSource.CreateLinkedTokenSource(self._shutdown.Token);
            self._fetches[t.TransferKey] = cts;
            _ = Task.Run(() => self.RunFetchAsync(t, req, cts));
        }
        catch (Exception)
        {
            try { Fail(t, p->FetchData.RequiredFileOffset, p->FetchData.RequiredLength, Native.STATUS_CLOUD_FILE_UNSUCCESSFUL); } catch (Exception) { }
        }
    }

    [UnmanagedCallersOnly(CallConvs = [typeof(CallConvStdcall)])]
    private static void OnCancelFetchData(CF_CALLBACK_INFO* info, CF_CALLBACK_PARAMETERS* p)
    {
        try
        {
            var self = From(info);
            if (self is not null && self._fetches.TryRemove(info->TransferKey, out var cts)) cts.Cancel();
        }
        catch (Exception)
        {
        }
    }

    [UnmanagedCallersOnly(CallConvs = [typeof(CallConvStdcall)])]
    private static void OnNotifyDelete(CF_CALLBACK_INFO* info, CF_CALLBACK_PARAMETERS* p)
    {
        var status = Native.STATUS_SUCCESS;
        var t = new Transfer(info->ConnectionKey, info->TransferKey, info->RequestKey);
        try
        {
            var self = From(info);
            var rel = self?.ToRel(Str(info->NormalizedPath));
            var isDir = (p->Delete.Flags & CF_CALLBACK_DELETE_FLAGS.CF_CALLBACK_DELETE_FLAG_IS_DIRECTORY) != 0;
            if (self is not null && rel is not null && !IsSelf(info))
            {
                if (self._handler.AllowDelete(rel, isDir)) self._handler.OnDeleted(rel, isDir);
                else status = Native.STATUS_CLOUD_FILE_ACCESS_DENIED;
            }
        }
        catch (Exception)
        {
            status = Native.STATUS_SUCCESS; // iş mantığı hatası kullanıcının silmesini engellemesin; tam tarama yakalar
        }
        Ack(t, CF_OPERATION_TYPE.CF_OPERATION_TYPE_ACK_DELETE, status);
    }

    [UnmanagedCallersOnly(CallConvs = [typeof(CallConvStdcall)])]
    private static void OnNotifyRename(CF_CALLBACK_INFO* info, CF_CALLBACK_PARAMETERS* p)
    {
        var status = Native.STATUS_SUCCESS;
        var t = new Transfer(info->ConnectionKey, info->TransferKey, info->RequestKey);
        try
        {
            var self = From(info);
            var from = self?.ToRel(Str(info->NormalizedPath));
            var flags = p->Rename.Flags;
            var isDir = (flags & CF_CALLBACK_RENAME_FLAGS.CF_CALLBACK_RENAME_FLAG_IS_DIRECTORY) != 0;
            var targetInScope = (flags & CF_CALLBACK_RENAME_FLAGS.CF_CALLBACK_RENAME_FLAG_TARGET_IN_SCOPE) != 0;
            var to = targetInScope ? self?.ToRel(Str(p->Rename.TargetPath)) : null;
            if (self is not null && from is not null && !IsSelf(info))
            {
                if (self._handler.AllowRename(from, to, isDir)) self._handler.OnRenamed(from, to, isDir);
                else status = Native.STATUS_CLOUD_FILE_ACCESS_DENIED;
            }
        }
        catch (Exception)
        {
            status = Native.STATUS_SUCCESS;
        }
        Ack(t, CF_OPERATION_TYPE.CF_OPERATION_TYPE_ACK_RENAME, status);
    }

    [UnmanagedCallersOnly(CallConvs = [typeof(CallConvStdcall)])]
    private static void OnNotifyDehydrate(CF_CALLBACK_INFO* info, CF_CALLBACK_PARAMETERS* p)
    {
        var status = Native.STATUS_SUCCESS;
        try
        {
            var self = From(info);
            var rel = self?.ToRel(Str(info->NormalizedPath));
            if (self is not null && rel is not null && !IsSelf(info) && !self._handler.AllowDehydrate(rel))
                status = Native.STATUS_CLOUD_FILE_IN_USE; // eşit değil: veri kaybı olmasın
        }
        catch (Exception)
        {
            status = Native.STATUS_CLOUD_FILE_UNSUCCESSFUL;
        }
        try
        {
            var op = OpInfo(new Transfer(info->ConnectionKey, info->TransferKey, info->RequestKey), CF_OPERATION_TYPE.CF_OPERATION_TYPE_ACK_DEHYDRATE);
            var prm = new CF_OPERATION_PARAMETERS { ParamSize = Native.OpParamSize<CF_OPERATION_PARAMETERS._Anonymous_e__Union._AckDehydrate_e__Struct>() };
            prm.AckDehydrate.CompletionStatus = new NTSTATUS(status);
            prm.AckDehydrate.FileIdentity = info->FileIdentity;
            prm.AckDehydrate.FileIdentityLength = info->FileIdentityLength;
            PInvoke.CfExecute(&op, &prm);
        }
        catch (Exception)
        {
        }
    }

    // ================================================================== CfExecute

    private readonly record struct Transfer(CF_CONNECTION_KEY Key, long TransferKey, long RequestKey);

    private static CF_OPERATION_INFO OpInfo(Transfer t, CF_OPERATION_TYPE type) => new()
    {
        StructSize = (uint)sizeof(CF_OPERATION_INFO),
        Type = type,
        ConnectionKey = t.Key,
        TransferKey = t.TransferKey,
        RequestKey = t.RequestKey,
    };

    private static void Ack(Transfer t, CF_OPERATION_TYPE type, int status)
    {
        try
        {
            var op = OpInfo(t, type);
            CF_OPERATION_PARAMETERS prm;
            if (type == CF_OPERATION_TYPE.CF_OPERATION_TYPE_ACK_DELETE)
            {
                prm = new CF_OPERATION_PARAMETERS { ParamSize = Native.OpParamSize<CF_OPERATION_PARAMETERS._Anonymous_e__Union._AckDelete_e__Struct>() };
                prm.AckDelete.CompletionStatus = new NTSTATUS(status);
            }
            else
            {
                prm = new CF_OPERATION_PARAMETERS { ParamSize = Native.OpParamSize<CF_OPERATION_PARAMETERS._Anonymous_e__Union._AckRename_e__Struct>() };
                prm.AckRename.CompletionStatus = new NTSTATUS(status);
            }
            PInvoke.CfExecute(&op, &prm);
        }
        catch (Exception)
        {
        }
    }

    private static int TransferData(Transfer t, byte* data, long offset, long length, int status)
    {
        var op = OpInfo(t, CF_OPERATION_TYPE.CF_OPERATION_TYPE_TRANSFER_DATA);
        var prm = new CF_OPERATION_PARAMETERS { ParamSize = Native.OpParamSize<CF_OPERATION_PARAMETERS._Anonymous_e__Union._TransferData_e__Struct>() };
        prm.TransferData.CompletionStatus = new NTSTATUS(status);
        prm.TransferData.Buffer = data;
        prm.TransferData.Offset = offset;
        prm.TransferData.Length = length;
        return PInvoke.CfExecute(&op, &prm).Value;
    }

    private static void Fail(Transfer t, long offset, long length, int status) => TransferData(t, null, offset, length, status);

    /// <summary>Sıralı veriyi 1 MB'lık, 4096 hizalı bloklarla aktarır; ilerlemeyi bildirir.</summary>
    private sealed class Sink(Transfer t, FetchRequest req) : IFetchSink
    {
        private readonly byte[] _buffer = new byte[FlushBlock];
        private int _filled;
        private long _sent; // req.Offset'ten itibaren aktarılan

        public ValueTask WriteAsync(ReadOnlyMemory<byte> data, CancellationToken ct)
        {
            var span = data.Span;
            while (!span.IsEmpty)
            {
                ct.ThrowIfCancellationRequested();
                var room = Math.Min(span.Length, _buffer.Length - _filled);
                var remaining = req.Length - _sent - _filled;
                if (remaining <= 0) break; // istenen aralığın ötesi
                room = (int)Math.Min(room, remaining);
                span[..room].CopyTo(_buffer.AsSpan(_filled));
                _filled += room;
                span = span[room..];
                if (_filled == _buffer.Length) Flush(_filled);
            }
            return ValueTask.CompletedTask;
        }

        public ValueTask CompleteAsync()
        {
            if (_filled > 0) Flush(_filled);
            if (_sent < req.Length)
                throw new IOException($"Eksik veri: {_sent}/{req.Length} bayt");
            return ValueTask.CompletedTask;
        }

        private void Flush(int count)
        {
            var offset = req.Offset + _sent;
            fixed (byte* p = _buffer)
            {
                var hr = TransferData(t, p, offset, count, Native.STATUS_SUCCESS);
                if (hr < 0) throw new CloudFilesException("CfExecute(TRANSFER_DATA)", hr);
            }
            _sent += count;
            _filled = 0;
            PInvoke.CfReportProviderProgress(t.Key, t.TransferKey, req.Length, _sent);
        }

        public void FailRemaining(int status)
        {
            try
            {
                var offset = req.Offset + _sent;
                var length = req.Length - _sent;
                if (length > 0) Fail(t, offset, length, status);
            }
            catch (Exception)
            {
            }
        }
    }
}
