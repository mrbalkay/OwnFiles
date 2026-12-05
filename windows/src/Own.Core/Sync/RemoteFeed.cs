using Own.Core.Api;
using Own.Core.Model;
using Own.Core.State;

namespace Own.Core.Sync;

/// <summary>Bir çekimin sonucu: düğüm başına son satır ve işlendikten sonra yazılacak imleç.</summary>
/// <param name="SubtreeFolderIds">Alt ağacı yeniden dökülmesi gereken klasörler (<c>subtree:true</c>: paylaşım kazanımı, geri yükleme, taşıma).</param>
public sealed record FeedBatch(IReadOnlyList<ChangeRow> Rows, long Cursor, IReadOnlyList<string> SubtreeFolderIds)
{
    public bool IsEmpty => Rows.Count == 0;
}

/// <summary>Tam ağaç dökümü (ilk eşitleme ya da imleç geçersiz).</summary>
/// <param name="Cursor">Dökümden <b>önce</b> alınan imleç; döküm sırasında olan değişiklikler sonra yeniden gelir (idempotent).</param>
public sealed record RemoteDump(IReadOnlyList<RemoteNode> Nodes, IReadOnlyList<SharedRoot> SharedRoots, long Cursor);

/// <summary>
/// Uzak değişiklik akışı (§5.3): <c>GET changes?cursor=</c> sayfaları + <c>changes/wait</c> uzun yoklaması. İmleç burada
/// kalıcı yazılmaz: motor satırların planını DB'ye işledikten sonra aynı işlemde <see cref="CommitCursor"/> çağırır
/// (çökmede satırlar yeniden okunur; uygulama idempotent).
/// </summary>
public sealed class RemoteFeed(ApiClient api, StateStore store)
{
    public const int PageSize = 1000;
    public const int WaitSeconds = 25;

    public long Cursor => store.Cursor;

    public async Task<FeedBatch> PullAsync(CancellationToken ct = default)
    {
        var cursor = store.Cursor;
        var byNode = new Dictionary<string, ChangeRow>(StringComparer.Ordinal);
        var order = new List<string>();
        var subtree = new List<string>();
        while (true)
        {
            var page = await api.ChangesAsync(cursor, PageSize, ct);
            foreach (var row in page.Changes)
            {
                if (!byNode.ContainsKey(row.NodeId)) order.Add(row.NodeId);
                byNode[row.NodeId] = row; // son durum geçerli
                if (row.Subtree && row.Node is { IsFolder: true, IsTrashed: false } && !subtree.Contains(row.NodeId)) subtree.Add(row.NodeId);
            }
            if (page.Cursor > cursor) cursor = page.Cursor;
            if (!page.More || page.Changes.Count == 0) break;
        }
        var rows = order.Select(id => byNode[id]).ToList();
        subtree.RemoveAll(id => byNode[id].IsGone);
        return new FeedBatch(rows, cursor, subtree);
    }

    /// <summary>İmleci kalıcı yazar; yalnız satırların planı/uygulaması DB'ye işlendikten sonra (aynı işlemde) çağrılır.</summary>
    public void CommitCursor(long cursor)
    {
        if (cursor > store.Cursor) store.Cursor = cursor;
    }

    /// <summary>Uzun yoklama: imleçten sonra değişiklik varsa true.</summary>
    public async Task<bool> WaitAsync(CancellationToken ct = default) =>
        (await api.ChangesWaitAsync(store.Cursor, WaitSeconds, ct)).Changed;

    /// <summary>Kökten ve paylaşım köklerinden genişlik öncelikli tam döküm.</summary>
    public async Task<RemoteDump> DumpAsync(CancellationToken ct = default)
    {
        // Dökümden önceki en büyük imleç: wait(cursor=0) değişiklik varsa hemen en büyüğü döner.
        var w = await api.ChangesWaitAsync(0, 1, ct);
        var cursor = w.Changed ? w.Cursor : 0;
        var nodes = new List<RemoteNode>();
        await WalkAsync(null, nodes, ct);
        var roots = new List<SharedRoot>();
        foreach (var s in await api.SharedWithMeAsync(ct))
        {
            if (s.IsTrashed) continue;
            roots.Add(new SharedRoot(s.Id, s.Owner?.Name ?? ""));
            nodes.Add(s);
            if (s.IsFolder) await WalkAsync(s.Id, nodes, ct);
        }
        return new RemoteDump(Dedupe(nodes), roots, cursor);
    }

    /// <summary>Bir klasörün alt ağacını döker (klasörün kendisi hariç).</summary>
    public async Task<IReadOnlyList<RemoteNode>> DumpSubtreeAsync(string folderId, CancellationToken ct = default)
    {
        var nodes = new List<RemoteNode>();
        await WalkAsync(folderId, nodes, ct);
        return Dedupe(nodes);
    }

    private async Task WalkAsync(string? rootId, List<RemoteNode> into, CancellationToken ct)
    {
        var queue = new Queue<string?>();
        var seen = new HashSet<string>();
        queue.Enqueue(rootId);
        while (queue.Count > 0)
        {
            var parent = queue.Dequeue();
            var list = await api.ListChildrenAsync(parent, ct);
            foreach (var n in list.Nodes)
            {
                if (n.IsTrashed || !seen.Add(n.Id)) continue;
                into.Add(n);
                if (n.IsFolder) queue.Enqueue(n.Id);
            }
        }
    }

    private static List<RemoteNode> Dedupe(List<RemoteNode> nodes) =>
        nodes.GroupBy(n => n.Id).Select(g => g.Last()).ToList();
}
