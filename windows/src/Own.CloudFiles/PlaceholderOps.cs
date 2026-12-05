using System.Runtime.InteropServices;
using Microsoft.Win32.SafeHandles;
using Own.Core.Model;
using Own.Core.Platform;
using Own.Core.Rules;
using Own.Core.Sync;
using Windows.Win32;
using Windows.Win32.Foundation;
using Windows.Win32.Storage.CloudFilters;
using Windows.Win32.Storage.FileSystem;

namespace Own.CloudFiles;

/// <summary>Bir yer tutucunun Cloud Files bilgisi.</summary>
/// <summary>CF_PIN_STATE değerleriyle aynı.</summary>
public enum PinState
{
    Unspecified = 0,
    Pinned = 1,
    Unpinned = 2,
    Excluded = 3,
    Inherit = 4,
}

public sealed record PlaceholderInfo(bool InSync, PinState PinState, (string NodeId, long Version)? Identity, bool SharedRoot);

/// <summary>
/// Cloud Files yer tutucu işlemleri (§4.3). Tüm yollar eşitleme köküne göre; tam yolun kök altında kaldığı her çağrıda
/// doğrulanır. Dosyalar <c>CfOpenFileWithOplock</c> ile (başka uygulama açıksa başarısız olur → yürütücü sonra yeniden dener),
/// klasörler erişimsiz <c>CreateFile(FILE_FLAG_BACKUP_SEMANTICS)</c> tutamacıyla açılır (Nextcloud ile aynı).
/// </summary>
public sealed unsafe class PlaceholderOps(string root) : IPlaceholderOps
{
    private const int BatchSize = 100;
    private const uint FILE_ATTRIBUTE_READONLY = 0x1;
    private const uint FILE_ATTRIBUTE_DIRECTORY = 0x10;
    private const uint FILE_ATTRIBUTE_NORMAL = 0x80;
    private const int HResultAlreadyExists = unchecked((int)0x800700B7);

    private readonly PhysicalFileSystem _paths = new(root);

    public string Root => _paths.Root;

    public string Full(string rel) => rel.Length == 0 ? _paths.Root : _paths.Full(rel);

    // ================================================================== oluşturma

    public void Create(string parentRel, IEnumerable<RemoteNode> nodes)
    {
        var parentFull = Full(parentRel);
        if (!Directory.Exists(parentFull)) EnsureParent(parentRel);
        var list = nodes.Where(n => (n.IsFolder || n.IsFile) && NameRules.Check(n.Name).Ok).ToList();
        for (var i = 0; i < list.Count; i += BatchSize)
            CreateBatch(parentFull, list.Skip(i).Take(BatchSize).ToList());
    }

    /// <summary>Sanal "Benimle paylaşılanlar" klasörü yoksa salt okunur yer tutucu klasör olarak oluşturur.</summary>
    private void EnsureParent(string parentRel)
    {
        if (RelPath.Depth(parentRel) == 1 && parentRel is PathMap.SharedFolderName or PathMap.SharedFolderAltName)
        {
            CreateVirtualFolder(parentRel);
            return;
        }
        throw new DirectoryNotFoundException("Üst klasör yok: " + parentRel);
    }

    public void CreateVirtualFolder(string name)
    {
        if (Directory.Exists(Full(name))) return;
        var identity = FileIdentity.EncodeSharedRoot();
        var now = DateTime.UtcNow.ToFileTimeUtc();
        var nameMem = Marshal.StringToHGlobalUni(name);
        try
        {
            fixed (byte* id = identity)
            {
                var info = new CF_PLACEHOLDER_CREATE_INFO
                {
                    RelativeFileName = (char*)nameMem,
                    FileIdentity = id,
                    FileIdentityLength = (uint)identity.Length,
                    Flags = CF_PLACEHOLDER_CREATE_FLAGS.CF_PLACEHOLDER_CREATE_FLAG_MARK_IN_SYNC
                        | CF_PLACEHOLDER_CREATE_FLAGS.CF_PLACEHOLDER_CREATE_FLAG_DISABLE_ON_DEMAND_POPULATION,
                };
                info.FsMetadata.FileSize = 0;
                info.FsMetadata.BasicInfo.CreationTime = now;
                info.FsMetadata.BasicInfo.LastWriteTime = now;
                info.FsMetadata.BasicInfo.ChangeTime = now;
                info.FsMetadata.BasicInfo.LastAccessTime = now;
                info.FsMetadata.BasicInfo.FileAttributes = FILE_ATTRIBUTE_DIRECTORY | FILE_ATTRIBUTE_READONLY;
                var hr = PInvoke.CfCreatePlaceholders(_paths.Root, new ReadOnlySpan<CF_PLACEHOLDER_CREATE_INFO>(&info, 1),
                    CF_CREATE_FLAGS.CF_CREATE_FLAG_NONE, out _);
                if (hr.Value < 0 && info.Result.Value != HResultAlreadyExists) Native.Check(hr, "CfCreatePlaceholders(" + name + ")");
            }
        }
        finally
        {
            Marshal.FreeHGlobal(nameMem);
        }
    }

