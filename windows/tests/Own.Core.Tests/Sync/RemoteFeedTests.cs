using Own.Core.State;
using Own.Core.Sync;
using Own.Core.Tests.Fakes;

namespace Own.Core.Tests.Sync;

public class RemoteFeedTests
{
    private static string Row(long seq, string id, string op, string? node, bool subtree = false) =>
        $$"""{"seq":{{seq}},"node_id":"{{id}}","op":"{{op}}","at":"2026-12-05T10:00:00Z","subtree":{{(subtree ? "true" : "false")}},"node":{{node ?? "null"}}}""";

    [Fact]
    public async Task Sayfalama_Birlestirme_ve_Imlec_Yalniz_Commit_Ile()
    {
        using var d = new TempDir();
        using var store = StateStore.Open(d.File("s.db"));
        store.Cursor = 10;
        var h = new FakeHandler(
            FakeHandler.Json(200, $$"""{"changes":[{{Row(11, "a", "create", TestApi.Node("a", "a.txt"))}},{{Row(12, "b", "create", TestApi.Node("b", "b.txt"))}}],"cursor":12,"more":true}"""),
            FakeHandler.Json(200, $$"""{"changes":[{{Row(13, "a", "rename", TestApi.Node("a", "A2.txt", version: 2))}},{{Row(14, "b", "trash", null)}}],"cursor":14,"more":false}"""));
        var feed = new RemoteFeed(TestApi.Client(h), store);
        var batch = await feed.PullAsync();
        Assert.Equal("?cursor=10&limit=1000", h.Requests[0].Uri.Query);
        Assert.Equal("?cursor=12&limit=1000", h.Requests[1].Uri.Query);
        Assert.Equal(14, batch.Cursor);
        Assert.Equal(2, batch.Rows.Count);
        Assert.Equal("A2.txt", batch.Rows[0].Node!.Name); // son durum geçerli
        Assert.True(batch.Rows[1].IsGone);
        Assert.Equal(10, store.Cursor); // işlenmeden kalıcı değil

        // "çökme": commit olmadan yeni süreç aynı satırları yeniden okur
        var h2 = new FakeHandler(FakeHandler.Json(200, """{"changes":[],"cursor":14,"more":false}"""));
        await new RemoteFeed(TestApi.Client(h2), store).PullAsync();
        Assert.Equal("?cursor=10&limit=1000", h2.Requests[0].Uri.Query);

        store.InTransaction(() => feed.CommitCursor(batch.Cursor));
        Assert.Equal(14, store.Cursor);
        feed.CommitCursor(5); // geri gitmez
        Assert.Equal(14, store.Cursor);
    }

    [Fact]
    public async Task Subtree_Klasorleri_Listelenir()
    {
        using var d = new TempDir();
        using var store = StateStore.Open(d.File("s.db"));
        var h = new FakeHandler(FakeHandler.Json(200,
            $$"""{"changes":[{{Row(1, "s1", "share", TestApi.Node("s1", "Proje", kind: "folder", access: "editor"), subtree: true)}},{{Row(2, "x", "restore", TestApi.Node("x", "x.txt"), subtree: true)}}],"cursor":2,"more":false}"""));
        var b = await new RemoteFeed(TestApi.Client(h), store).PullAsync();
        Assert.Equal(["s1"], b.SubtreeFolderIds);
    }

    [Fact]
    public async Task Wait_Imlecle_Sorar()
    {
        using var d = new TempDir();
        using var store = StateStore.Open(d.File("s.db"));
        store.Cursor = 7;
        var h = new FakeHandler(FakeHandler.Json(200, """{"changed":true,"cursor":9}"""));
        Assert.True(await new RemoteFeed(TestApi.Client(h), store).WaitAsync());
        Assert.Equal("?cursor=7&timeout=25", h.Requests[0].Uri.Query);
    }

    [Fact]
    public async Task Ilk_Eşitleme_Tam_Dokum_Oncesi_Imlec()
    {
        using var d = new TempDir();
        using var store = StateStore.Open(d.File("s.db"));
        var h = new FakeHandler((req, _) => (req.RequestUri!.AbsolutePath, req.RequestUri.Query) switch
        {
            ("/api/v1/changes/wait", _) => FakeHandler.Json(200, """{"changed":true,"cursor":50}"""),
            ("/api/v1/nodes", "?parent=root") => FakeHandler.Json(200, $$"""{"folder":null,"nodes":[{{TestApi.Node("f1", "Belgeler", kind: "folder")}},{{TestApi.Node("n1", "a.txt")}}]}"""),
            ("/api/v1/nodes", "?parent=f1") => FakeHandler.Json(200, $$"""{"folder":{"id":"f1","name":"Belgeler","path":[]},"nodes":[{{TestApi.Node("n2", "b.txt", "f1")}}]}"""),
            ("/api/v1/shared-with-me", _) => FakeHandler.Json(200, $$"""{"nodes":[{{TestApi.Node("s1", "Proje", "x", kind: "folder", access: "viewer")}}]}"""),
            ("/api/v1/nodes", "?parent=s1") => FakeHandler.Json(200, $$"""{"folder":null,"nodes":[{{TestApi.Node("s2", "plan.docx", "s1", access: "viewer")}}]}"""),
            _ => FakeHandler.Error(404, "not_found"),
        });
        var dump = await new RemoteFeed(TestApi.Client(h), store).DumpAsync();
        Assert.Equal(50, dump.Cursor);
        Assert.Equal(["f1", "n1", "n2", "s1", "s2"], dump.Nodes.Select(n => n.Id).OrderBy(x => x));
        Assert.Equal([new SharedRoot("s1", "Ayşe")], dump.SharedRoots);
        Assert.Equal("/api/v1/changes/wait", h.Requests[0].Uri.AbsolutePath); // önce imleç
        var map = PathMap.From(dump.Nodes, dump.SharedRoots);
        Assert.Equal("Belgeler\\b.txt", map.PathOf("n2"));
        Assert.Equal("Benimle paylaşılanlar\\Proje\\plan.docx", map.PathOf("s2"));
    }
}
