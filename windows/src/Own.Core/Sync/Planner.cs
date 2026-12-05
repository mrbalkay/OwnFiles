using Own.Core.Model;
using Own.Core.Rules;

namespace Own.Core.Sync;

/// <summary>
/// Uzlaştırma karar tablosu (tasarım §5.5) — saf işlev: G/Ç yok, yalnız girdi → işlem listesi.
/// Temel kural: kullanıcı verisi asla sessizce ezilmez ya da kalıcı silinmez.
/// </summary>
public static class Planner
{
    public const string OnConflictFail = "fail";
    public const string MsgVirtualShared = "Bu klasöre dosya eklenemez — bir paylaşım klasörünün içine koyun";
    public const string MsgReadOnly = "Salt okunur paylaşım: değişiklik yüklenmedi";
    public const string MsgSharedRoot = "Paylaşılan klasörün kendisi silinemez ya da taşınamaz; paylaşımdan çıkmak için web'i kullanın";
    public const string MsgCrossOwner = "Farklı kişilerin klasörleri arasında taşıma desteklenmiyor; öğe eski yerine alındı";
    public const string MsgBadRemoteName = "Sunucudaki ad bu bilgisayarda geçersiz; öğe atlandı";

    /// <summary>Toplu silme eşikleri (§5.8): 500'den fazla ya da (en az 10 ve) toplamın %30'undan fazlası.</summary>
    public const int MassDeleteAbsolute = 500;
    public const int MassDeleteMinimum = 10;
    public const double MassDeleteRatio = 0.30;

    public static IReadOnlyList<SyncAction> Plan(PlanInput input)
    {
        var actions = PlanCore(input);
        if (!input.Ctx.Online && actions.Any(RequiresNetwork))
            return [Offline(input, actions)];
        return actions;
    }

    // ================================================================== tablo

    private static List<SyncAction> PlanCore(PlanInput input)
    {
        var (b, l, r, ctx) = (input.Base, input.Local, input.Remote, input.Ctx);

        if (b is null) return PlanNoBase(l, r, ctx);

        // Geri çekilme: hatalı öğe süresi dolana kadar beklemede.
        if (b.State == SyncState.Error && b.RetryAt is { } at && at > ctx.UtcNow) return [];

        var localDeleted = l is null;
        var remoteGone = r is not null && r.IsGone;

        // 11: iki tarafta da silindi
        if (localDeleted && remoteGone) return [new DeleteBase(b.NodeId, b.RelPath)];

        if (remoteGone) return PlanRemoteGone(b, l!, ctx);
        if (localDeleted) return PlanLocalDeleted(b, r, ctx);
        return PlanBothAlive(b, l!, r, ctx);
    }

    /// <summary>Taban yok: yalnız yerel yeni (5), yalnız uzak yeni (20) ya da ikisi aynı yolda (6).</summary>
    private static List<SyncAction> PlanNoBase(LocalObs? l, RemoteObs? r, PlanContext ctx)
    {
        var remoteNew = r is not null && !r.IsGone;
        if (l is null)
        {
            if (!remoteNew) return [];
            // 20: uzak yeni → yer tutucu
            if (!RelPath.IsSafe(r!.RelPath!)) return [new MarkError(r.Node!.Id, r.RelPath!, MsgBadRemoteName)];
            return [new CreatePlaceholder(r.Node!.Id, r.RelPath!, r.Node)];
        }

        if (ctx.Ignore.IsIgnored(l.RelPath, l.IsDir)) return []; // yok sayılan yerel öğe yolu tutuyor

        var name = RelPath.Name(l.RelPath);
        var check = NameRules.Check(name);
        if (!check.Ok) return [new MarkError(null, l.RelPath, "Geçersiz ad: " + check.Reason)];

        var parent = ctx.Parent(l.RelPath);
        if (parent.Kind == ParentKind.VirtualShared) return [new MarkError(null, l.RelPath, MsgVirtualShared)];
        if (parent.Kind == ParentKind.Missing) return [];

        if (remoteNew) return PlanBothNew(l, r!, parent, ctx); // 6

        // 5: yalnız yerel yeni
        if (parent.ReadOnly) return [new MarkReadonlyBlocked(null, l.RelPath, MsgReadOnly)];
        return l.IsDir
            ? [new CreateRemoteFolder(l.RelPath, parent.RelPath, parent.NodeId)]
            : [new Upload(l.RelPath, parent.RelPath, parent.NodeId, null, null, OnConflictFail)];
    }

