using Own.Core.Model;
using Own.Core.Sync;
using static Own.Core.Tests.Sync.P;

namespace Own.Core.Tests.Sync;

public class ReconcilerTests
{
    private static readonly SyncItem F1 = Dir("Belgeler", "f1");
    private static readonly SyncItem N1 = Base();

    private static RemoteSnapshot Full(params (RemoteNode Node, string Path)[] nodes) =>
        new(nodes.ToDictionary(n => n.Node.Id, n => new RemoteObs(n.Node, n.Path)), Complete: true);

    private static RemoteSnapshot Incremental(params (string Id, RemoteObs Obs)[] rows) =>
        new(rows.ToDictionary(r => r.Id, r => r.Obs), Complete: false);

    private static RemoteSnapshot Same() => Full((Node("f1", "Belgeler", null, kind: "folder"), "Belgeler"), (Node(), "Belgeler\\a.txt"));

    private static IReadOnlyList<SyncAction> Run(IReadOnlyList<SyncItem> bases, IReadOnlyList<LocalObs> locals, RemoteSnapshot remote,
        Func<LocalObs, string?>? hash = null, PlanContext? ctx = null) =>
        Reconciler.PlanAll(bases, locals, remote, ctx ?? Ctx(), PathMap.SharedFolderName, hash);

    private static LocalObs FolderObs(string p, string fid) => Local(p, dir: true, fid: fid);

    [Fact]
    public void Acilis_Her_Sey_Esit_Islem_Yok() =>
        Assert.Empty(Run([F1, N1], [FolderObs("Belgeler", "fid-f1"), Local()], Same()));

    [Fact]
    public void FileId_Ile_Tasima_Tespiti_Patch()
    {
        var a = Run([F1, Dir("Arşiv", "f2"), N1], [FolderObs("Belgeler", "fid-f1"), FolderObs("Arşiv", "fid-f2"), Local("Arşiv\\b.txt")], Incremental());
        Assert.Equal([new PatchRemote("n1", "Belgeler\\a.txt", "Arşiv\\b.txt", "b.txt", true, "f2", "Arşiv", 3)], a);
    }

    [Fact]
    public void Ayni_Yolda_Farkli_FileId_Ayni_Oge_Sayilir()
    {
        // Office: geçici dosyaya yaz → özgünü sil → yeniden adlandır. FileId değişir, yol aynı kalır.
        var a = Run([F1, N1], [FolderObs("Belgeler", "fid-f1"), Local(size: 12, mtime: 300, fid: "yeni-fid")], Incremental(), _ => ShaB);
        Assert.Equal([new Upload("Belgeler\\a.txt", "Belgeler", "f1", "n1", 3, "fail")], a);
    }

    [Fact]
    public void Mtime_Degisti_Icerik_Ayni_Yukleme_Yok()
    {
        var hashed = 0;
        var a = Run([F1, N1], [FolderObs("Belgeler", "fid-f1"), Local(mtime: 999)], Incremental(), _ => { hashed++; return ShaA; });
        Assert.Equal(1, hashed);
        Assert.Equal([new UpdateBase("n1", "Belgeler\\a.txt", null)], a);
    }

    [Fact]
    public void Degismeyen_Dosya_Icin_Hash_Hesaplanmaz()
    {
        var hashed = 0;
        Run([F1, N1], [FolderObs("Belgeler", "fid-f1"), Local()], Incremental(), _ => { hashed++; return ShaA; });
        Assert.Equal(0, hashed);
    }

    [Fact]
    public void Tam_Dokumde_Olmayan_Dugum_Silinmis_Sayilir()
    {
        var a = Run([F1, N1], [FolderObs("Belgeler", "fid-f1"), Local()], Full((Node("f1", "Belgeler", null, kind: "folder"), "Belgeler")));
        Assert.Equal([new RemoveLocal("n1", "Belgeler\\a.txt", false)], a);
    }

    [Fact]
    public void Artimli_Akista_Olmayan_Dugum_Degismemis_Sayilir() =>
        Assert.Empty(Run([F1, N1], [FolderObs("Belgeler", "fid-f1"), Local()], Incremental()));

    [Fact]
    public void Sunucu_Geri_Yuklenmis_Hicbir_Sey_Silinmez_Yereller_Yuklenir()
    {
        var remote = new RemoteSnapshot(new Dictionary<string, RemoteObs>(), Complete: true, ServerRestored: true);
        var a = Run([F1, N1], [FolderObs("Belgeler", "fid-f1"), Local()], remote);
        Assert.DoesNotContain(a, x => x is RemoveLocal or TrashRemote);
        Assert.Contains(new DeleteBase("f1", "Belgeler"), a);
        Assert.Contains(new DeleteBase("n1", "Belgeler\\a.txt"), a);
        Assert.Contains(new CreateRemoteFolder("Belgeler", "", null), a);
        Assert.Contains(new Upload("Belgeler\\a.txt", "Belgeler", null, null, null, "fail"), a);
        Assert.True(a.ToList().FindIndex(x => x is CreateRemoteFolder) < a.ToList().FindIndex(x => x is Upload));
    }