    private static void CreateBatch(string parentFull, List<RemoteNode> batch)
    {
        var infos = new CF_PLACEHOLDER_CREATE_INFO[batch.Count];
        var allocs = new List<IntPtr>(batch.Count * 2);
        try
        {
            for (var i = 0; i < batch.Count; i++)
            {
                var n = batch[i];
                var name = Marshal.StringToHGlobalUni(n.Name);
                allocs.Add(name);
                var identity = FileIdentity.Encode(n.Id, n.Version);
                var id = Marshal.AllocHGlobal(identity.Length);
                allocs.Add(id);
                Marshal.Copy(identity, 0, id, identity.Length);
                infos[i] = new CF_PLACEHOLDER_CREATE_INFO
                {
                    RelativeFileName = (char*)name,
                    FileIdentity = (void*)id,
                    FileIdentityLength = (uint)identity.Length,
                    Flags = CF_PLACEHOLDER_CREATE_FLAGS.CF_PLACEHOLDER_CREATE_FLAG_MARK_IN_SYNC
                        | (n.IsFolder ? CF_PLACEHOLDER_CREATE_FLAGS.CF_PLACEHOLDER_CREATE_FLAG_DISABLE_ON_DEMAND_POPULATION : 0),
                    FsMetadata = Metadata(n),
                };
            }
            var hr = PInvoke.CfCreatePlaceholders(parentFull, infos, CF_CREATE_FLAGS.CF_CREATE_FLAG_NONE, out _);
            if (hr.Value < 0)
            {
                for (var i = 0; i < infos.Length; i++)
                {
                    var r = infos[i].Result.Value;
                    if (r < 0 && r != HResultAlreadyExists)
                        throw new CloudFilesException("CfCreatePlaceholders(" + batch[i].Name + ")", r);
                }
            }
        }
        finally
        {
            foreach (var p in allocs) Marshal.FreeHGlobal(p);
        }
    }

    internal static CF_FS_METADATA Metadata(RemoteNode n)
    {
        var updated = (n.UpdatedAt ?? n.CreatedAt ?? DateTimeOffset.UtcNow).UtcDateTime.ToFileTimeUtc();
        var created = (n.CreatedAt ?? n.UpdatedAt ?? DateTimeOffset.UtcNow).UtcDateTime.ToFileTimeUtc();
        uint attrs = n.IsFolder ? FILE_ATTRIBUTE_DIRECTORY : FILE_ATTRIBUTE_NORMAL;
        if (!n.CanEdit) attrs = (attrs & ~FILE_ATTRIBUTE_NORMAL) | FILE_ATTRIBUTE_READONLY;
        var m = new CF_FS_METADATA { FileSize = n.IsFile ? n.Size : 0 };
        m.BasicInfo.CreationTime = created;
        m.BasicInfo.LastWriteTime = updated;
        m.BasicInfo.ChangeTime = updated;
        m.BasicInfo.LastAccessTime = updated;
        m.BasicInfo.FileAttributes = attrs;
        return m;
    }

    // ================================================================== güncelleme

    public void Update(string rel, RemoteNode node, bool dehydrate)
    {
        var full = Full(rel);
        var isDir = Directory.Exists(full);
        using var h = Open(full, isDir, write: dehydrate && !isDir);
        var identity = FileIdentity.Encode(node.Id, node.Version);
        var flags = CF_UPDATE_FLAGS.CF_UPDATE_FLAG_MARK_IN_SYNC;
        if (dehydrate && !isDir) flags |= CF_UPDATE_FLAGS.CF_UPDATE_FLAG_DEHYDRATE;
        var meta = Metadata(node);
        var hr = PInvoke.CfUpdatePlaceholder(h.Handle, meta, identity, default, flags);
        Native.Check(hr, "CfUpdatePlaceholder(" + rel + ")");
    }

    public void Convert(string rel, RemoteNode node)
    {
        var full = Full(rel);
        var isDir = Directory.Exists(full);
        var identity = FileIdentity.Encode(node.Id, node.Version);
        using var h = Open(full, isDir, write: !isDir);
        if (IsPlaceholder(full))
        {
            var hr = PInvoke.CfUpdatePlaceholder(h.Handle, null, identity, default, CF_UPDATE_FLAGS.CF_UPDATE_FLAG_MARK_IN_SYNC);
            Native.Check(hr, "CfUpdatePlaceholder(" + rel + ")");
            return;
        }
        var cr = PInvoke.CfConvertToPlaceholder(h.Handle, identity, CF_CONVERT_FLAGS.CF_CONVERT_FLAG_MARK_IN_SYNC);
        Native.Check(cr, "CfConvertToPlaceholder(" + rel + ")");
    }