    /// <summary>6: yerelde yeni + aynı yolda uzakta yeni.</summary>
    private static List<SyncAction> PlanBothNew(LocalObs l, RemoteObs r, ParentInfo parent, PlanContext ctx)
    {
        var node = r.Node!;
        if (l.IsDir && node.IsFolder) return [new BindExisting(node, r.RelPath!)]; // birleştir
        if (!l.IsDir && node.IsFile && l.Sha256 is not null && node.Sha256 is not null
            && string.Equals(l.Sha256, node.Sha256, StringComparison.OrdinalIgnoreCase))
            return [new BindExisting(node, r.RelPath!)];

        // Çakışma: yerel öğe çakışma adına alınır, uzak öğe özgün adda yer tutucu olur.
        var conflict = ConflictPath(l.RelPath, ctx);
        var list = new List<SyncAction> { new RenameLocalForConflict(null, l.RelPath, conflict) };
        if (parent.ReadOnly) list.Add(new MarkReadonlyBlocked(null, conflict, MsgReadOnly));
        else if (l.IsDir) list.Add(new CreateRemoteFolder(conflict, parent.RelPath, parent.NodeId));
        else list.Add(new Upload(conflict, parent.RelPath, parent.NodeId, null, null, OnConflictFail));
        list.Add(new CreatePlaceholder(node.Id, r.RelPath!, node));
        list.Add(ConflictNotice(l.RelPath));
        return list;
    }

    /// <summary>Uzakta silindi / erişim kalktı; yerelde var: 9 ya da 10.</summary>
    private static List<SyncAction> PlanRemoteGone(SyncItem b, LocalObs l, PlanContext ctx)
    {
        var lp = l.RelPath;
        if (b.IsFolder)
        {
            // 9 → 10: eşit olmayan çocuk varsa klasör kalır; taban silinir, klasör sonraki turda "yerel yeni" olarak yeniden oluşturulur.
            if (ctx.HasUnsyncedDescendants(lp)) return [new DeleteBase(b.NodeId, lp)];
            return [new RemoveLocal(b.NodeId, lp, true)];
        }

        if (!LocalContentChanged(b, l) && b.State is not (SyncState.LocalModified or SyncState.ReadonlyBlocked or SyncState.LocalNew))
            return [new RemoveLocal(b.NodeId, lp, false)]; // 9: içerik sunucu çöpünde

        // 10: yerel değişiklik korunur, erişilebilir en yakın yere yeni dosya olarak yüklenir.
        var list = new List<SyncAction> { new DeleteBase(b.NodeId, b.RelPath) };
        var parent = ctx.Parent(lp);
        var target = lp;
        if (!parent.Writable)
        {
            var name = RelPath.Name(lp);
            target = ctx.NameTaken(name) ? ConflictPath(name, ctx) : name;
            list.Add(new MoveLocal(null, lp, target));
            parent = new ParentInfo(ParentKind.Root, "");
        }
        list.Add(new Upload(target, parent.RelPath, parent.NodeId, null, null, OnConflictFail));
        list.Add(new Notify(NotifyKind.Recovered, target, $"{RelPath.Name(lp)} sunucuda silinmişti, yerel değişiklik yeniden yüklendi"));
        return list;
    }

