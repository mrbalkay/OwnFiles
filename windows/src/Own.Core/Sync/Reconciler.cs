using Own.Core.Model;
using Own.Core.Rules;

namespace Own.Core.Sync;

/// <summary>Uzak durum: düğüm kimliğine göre gözlemler. <see cref="Complete"/> = tam döküm (listede olmayan uzak düğüm silinmiş sayılır).
/// <see cref="ServerRestored"/>: sunucu veritabanı geri yüklenmiş (cursor sunucudakinden büyük) — sunucuda olmayan tabanlar silinmiş
/// sayılmaz, bağları çözülür ve yerel öğeler yeniden yüklenir; hiçbir şey silinmez (§5.8).</summary>
public sealed record RemoteSnapshot(IReadOnlyDictionary<string, RemoteObs> Nodes, bool Complete, bool ServerRestored = false);

/// <summary>
/// Uzlaştırma (saf): taban (DB) × disk taraması × uzak gözlemleri öğe öğe eşler, planlayıcının bağlamını (üst klasör, dolu adlar,
/// eşit olmayan çocuk…) bu verilerden kurar ve tüm planı sıralı/korumalı olarak döndürür.
/// Eşleme: önce aynı yol (ad anahtarıyla, aynı tür), sonra NTFS FileId (taşıma tespiti); kalan yerel öğeler "yeni".
/// </summary>
public static class Reconciler
{
    /// <param name="hash">Parmak izi değişmiş dosyanın sha256'sı (yalnız gerektiğinde çağrılır; okunamazsa null).</param>
    public static IReadOnlyList<PlanInput> Pair(IReadOnlyList<SyncItem> bases, IReadOnlyList<LocalObs> locals, RemoteSnapshot remote,
        PlanContext baseCtx, string virtualFolder, Func<LocalObs, string?>? hash = null)
    {
        hash ??= _ => null;
        if (remote.ServerRestored)
            bases = bases.Where(b => remote.Nodes.TryGetValue(b.NodeId, out var r) && !r.IsGone).ToList();
        var virtualKey = NameKey.OfPath(virtualFolder);
        var localByKey = new Dictionary<string, LocalObs>();
        foreach (var l in locals) localByKey.TryAdd(NameKey.OfPath(l.RelPath), l);
        var claimed = new Dictionary<string, LocalObs>(); // nodeId → yerel
        var claimedLocalKeys = new HashSet<string>();

        // 1) aynı yol, aynı tür
        foreach (var b in bases)
        {
            if (localByKey.TryGetValue(b.PathKey, out var l) && l.IsDir == b.IsFolder)
            {
                claimed[b.NodeId] = l;
                claimedLocalKeys.Add(b.PathKey);
            }
        }
        // 2) FileId ile taşıma
        var unclaimedByFid = locals.Where(l => l.FileId is not null && !claimedLocalKeys.Contains(NameKey.OfPath(l.RelPath)))
            .GroupBy(l => l.FileId!).ToDictionary(g => g.Key, g => g.First());
        foreach (var b in bases)
        {
            if (claimed.ContainsKey(b.NodeId) || b.LocalFileId is null) continue;
            if (unclaimedByFid.Remove(b.LocalFileId, out var l) && l.IsDir == b.IsFolder)
            {
                claimed[b.NodeId] = l;
                claimedLocalKeys.Add(NameKey.OfPath(l.RelPath));
            }
        }

        // Yerel öğelerin sha256'sı yalnız gerektiğinde
        var baseById = bases.ToDictionary(b => b.NodeId);
        foreach (var (id, l) in claimed.ToList())
        {
            var b = baseById[id];
            if (!l.IsDir && l.Hydrated && l.Sha256 is null && (l.Size != b.LocalSize || l.MtimeUtcTicks != b.LocalMtime))
                claimed[id] = l with { Sha256 = hash(l) };
        }

        RemoteObs? RemoteFor(string id) =>
            remote.Nodes.TryGetValue(id, out var r) ? r : remote.Complete ? RemoteObs.Deleted : null;

        // Uzakta yeni (tabanı olmayan) düğümler, yollarına göre
        var remoteNew = remote.Nodes.Where(kv => !baseById.ContainsKey(kv.Key) && !kv.Value.IsGone)
            .GroupBy(kv => NameKey.OfPath(kv.Value.RelPath!)).ToDictionary(g => g.Key, g => g.First().Value);

        // Bağlam için dizinler
        var currentFolderByKey = new Dictionary<string, SyncItem>();
        foreach (var b in bases.Where(b => b.IsFolder))
            currentFolderByKey.TryAdd(claimed.TryGetValue(b.NodeId, out var l) ? NameKey.OfPath(l.RelPath) : b.PathKey, b);
        var localOnly = locals.Where(l => !claimedLocalKeys.Contains(NameKey.OfPath(l.RelPath))).ToList();
        var localOnlyKeys = localOnly.Select(l => NameKey.OfPath(l.RelPath)).ToHashSet();
        var taken = new HashSet<string>(localByKey.Keys);
        taken.UnionWith(bases.Select(b => b.PathKey));
        taken.UnionWith(remote.Nodes.Values.Where(r => r.RelPath is not null && !r.IsGone).Select(r => NameKey.OfPath(r.RelPath!)));

        var parentMemo = new Dictionary<string, ParentInfo>();
        ParentInfo Parent(string path) => FolderInfo(RelPath.Parent(path), 0);
        ParentInfo FolderInfo(string folder, int depth)
        {
            var key = NameKey.OfPath(folder);
            if (parentMemo.TryGetValue(key, out var memo)) return memo;
            ParentInfo info;
            if (folder.Length == 0) info = new ParentInfo(ParentKind.Root, "");
            else if (key == virtualKey) info = new ParentInfo(ParentKind.VirtualShared, folder);
            else if (currentFolderByKey.TryGetValue(key, out var f) && RemoteFor(f.NodeId) is not { IsGone: true })
            {
                var access = RemoteFor(f.NodeId)?.Node?.Access ?? f.Access;
                info = new ParentInfo(ParentKind.Folder, folder, f.NodeId, access, f.OwnerId);
            }
            else if (localByKey.TryGetValue(key, out var l) && l.IsDir && depth < 256)
            {
                var up = FolderInfo(RelPath.Parent(folder), depth + 1);
                info = up.Writable ? new ParentInfo(ParentKind.PendingFolder, folder, null, up.Access, up.OwnerId)
                    : up.ReadOnly ? new ParentInfo(ParentKind.Folder, folder, null, up.Access, up.OwnerId) // salt okunur ağaçta yeni klasör
                    : new ParentInfo(ParentKind.Missing, folder);
            }
            else info = new ParentInfo(ParentKind.Missing, folder);
            parentMemo[key] = info;
            return info;
        }

        bool HasUnsyncedDescendants(string folder)
        {
            foreach (var l in localOnly)
                if (RelPath.IsUnder(l.RelPath, folder) && !baseCtx.Ignore.IsIgnored(l.RelPath, l.IsDir)) return true;
            foreach (var (id, l) in claimed)
            {
                if (!RelPath.IsUnder(l.RelPath, folder)) continue;
                var b = baseById[id];
                if (Planner.LocalContentChanged(b, l) || b.State is SyncState.LocalModified or SyncState.LocalNew or SyncState.ReadonlyBlocked)
                    return true;
            }
            return false;
        }

        bool RemoteSubtreeChanged(string folderId)
        {
            var f = baseById[folderId];
            foreach (var (id, r) in remote.Nodes)
            {
                if (r.IsGone || id == folderId) continue;
                var under = RelPath.IsUnder(r.RelPath!, f.RelPath)
                    || (baseById.TryGetValue(id, out var b0) && RelPath.IsUnder(b0.RelPath, f.RelPath));
                if (!under) continue;
                if (!baseById.TryGetValue(id, out var b)) return true; // bilinmeyen uzak çocuk
                if (Planner.RemoteContentChanged(b, r.Node!) || Planner.RemoteSelfMoved(b, r.Node!)) return true;
            }
            return false;
        }

        var ctx = baseCtx with
        {
            Parent = Parent,
            NameTaken = p => taken.Contains(NameKey.OfPath(p)),
            LocalOnlyExistsAt = p => localOnlyKeys.Contains(NameKey.OfPath(p)),
            HasUnsyncedDescendants = HasUnsyncedDescendants,
            RemoteSubtreeChanged = RemoteSubtreeChanged,
        };

        var inputs = new List<PlanInput>();
        foreach (var b in bases)
            inputs.Add(new PlanInput(b, claimed.GetValueOrDefault(b.NodeId), RemoteFor(b.NodeId), ctx));

        var pairedRemote = new HashSet<string>();
        foreach (var l in localOnly)
        {
            var key = NameKey.OfPath(l.RelPath);
            if (key == virtualKey) continue; // sanal klasörün kendisi
            remoteNew.TryGetValue(key, out var r);
            var obs = l;
            if (r is not null)
            {
                pairedRemote.Add(key);
                if (!l.IsDir && r.Node!.IsFile && l.Sha256 is null) obs = l with { Sha256 = hash(l) };
            }
            inputs.Add(new PlanInput(null, obs, r, ctx));
        }
        foreach (var (key, r) in remoteNew)
            if (!pairedRemote.Contains(key)) inputs.Add(new PlanInput(null, null, r, ctx));
        return inputs;
    }

    /// <summary>Eşle → planla → toplu silme koruması → sırala.</summary>
    public static IReadOnlyList<SyncAction> PlanAll(IReadOnlyList<SyncItem> bases, IReadOnlyList<LocalObs> locals, RemoteSnapshot remote,
        PlanContext baseCtx, string virtualFolder, Func<LocalObs, string?>? hash = null)
    {
        var inputs = Pair(bases, locals, remote, baseCtx, virtualFolder, hash);
        var actions = new List<SyncAction>();
        if (remote.ServerRestored)
            foreach (var b in bases.Where(b => !remote.Nodes.TryGetValue(b.NodeId, out var r) || r.IsGone))
                actions.Add(new DeleteBase(b.NodeId, b.RelPath)); // bağı çöz; yerel öğe "yeni" olarak yüklenir
        actions.AddRange(inputs.SelectMany(Planner.Plan));
        return Planner.Order(Planner.GuardMassDelete(actions, bases.Count));
    }
}
