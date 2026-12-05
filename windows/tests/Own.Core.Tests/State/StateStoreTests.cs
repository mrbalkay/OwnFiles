using Microsoft.Data.Sqlite;
using Own.Core.Model;
using Own.Core.State;
using Own.Core.Tests.Fakes;

namespace Own.Core.Tests.State;

public class StateStoreTests
{
    private static SyncItem Item(string id, string rel, string? parent = null, string kind = "file") => new()
    {
        NodeId = id, ParentId = parent, Kind = kind, Name = rel.Split('\\')[^1], RelPath = rel, RemoteVersion = 1,
        RemoteSha256 = new string('a', 64), RemoteSize = 3, LocalSize = 3, LocalMtime = 638000000000000000, LocalFileId = "fid-" + id,
        State = SyncState.Synced,
    };

    [Fact]
    public void Sema_Olusur_ve_Surum_Yazilir()
    {
        using var d = new TempDir();
        using (var s = StateStore.Open(d.File("state.db")))
        {
            Assert.Equal(StateStore.SchemaVersion, s.Schema);
            Assert.Equal(0, s.Cursor);
        }
        using var s2 = StateStore.Open(d.File("state.db")); // yeniden açmak idempotent
        Assert.Equal(StateStore.SchemaVersion, s2.Schema);
    }

    [Fact]
    public void Daha_Yeni_Sema_Reddedilir()
    {
        using var d = new TempDir();
        using (var s = StateStore.Open(d.File("state.db"))) s.SetMeta("schema", "99");
        Assert.Throws<InvalidOperationException>(() => StateStore.Open(d.File("state.db")));
    }

    [Fact]
    public void Ekle_Oku_Guncelle_Sil()
    {
        using var d = new TempDir();
        using var s = StateStore.Open(d.File("state.db"));
        s.Upsert(Item("f1", "Belgeler", kind: "folder"));
        s.Upsert(Item("n1", "Belgeler\\Kira.pdf", "f1") with { RetryAt = DateTimeOffset.Parse("2026-12-05T10:00:00Z"), Attempts = 2, State = SyncState.Error, Error = "x" });
        var n = s.ByNode("n1")!;
        Assert.Equal("Belgeler\\Kira.pdf", n.RelPath);
        Assert.Equal(SyncState.Error, n.State);
        Assert.Equal(DateTimeOffset.Parse("2026-12-05T10:00:00Z"), n.RetryAt);
        Assert.Equal(2, n.Attempts);
        Assert.Equal("n1", s.ByPath("belgeler/KIRA.PDF")!.NodeId);
        Assert.Equal("n1", s.ByFileId("fid-n1")!.NodeId);
        Assert.Single(s.Children("f1"));
        Assert.Single(s.Children(null));
        Assert.Single(s.Descendants("Belgeler"));
        s.Upsert(n with { RelPath = "Belgeler\\Kira2.pdf", Name = "Kira2.pdf" });
        Assert.Null(s.ByPath("Belgeler\\Kira.pdf"));
        Assert.Equal(2, s.Count);
        s.Delete("n1");
        Assert.Null(s.ByNode("n1"));
    }

    [Fact]
    public void Path_Key_Tekil_NFD_NFC_ve_Harf_Duyarsiz()
    {
        using var d = new TempDir();
        using var s = StateStore.Open(d.File("state.db"));
        s.Upsert(Item("n1", "Ödev.pdf"));
        Assert.Throws<SqliteException>(() => s.Upsert(Item("n2", "ÖDEV.pdf")));
    }

    [Fact]
    public void Islem_Istisnada_Geri_Alinir()
    {
        using var d = new TempDir();
        using var s = StateStore.Open(d.File("state.db"));
        Assert.Throws<InvalidOperationException>(() => s.InTransaction(() =>
        {
            s.Upsert(Item("n1", "a.txt"));
            s.Cursor = 5;
            throw new InvalidOperationException("çökme");
        }));
        Assert.Null(s.ByNode("n1"));
        Assert.Equal(0, s.Cursor);
    }

    [Fact]
    public void Cokme_Kapatmadan_Yeniden_Acinca_Son_Commit_Durumu()
    {
        using var d = new TempDir();
        var a = StateStore.Open(d.File("state.db"));
        a.Upsert(Item("n1", "a.txt"));
        a.Cursor = 42;
        // "çökme": a kapatılmadan ikinci bağlantı açılır (WAL'deki commit'li veri görünür)
        using var b = StateStore.Open(d.File("state.db"));
        Assert.NotNull(b.ByNode("n1"));
        Assert.Equal(42, b.Cursor);
        a.Dispose();
    }

    [Fact]
    public void Etkinlik_200_ile_Sinirli_Yeni_Once()
    {
        using var d = new TempDir();
        using var s = StateStore.Open(d.File("state.db"));
        var t = DateTimeOffset.Parse("2026-12-05T10:00:00Z");
        s.InTransaction(() =>
        {
            for (var i = 0; i < 250; i++) s.AddActivity(t.AddSeconds(i), ActivityKinds.Uploaded, $"d{i}.txt");
        });
        var list = s.RecentActivity();
        Assert.Equal(200, list.Count);
        Assert.Equal("d249.txt", list[0].RelPath);
        Assert.Equal(t.AddSeconds(249), list[0].At);
    }
}