    /// <summary>Yerelde silindi; uzakta var: 7, 8 ya da 17.</summary>
    private static List<SyncAction> PlanLocalDeleted(SyncItem b, RemoteObs? r, PlanContext ctx)
    {
        var node = r?.Node;
        var rp = r?.RelPath ?? b.RelPath;
        var access = node?.Access ?? b.Access;

        // 17: salt okunur ağaçta silme yüklenmez; öğe geri getirilir.
        if (!AccessLevels.CanEdit(access))
            return [new CreatePlaceholder(b.NodeId, rp, node), new Notify(NotifyKind.ReadOnly, rp, MsgReadOnly)];

        // Paylaşılan kökün kendisi silinemez.
        if (ctx.Parent(b.RelPath).Kind == ParentKind.VirtualShared)
            return [new CreatePlaceholder(b.NodeId, rp, node), new Notify(NotifyKind.Error, rp, MsgSharedRoot)];

        // 8: uzakta değişti/taşındı → çöpe atma, uzak öğeyi yeniden oluştur.
        if (r is not null && (RemoteContentChanged(b, node!) || RemoteSelfMoved(b, node!) || !SamePath(rp, b.RelPath)))
            return [new CreatePlaceholder(b.NodeId, rp, node)];

        // 7: klasörde tabanın bilmediği uzak veri varsa çöpe atılmaz.
        if (b.IsFolder && ctx.RemoteSubtreeChanged(b.NodeId))
            return [new CreatePlaceholder(b.NodeId, rp, node)];

        return [new TrashRemote(b.NodeId, b.RelPath, b.IsFolder)];
    }