    [Fact]
    public void Yerelde_Silinen_Klasor_Bilinmeyen_Uzak_Cocuk_Varsa_Copa_Atilmaz()
    {
        var remote = Full((Node("f1", "Belgeler", null, kind: "folder"), "Belgeler"), (Node(), "Belgeler\\a.txt"),
            (Node("n9", "yeni.txt", "f1", sha: ShaB), "Belgeler\\yeni.txt"));
        var a = Run([F1, N1], [], remote);
        Assert.DoesNotContain(a, x => x is TrashRemote { NodeId: "f1" });
        Assert.Contains(new CreatePlaceholder("f1", "Belgeler", remote.Nodes["f1"].Node), a);
        Assert.Contains(new CreatePlaceholder("n9", "Belgeler\\yeni.txt", remote.Nodes["n9"].Node), a);
        Assert.Contains(new TrashRemote("n1", "Belgeler\\a.txt", false), a); // bilinen, değişmemiş çocuk tek başına çöpe
    }

    [Fact]
    public void Yerelde_Silinen_Klasor_Tek_Islemle_Cope()
    {
        var a = Run([F1, N1], [], Incremental());
        Assert.Equal([new TrashRemote("f1", "Belgeler", true)], a);
    }

    [Fact]
    public void Yerel_Yeni_ve_Uzak_Yeni_Ayni_Icerik_Baglanir()
    {
        var n = Node("n7", "b.txt", "f1", sha: ShaB);
        var a = Run([F1], [FolderObs("Belgeler", "fid-f1"), Local("Belgeler\\b.txt", fid: "x")], Incremental(("n7", R(n, "Belgeler\\b.txt"))), _ => ShaB);
        Assert.Equal([new BindExisting(n, "Belgeler\\b.txt")], a);
    }

    [Fact]
    public void Sanal_Klasor_Yuklenmez_Icine_Konan_Dosya_Hata()
    {
        var a = Run([], [FolderObs(PathMap.SharedFolderName, "v"), Local(PathMap.SharedFolderName + "\\x.txt", fid: "x")], Incremental());
        Assert.Equal([new MarkError(null, PathMap.SharedFolderName + "\\x.txt", Planner.MsgVirtualShared)], a);
    }

    [Fact]
    public void Yeni_Klasor_ve_Icindeki_Dosya_Sirali()
    {
        var a = Run([], [Local("Yeni\\Alt\\b.txt", fid: "b"), FolderObs("Yeni\\Alt", "alt"), FolderObs("Yeni", "y")], Incremental());
        Assert.Equal(
        [
            new CreateRemoteFolder("Yeni", "", null),
            new CreateRemoteFolder("Yeni\\Alt", "Yeni", null),
            new Upload("Yeni\\Alt\\b.txt", "Yeni\\Alt", null, null, null, "fail"),
        ], a);
    }

    [Fact]
    public void Uzakta_Silinen_Klasor_Yerelde_Degisen_Cocuk_Korunur()
    {
        var a = Run([F1, N1], [FolderObs("Belgeler", "fid-f1"), Local(size: 11, mtime: 200)],
            Incremental(("f1", RemoteObs.Deleted), ("n1", RemoteObs.Deleted)), _ => ShaC);
        Assert.DoesNotContain(a, x => x is RemoveLocal or TrashRemote);
        Assert.Contains(new DeleteBase("f1", "Belgeler"), a);
        Assert.Contains(new Upload("Belgeler\\a.txt", "Belgeler", null, null, null, "fail"), a);
    }

    [Fact]
    public void Salt_Okunur_Agacta_Yeni_Klasor_Engellenir()
    {
        var shared = PathMap.SharedFolderName;
        var s2 = Dir(shared + "\\Okuma", "s2", "x", "viewer", 3);
        var a = Run([s2], [FolderObs(shared, "v"), FolderObs(shared + "\\Okuma", "fid-s2"), FolderObs(shared + "\\Okuma\\Yeni", "y"),
            Local(shared + "\\Okuma\\Yeni\\a.txt", fid: "a")], Incremental());
        Assert.Contains(new MarkReadonlyBlocked(null, shared + "\\Okuma\\Yeni", Planner.MsgReadOnly), a);
        Assert.Contains(new MarkReadonlyBlocked(null, shared + "\\Okuma\\Yeni\\a.txt", Planner.MsgReadOnly), a);
        Assert.DoesNotContain(a, x => x is Upload or CreateRemoteFolder);
    }

    [Fact]
    public void Toplu_Silme_Sorulur()
    {
        var bases = Enumerable.Range(0, 100).Select(i => Base($"d{i}.txt", "n" + i, null)).ToList();
        var locals = bases.Skip(40).Select(b => Local(b.RelPath, fid: "fid-" + b.NodeId)).ToList();
        var a = Run(bases, locals, Incremental());
        var ask = Assert.Single(a.OfType<AskMassDelete>());
        Assert.Equal(40, ask.Count);
        Assert.DoesNotContain(a, x => x is TrashRemote);
    }

    [Fact]
    public void Uzaktan_Tasinan_Klasor_Yalniz_Klasor_Tasinir()
    {
        var f1 = Node("f1", "Belgeler", "f2", ver: 2, kind: "folder");
        var a = Run([Dir("Arşiv", "f2"), F1, N1], [FolderObs("Arşiv", "fid-f2"), FolderObs("Belgeler", "fid-f1"), Local()],
            Incremental(("f1", R(f1, "Arşiv\\Belgeler")), ("n1", R(Node(), "Arşiv\\Belgeler\\a.txt"))));
        Assert.Equal(new MoveLocal("f1", "Belgeler", "Arşiv\\Belgeler"), a[0]);
        Assert.Single(a.OfType<MoveLocal>());
        Assert.Contains(new UpdateBase("n1", "Arşiv\\Belgeler\\a.txt", Node()), a);
    }
}