    public void SetInSync(string rel, bool inSync)
    {
        var full = Full(rel);
        if (!IsPlaceholder(full)) return; // normal dosya: henüz yüklenmedi, simgesi yok
        var isDir = Directory.Exists(full);
        using var h = Open(full, isDir, write: false);
        var hr = PInvoke.CfSetInSyncState(h.Handle,
            inSync ? CF_IN_SYNC_STATE.CF_IN_SYNC_STATE_IN_SYNC : CF_IN_SYNC_STATE.CF_IN_SYNC_STATE_NOT_IN_SYNC,
            CF_SET_IN_SYNC_FLAGS.CF_SET_IN_SYNC_FLAG_NONE);
        Native.Check(hr, "CfSetInSyncState(" + rel + ")");
    }

    public void SetReadOnly(string rel, bool readOnly)
    {
        var full = Full(rel);
        if (!File.Exists(full) && !Directory.Exists(full)) return;
        var attrs = File.GetAttributes(full);
        var next = readOnly ? attrs | FileAttributes.ReadOnly : attrs & ~FileAttributes.ReadOnly;
        if (next != attrs) File.SetAttributes(full, next);
    }

    public void Hydrate(string rel)
    {
        var full = Full(rel);
        if (Directory.Exists(full)) return;
        using var h = Open(full, false, write: false);
        var hr = PInvoke.CfHydratePlaceholder(h.Handle, 0, -1, CF_HYDRATE_FLAGS.CF_HYDRATE_FLAG_NONE);
        Native.Check(hr, "CfHydratePlaceholder(" + rel + ")");
    }

    public void Dehydrate(string rel)
    {
        var full = Full(rel);
        if (Directory.Exists(full)) return;
        using var h = Open(full, false, write: true);
        var hr = PInvoke.CfDehydratePlaceholder(h.Handle, 0, -1, CF_DEHYDRATE_FLAGS.CF_DEHYDRATE_FLAG_NONE);
        Native.Check(hr, "CfDehydratePlaceholder(" + rel + ")");
    }

    /// <summary>Klasör pinlenince alt öğelere yayılır (§4.5).</summary>
    public void SetPinState(string rel, PinState state, bool recurse)
    {
        var full = Full(rel);
        var isDir = Directory.Exists(full);
        using var h = Open(full, isDir, write: false);
        var hr = PInvoke.CfSetPinState(h.Handle, (CF_PIN_STATE)(int)state, recurse && isDir ? CF_SET_PIN_FLAGS.CF_SET_PIN_FLAG_RECURSE : CF_SET_PIN_FLAGS.CF_SET_PIN_FLAG_NONE);
        Native.Check(hr, "CfSetPinState(" + rel + ")");
    }

    public PlaceholderInfo? GetInfo(string rel)
    {
        var full = Full(rel);
        if (!IsPlaceholder(full)) return null;
        var isDir = Directory.Exists(full);
        using var h = Open(full, isDir, write: false);
        var buffer = new byte[sizeof(CF_PLACEHOLDER_BASIC_INFO) + FileIdentity.MaxLength];
        var hr = PInvoke.CfGetPlaceholderInfo(h.Handle, CF_PLACEHOLDER_INFO_CLASS.CF_PLACEHOLDER_INFO_BASIC, buffer, out _);
        if (hr.Value < 0) return null;
        fixed (byte* p = buffer)
        {
            var info = (CF_PLACEHOLDER_BASIC_INFO*)p;
            var idLen = (int)Math.Min(info->FileIdentityLength, (uint)FileIdentity.MaxLength);
            var idSpan = new ReadOnlySpan<byte>(&info->FileIdentity, idLen);
            return new PlaceholderInfo(info->InSyncState == CF_IN_SYNC_STATE.CF_IN_SYNC_STATE_IN_SYNC, (PinState)(int)info->PinState,
                FileIdentity.Decode(idSpan), FileIdentity.IsSharedRoot(idSpan));
        }
    }

    // ================================================================== yardımcılar

    /// <summary>Bulut yer tutucusu mu (yeniden ayrıştırma noktası + Cloud Files öznitelikleri)?</summary>
    public static bool IsPlaceholder(string full)
    {
        if (!File.Exists(full) && !Directory.Exists(full)) return false;
        var a = (uint)File.GetAttributes(full);
        return (a & (uint)FileAttributes.ReparsePoint) != 0
            || (a & (Native.FILE_ATTRIBUTE_RECALL_ON_DATA_ACCESS | Native.FILE_ATTRIBUTE_RECALL_ON_OPEN | Native.FILE_ATTRIBUTE_OFFLINE)) != 0;
    }