    /// <summary>İki tarafta da var: 1–4, 12–19.</summary>
    private static List<SyncAction> PlanBothAlive(SyncItem b, LocalObs l, RemoteObs? r, PlanContext ctx)
    {
        var list = new List<SyncAction>();
        var node = r?.Node;
        var lp = l.RelPath;
        var rp = r?.RelPath ?? b.RelPath;

        // 18: rol değişti → salt okunur özniteliği
        var access = node?.Access ?? b.Access;
        if (node is not null && AccessLevels.CanEdit(access) != AccessLevels.CanEdit(b.Access))
            list.Add(new SetReadOnlyAttr(lp, !AccessLevels.CanEdit(access)));
        var readOnly = !AccessLevels.CanEdit(access);

        // Pin edilmiş ama hidrate olmayan yer tutucu
        if (!b.IsFolder && l.Pinned && !l.Hydrated) list.Add(new HydrateLocal(b.NodeId, lp));

        var localContent = !b.IsFolder && LocalContentChanged(b, l);
        var fingerprintOnly = !b.IsFolder && !localContent && FingerprintChanged(b, l);
        var remoteContent = node is not null && !b.IsFolder && RemoteContentChanged(b, node);
        var remoteSelfMoved = node is not null && RemoteSelfMoved(b, node);
        var localPathChanged = !string.Equals(lp, b.RelPath, StringComparison.Ordinal);
        var parentNow = ctx.Parent(lp);
        var localSelfMoved = localPathChanged
            && (!string.Equals(RelPath.Name(lp), b.Name, StringComparison.Ordinal) || parentNow.NodeId != b.ParentId);

        // 17: salt okunur ağaçta yerel değişiklik/taşıma yüklenmez
        if (readOnly && (localContent || localSelfMoved))
        {
            var home = remoteSelfMoved ? rp : b.RelPath;
            if (localSelfMoved) list.Add(new MoveLocal(b.NodeId, lp, home));
            if (localContent)
            {
                if (remoteContent)
                {
                    // Uzakta yeni sürüm var: yerel değişiklik çakışma adıyla yalnız yerelde saklanır.
                    var c = ConflictPath(home, ctx);
                    list.Add(new RenameLocalForConflict(b.NodeId, home, c));
                    list.Add(new CreatePlaceholder(b.NodeId, rp, node));
                    list.Add(new MarkReadonlyBlocked(null, c, MsgReadOnly));
                }
                else
                {
                    list.Add(new MarkReadonlyBlocked(b.NodeId, home, MsgReadOnly));
                }
            }
            list.Add(new Notify(NotifyKind.ReadOnly, home, MsgReadOnly));
            return list;
        }

        // Paylaşılan kökün kendisi taşınamaz
        if (localSelfMoved && ctx.Parent(b.RelPath).Kind == ParentKind.VirtualShared)
        {
            list.Add(new MoveLocal(b.NodeId, lp, b.RelPath));
            list.Add(new Notify(NotifyKind.Error, b.RelPath, MsgSharedRoot));
            return list;
        }

        // 4: iki tarafta içerik değişti
        if (localContent && remoteContent)
        {
            if (l.Sha256 is not null && node!.Sha256 is not null && string.Equals(l.Sha256, node.Sha256, StringComparison.OrdinalIgnoreCase))
            {
                if (remoteSelfMoved && !SamePathExact(lp, rp)) list.Add(new MoveLocal(b.NodeId, lp, rp));
                list.Add(new UpdateBase(b.NodeId, remoteSelfMoved ? rp : lp, node));
                return list;
            }
            var c = ConflictPath(lp, ctx);
            var cp = ctx.Parent(lp);
            list.Add(new RenameLocalForConflict(b.NodeId, lp, c));
            list.Add(new Upload(c, cp.RelPath, cp.NodeId, null, null, OnConflictFail));
            list.Add(l.Hydrated || l.Pinned ? new Download(node!, rp) : new CreatePlaceholder(b.NodeId, rp, node));
            list.Add(ConflictNotice(lp));
            return list;
        }

        // Yol: uzak kazanır (14); yalnız yerel taşındıysa PATCH (12/19); yalnız uzak taşındıysa yerelde taşı (13).
        string finalPath;
        if (remoteSelfMoved)
        {
            finalPath = rp;
            if (!SamePathExact(lp, rp))
            {
                if (!RelPath.SameKey(lp, rp) && ctx.LocalOnlyExistsAt(rp))
                    list.Add(new RenameLocalForConflict(null, rp, ConflictPath(rp, ctx)));
                list.Add(new MoveLocal(b.NodeId, lp, rp));
            }
        }
        else if (localSelfMoved)
        {
            var move = PlanLocalMove(b, lp, parentNow, ctx);
            list.AddRange(move);
            if (move.Any(a => a is MoveLocal or MarkError or MarkPending)) return list; // taşıma geri alındı / reddedildi
            finalPath = lp;
        }
        else
        {
            // yalnız üst klasörün taşınmasıyla değişen yol (alt öğeler kendi işlemine gerek duymaz)
            finalPath = !SamePathExact(rp, b.RelPath) ? rp : lp;
        }

        if (localContent)
        {
            // 2 / 15 / 16: yükle (yeni sürüm)
            var ifVersion = remoteSelfMoved ? node!.Version : b.RemoteVersion;
            var p = ctx.Parent(finalPath);
            list.Add(new Upload(finalPath, p.RelPath, p.NodeId, b.NodeId, ifVersion, OnConflictFail));
            return list;
        }

        if (remoteContent)
        {
            // 3: hidrate/pinliyse indir, değilse yer tutucuyu güncelle
            list.Add(l.Hydrated || l.Pinned ? new Download(node!, finalPath) : new UpdatePlaceholder(node!, finalPath));
            return list;
        }

        var baseStale = !SamePathExact(finalPath, b.RelPath) || fingerprintOnly
            || (node is not null && (node.Version != b.RemoteVersion || node.Access != b.Access))
            || b.State is SyncState.Error or SyncState.LocalModified or SyncState.ReadonlyBlocked;
        if (baseStale && !list.Any(a => a is PatchRemote))
            list.Add(new UpdateBase(b.NodeId, finalPath, node));
        return list; // 1: değişiklik yok
    }

