using Own.Core.Api;
using Own.Core.Sync;
using Own.Core.Transfer;

namespace Own.CloudFiles;

/// <summary>
/// Geri çağrıların motora bağlanması: hidrasyon <c>GET nodes/{id}/content</c> + <c>Range</c> ile (bant sınırından muaf),
/// yanıt sürümü yer tutucununkiyle uyuşmazsa reddedilir; silme/taşıma salt okunur ağaçta ve sanal klasörde reddedilir (§4.6).
/// </summary>
public sealed class CfHandler(
    Func<ApiClient?> api,
    Action<SyncTrigger> post,
    Func<string, bool> isReadOnlyPath,
    Func<string> virtualFolder,
    Func<string, bool>? canDehydrate = null,
    Action<string, Exception>? fetchFailed = null) : ICfHandler
{
    private const int ReadBlock = 256 * 1024;

    public async Task FetchAsync(FetchRequest r, IFetchSink sink, CancellationToken ct)
    {
        var client = api() ?? throw new ServerUnreachableException();
        var to = r.Offset + r.Length - 1;
        using var resp = await client.OpenContentAsync(r.NodeId, r.Offset, to, ct).ConfigureAwait(false);
        if (resp.Version is { } v && v != r.Version)
        {
            post(new SyncTrigger.StalePlaceholder(r.NodeId));
            throw new StalePlaceholderException(r.NodeId, r.Version, v);
        }
        var skip = resp.IsPartial ? Math.Max(0, r.Offset - resp.Offset) : r.Offset; // sunucu Range'i yok saydıysa baştan gelir
        var buffer = new byte[ReadBlock];
        long written = 0;
        while (written < r.Length)
        {
            var n = await resp.Stream.ReadAsync(buffer, ct).ConfigureAwait(false);
            if (n == 0) break;
            var span = new ReadOnlyMemory<byte>(buffer, 0, n);
            if (skip > 0)
            {
                var s = (int)Math.Min(skip, n);
                span = span[s..];
                skip -= s;
            }
            if (span.IsEmpty) continue;
            if (span.Length > r.Length - written) span = span[..(int)(r.Length - written)];
            await sink.WriteAsync(span, ct).ConfigureAwait(false);
            written += span.Length;
        }
        if (written < r.Length) throw new IOException($"Sunucu eksik veri gönderdi ({written}/{r.Length})");
    }

    public bool AllowDelete(string relPath, bool isDir) => Writable(relPath, isShared: true);

    public bool AllowRename(string from, string? to, bool isDir)
    {
        if (!Writable(from, isShared: true)) return false;
        if (to is null) return true; // kök dışına taşıma = silme
        var parent = RelPath.Parent(to);
        if (parent.Length > 0 && RelPath.SameKey(parent, virtualFolder())) return false; // sanal klasöre doğrudan konamaz
        return parent.Length == 0 || !isReadOnlyPath(parent);
    }

    /// <summary>Sanal klasör, paylaşım kökleri ve salt okunur ağaçtaki öğeler silinemez/taşınamaz.</summary>
    private bool Writable(string rel, bool isShared)
    {
        var vf = virtualFolder();
        if (RelPath.SameKey(rel, vf)) return false;
        if (isShared && RelPath.SameKey(RelPath.Parent(rel), vf)) return false; // paylaşım kökü
        return !isReadOnlyPath(rel);
    }

    public bool AllowDehydrate(string relPath) => canDehydrate?.Invoke(relPath) ?? true;

    public void OnDeleted(string relPath, bool isDir) => post(new SyncTrigger.LocalDeleted(relPath));

    public void OnRenamed(string from, string? to, bool isDir) => post(new SyncTrigger.LocalRenamed(from, to));

    public void OnFetchFailed(string relPath, Exception error) => fetchFailed?.Invoke(relPath, error);
}