    public static bool IsDehydrated(uint attributes) =>
        (attributes & (Native.FILE_ATTRIBUTE_RECALL_ON_DATA_ACCESS | Native.FILE_ATTRIBUTE_OFFLINE)) != 0;

    /// <summary>Korunan tutamaç (dosya) ya da klasör tutamacı; <see cref="Handle"/> Cf* çağrılarına verilir.</summary>
    internal sealed class CfHandle : IDisposable
    {
        private readonly CfCloseHandleSafeHandle? _protected;
        public SafeFileHandle Handle { get; }

        public CfHandle(CfCloseHandleSafeHandle prot)
        {
            _protected = prot;
            var raw = PInvoke.CfGetWin32HandleFromProtectedHandle((HANDLE)prot.DangerousGetHandle());
            Handle = new SafeFileHandle((IntPtr)raw.Value, ownsHandle: false); // CfCloseHandle kapatır
        }

        public CfHandle(SafeFileHandle dir) => Handle = dir;

        public void Dispose()
        {
            if (_protected is not null)
            {
                Handle.SetHandleAsInvalid();
                _protected.Dispose();
            }
            else Handle.Dispose();
        }
    }

    internal static CfHandle Open(string full, bool isDir, bool write)
    {
        if (isDir)
        {
            var h = PInvoke.CreateFile(full, 0,
                FILE_SHARE_MODE.FILE_SHARE_READ | FILE_SHARE_MODE.FILE_SHARE_WRITE | FILE_SHARE_MODE.FILE_SHARE_DELETE, null,
                FILE_CREATION_DISPOSITION.OPEN_EXISTING, FILE_FLAGS_AND_ATTRIBUTES.FILE_FLAG_BACKUP_SEMANTICS, null);
            if (h.IsInvalid) throw new CloudFilesException("CreateFile(" + full + ")", Marshal.GetHRForLastWin32Error());
            return new CfHandle(h);
        }
        var flags = CF_OPEN_FILE_FLAGS.CF_OPEN_FILE_FLAG_EXCLUSIVE;
        if (write) flags |= CF_OPEN_FILE_FLAGS.CF_OPEN_FILE_FLAG_WRITE_ACCESS;
        var hr = PInvoke.CfOpenFileWithOplock(full, flags, out var prot);
        Native.Check(hr, "CfOpenFileWithOplock(" + full + ")");
        return new CfHandle(prot);
    }

    /// <summary>Kaydı kaldırmadan önce: hidrate yer tutucular normal dosyaya döner, hidrate olmayanlar isteğe bağlı silinir.</summary>
    internal static void RevertTree(string root, bool removeDehydrated, UnregisterReport report)
    {
        var opts = new EnumerationOptions { RecurseSubdirectories = true, IgnoreInaccessible = true, AttributesToSkip = 0 };
        var entries = new DirectoryInfo(root).EnumerateFileSystemInfos("*", opts)
            .OrderByDescending(e => e.FullName.Length).ToList(); // derinden sığa: önce çocuklar
        foreach (var e in entries)
        {
            try
            {
                var attrs = (uint)e.Attributes;
                if (!IsPlaceholder(e.FullName)) continue;
                var isDir = e is DirectoryInfo;
                if (!isDir && IsDehydrated(attrs))
                {
                    if (!removeDehydrated) continue;
                    if ((attrs & FILE_ATTRIBUTE_READONLY) != 0) File.SetAttributes(e.FullName, (FileAttributes)(attrs & ~FILE_ATTRIBUTE_READONLY));
                    File.Delete(e.FullName);
                    report.RemovedDehydrated++;
                    continue;
                }
                using var h = Open(e.FullName, isDir, write: !isDir);
                var hr = PInvoke.CfRevertPlaceholder(h.Handle, CF_REVERT_FLAGS.CF_REVERT_FLAG_NONE);
                if (hr.Value < 0) report.Warnings.Add($"{e.FullName}: CfRevertPlaceholder 0x{hr.Value:X8}");
                else report.Reverted++;
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                report.Warnings.Add(e.FullName + ": " + ex.Message);
            }
        }
        // Boş kalan sanal klasör
        foreach (var name in new[] { PathMap.SharedFolderName, PathMap.SharedFolderAltName })
        {
            var p = Path.Combine(root, name);
            try
            {
                if (Directory.Exists(p) && !Directory.EnumerateFileSystemEntries(p).Any())
                {
                    File.SetAttributes(p, File.GetAttributes(p) & ~FileAttributes.ReadOnly);
                    Directory.Delete(p);
                }
            }
            catch (IOException)
            {
            }
        }
    }
}