    /// <summary>12 / 19: yerel taşıma ya da ad değişimi → PATCH (geçersiz hedefte geri alınır).</summary>
    private static List<SyncAction> PlanLocalMove(SyncItem b, string lp, ParentInfo parent, PlanContext ctx)
    {
        var name = RelPath.Name(lp);
        var check = NameRules.Check(name);
        if (!check.Ok) return [new MarkError(b.NodeId, lp, "Geçersiz ad: " + check.Reason)];
        if (parent.Kind == ParentKind.VirtualShared)
            return [new MoveLocal(b.NodeId, lp, b.RelPath), new Notify(NotifyKind.Error, b.RelPath, MsgVirtualShared)];
        if (parent.ReadOnly)
            return [new MoveLocal(b.NodeId, lp, b.RelPath), new Notify(NotifyKind.ReadOnly, b.RelPath, MsgReadOnly)];
        if (parent.Kind == ParentKind.Missing) return [new MarkPending(b.NodeId, lp, SyncState.Moving)];
        var targetOwner = parent.Kind == ParentKind.Root ? null : parent.OwnerId;
        var crossOwner = parent.Kind == ParentKind.Root
            ? b.Access != AccessLevels.Owner
            : targetOwner is not null && b.OwnerId is not null && targetOwner != b.OwnerId;
        if (crossOwner)
            return [new MoveLocal(b.NodeId, lp, b.RelPath), new Notify(NotifyKind.Error, b.RelPath, MsgCrossOwner)];

        var nameChanged = !string.Equals(name, b.Name, StringComparison.Ordinal);
        var parentChanged = parent.NodeId != b.ParentId;
        return [new PatchRemote(b.NodeId, b.RelPath, lp, nameChanged ? NameRules.Normalize(name) : null, parentChanged, parent.NodeId,
            parent.RelPath, b.RemoteVersion)];
    }

    // ================================================================== karşılaştırmalar

    private static bool FingerprintChanged(SyncItem b, LocalObs l) =>
        l.Hydrated && (l.Size != b.LocalSize || l.MtimeUtcTicks != b.LocalMtime);

    /// <summary>Yerel içerik tabandan farklı mı? Parmak izi değişti ve (biliniyorsa) sha256 uzak taban içeriğinden farklı.</summary>
    internal static bool LocalContentChanged(SyncItem b, LocalObs l)
    {
        if (b.IsFolder || l.IsDir || !FingerprintChanged(b, l)) return false;
        if (l.Sha256 is not null && b.RemoteSha256 is not null)
            return !string.Equals(l.Sha256, b.RemoteSha256, StringComparison.OrdinalIgnoreCase);
        return true;
    }

    internal static bool RemoteContentChanged(SyncItem b, RemoteNode n)
    {
        if (!n.IsFile) return false;
        if (n.Sha256 is not null && b.RemoteSha256 is not null)
            return !string.Equals(n.Sha256, b.RemoteSha256, StringComparison.OrdinalIgnoreCase);
        return n.Size != b.RemoteSize || (n.Version != b.RemoteVersion && !RemoteSelfMoved(b, n));
    }

    internal static bool RemoteSelfMoved(SyncItem b, RemoteNode n) =>
        n.ParentId != b.ParentId || !string.Equals(n.Name, b.Name, StringComparison.Ordinal);

    private static bool SamePath(string a, string b) => RelPath.SameKey(a, b);

    private static bool SamePathExact(string a, string b) => string.Equals(a, b, StringComparison.Ordinal);

    // ================================================================== yardımcılar

    /// <summary>Aynı klasörde çakışma kopyası yolu.</summary>
    public static string ConflictPath(string relPath, PlanContext ctx)
    {
        var dir = RelPath.Parent(relPath);
        var name = ConflictNamer.Make(RelPath.Name(relPath), ctx.MachineName, ctx.LocalNow, n => ctx.NameTaken(RelPath.Combine(dir, n)));
        return RelPath.Combine(dir, name);
    }

    private static Notify ConflictNotice(string relPath) =>
        new(NotifyKind.Conflict, relPath, $"Çakışma: {RelPath.Name(relPath)} — iki sürüm de saklandı");

    private static bool RequiresNetwork(SyncAction a) => a switch
    {
        Upload or CreateRemoteFolder or PatchRemote or TrashRemote or Download or HydrateLocal => true,
        CreatePlaceholder c => c.Node is null,
        _ => false,
    };

    private static SyncAction Offline(PlanInput input, IReadOnlyList<SyncAction> actions)
    {
        var first = actions.First(RequiresNetwork);
        var state = first switch
        {
            Upload u when u.TargetNodeId is null => SyncState.LocalNew,
            Upload => SyncState.LocalModified,
            CreateRemoteFolder => SyncState.LocalNew,
            PatchRemote => SyncState.Moving,
            TrashRemote => SyncState.Trashing,
            _ => SyncState.Downloading,
        };
        return new MarkPending(input.Base?.NodeId, input.Local?.RelPath ?? input.Base?.RelPath ?? first.RelPath, state);
    }

    // ================================================================== sıralama ve koruma

    private static int Phase(SyncAction a) => a switch
    {
        DeleteBase or RenameLocalForConflict => 0,
        CreateRemoteFolder => 1,
        CreatePlaceholder c when c.IsDir => 1,
        MoveLocal or PatchRemote => 2,
        Upload or Download or CreatePlaceholder or UpdatePlaceholder or BindExisting or HydrateLocal => 3,
        UpdateBase or SetReadOnlyAttr or MarkReadonlyBlocked or MarkError or MarkPending or Notify => 4,
        TrashRemote or RemoveLocal => 5,
        _ => 6,
    };

    /// <summary>
    /// Sıra kuralları (§5.5): (a) klasör oluşturma çocuklarından önce (sığdan derine); (b) silmeler en sona, derinden sığa;
    /// (c) taşımalar silmelerden önce; (d) aynı işlem bir kez. Bir öğenin kendi işlem dizisinin sırası korunur (kararlı sıralama).
    /// Ayrıca üst klasörü de çöpe atılan/kaldırılan öğelerin ayrı silme işlemleri birleştirilir.
    /// </summary>
    public static IReadOnlyList<SyncAction> Order(IEnumerable<SyncAction> actions)
    {
        var list = actions.Distinct().ToList();
        var trashedDirs = list.OfType<TrashRemote>().Where(t => t.IsDir).Select(t => t.RelPath).ToList();
        var removedDirs = list.OfType<RemoveLocal>().Where(t => t.IsDir).Select(t => t.RelPath).ToList();
        list.RemoveAll(a => a switch
        {
            TrashRemote t => trashedDirs.Any(d => RelPath.IsUnder(t.RelPath, d)),
            RemoveLocal rl => removedDirs.Any(d => RelPath.IsUnder(rl.RelPath, d)),
            _ => false,
        });
        return list
            .Select((a, i) => (a, i))
            .OrderBy(x => Phase(x.a))
            .ThenBy(x => Phase(x.a) == 5 ? -RelPath.Depth(x.a.RelPath) : Phase(x.a) is 1 or 2 or 3 ? RelPath.Depth(x.a.RelPath) : 0)
            .ThenBy(x => x.i)
            .Select(x => x.a)
            .ToList();
    }

    /// <summary>
    /// Toplu silme koruması (§5.8): tek turda eşikten fazla öğe silinecekse o yöndeki silmeler bekletilir ve kullanıcıya sorulur.
    /// </summary>
    /// <param name="totalItems">Durum veritabanındaki öğe sayısı.</param>
    public static IReadOnlyList<SyncAction> GuardMassDelete(IReadOnlyList<SyncAction> actions, int totalItems)
    {
        var result = actions.ToList();
        Hold<TrashRemote>(true);
        Hold<RemoveLocal>(false);
        return result;

        void Hold<T>(bool remote) where T : SyncAction
        {
            var held = result.OfType<T>().Cast<SyncAction>().ToList();
            var n = held.Count;
            if (n > MassDeleteAbsolute || (n >= MassDeleteMinimum && n > totalItems * MassDeleteRatio))
            {
                result.RemoveAll(a => a is T);
                result.Add(new AskMassDelete(n, remote, held));
            }
        }
    }
}
