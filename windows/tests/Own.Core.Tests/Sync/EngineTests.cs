using Own.Core.Platform;
using Own.Core.State;
using Own.Core.Sync;
using Own.Core.Tests.Fakes;

namespace Own.Core.Tests.Sync;

/// <summary>Motor uçtan uca: sahte sunucu + bellek içi ağaç; her test bir ya da birkaç uzlaştırma turu çalıştırır.</summary>
public sealed class EngineTests : IDisposable
{
    private sealed class Notices : INotifier
    {
        public List<string> Items { get; } = [];
        public void Notify(NoticeLevel level, string title, string message) => Items.Add(message);
    }

    private readonly TempDir _dir = new();
    private readonly StateStore _store;
    private readonly FakeServer _server = new();
    private readonly TreeFileSystem _fs = new();
    private readonly Notices _notices = new();
    private readonly SyncEngine _engine;

    public EngineTests()
    {
        _store = StateStore.Open(_dir.File("state.db"));
        _engine = new SyncEngine(TestApi.Client(_server.Handler), _store, _fs, _fs, _notices, new FakeClock(),
            new SyncOptions { MachineName = "PC", LongPoll = false, Coalesce = TimeSpan.Zero });
    }

    public void Dispose()
    {
        _store.Dispose();
        _dir.Dispose();
    }

    private Task<string> Pass(bool full = true) => _engine.RunSinglePassAsync(full);

    [Fact]
    public async Task Ilk_Eslitleme_Uzak_Agac_Yer_Tutucu_Olarak_Gelir()
    {
        var f = _server.AddFolder("Belgeler");
        _server.AddFile("a.txt", "merhaba", f);
        _server.AddFile("kök.txt", "x");

        Assert.Equal("Done", await Pass());

        Assert.True(_fs.Items["Belgeler"].IsDir);
        var a = _fs.Items["Belgeler\\a.txt"];
        Assert.True(a.Placeholder);
        Assert.False(a.Hydrated); // içerik istenene kadar inmez
        Assert.Equal(7, a.Size);
        Assert.True(_fs.Exists("kök.txt"));
        Assert.Equal(3, _store.Count);
        Assert.Equal(EngineState.Idle, _engine.Status.State);
        Assert.DoesNotContain(_server.Calls, c => c.StartsWith("POST", StringComparison.Ordinal)); // sunucuya yazılmaz
    }

    [Fact]
    public async Task Yerel_Yeni_Dosya_Ve_Klasor_Yuklenir()
    {
        await Pass();
        _fs.MakeDir("Proje");
        _fs.WriteFile("Proje\\not.txt", "yerel içerik");

        Assert.Equal("Done", await Pass(false));

        var folder = _server.Find("Proje");
        Assert.NotNull(folder);
        var file = _server.Find("not.txt");
        Assert.NotNull(file);
        Assert.Equal(folder!.Id, file!.Parent);
        Assert.Equal("yerel içerik", System.Text.Encoding.UTF8.GetString(file.Content));
        Assert.True(_fs.Items["Proje\\not.txt"].InSync);
        Assert.Equal(EngineState.Idle, _engine.Status.State);

        // Değişiklik yoksa ikinci tur sunucuya yazmaz
        var before = _server.Calls.Count(c => !c.StartsWith("GET", StringComparison.Ordinal));
        await Pass(false);
        Assert.Equal(before, _server.Calls.Count(c => !c.StartsWith("GET", StringComparison.Ordinal)));
    }

    [Fact]
    public async Task Uzakta_Cope_Atilan_Yerelden_Kalkar()
    {
        var id = _server.AddFile("eski.txt", "1");
        _server.AddFile("kalan.txt", "2");
        await Pass();
        Assert.True(_fs.Exists("eski.txt"));

        _server.Trash(id);
        await Pass(false);

        Assert.False(_fs.Exists("eski.txt"));
        Assert.True(_fs.Exists("kalan.txt"));
    }

    [Fact]
    public async Task Yerelde_Silinen_Sunucuda_Cope_Gider_Kalici_Silinmez()
    {
        var id = _server.AddFile("sil.txt", "1");
        _server.AddFile("kalan.txt", "2");
        await Pass();

        _fs.Delete("sil.txt", false);
        await Pass(false);

        Assert.True(_server.Get(id).Trashed); // çöpte, düğüm duruyor
        Assert.Contains("POST nodes/trash", _server.Calls);
        Assert.False(_server.Get(_server.Find("kalan.txt")!.Id).Trashed);
    }

    [Fact]
    public async Task Uzak_Ad_Degisikligi_Yerelde_Uygulanir()
    {
        var id = _server.AddFile("ilk.txt", "1");
        await Pass();

        _server.Rename(id, "ikinci.txt");
        await Pass(false);

        Assert.False(_fs.Exists("ilk.txt"));
        Assert.True(_fs.Exists("ikinci.txt"));
    }

    [Fact]
    public async Task Yerel_Ad_Degisikligi_Sunucuya_Gider()
    {
        var id = _server.AddFile("rapor.txt", "1");
        await Pass();

        _fs.Move("rapor.txt", "rapor-son.txt");
        await Pass(false);

        Assert.Equal("rapor-son.txt", _server.Get(id).Name);
        Assert.False(_server.Get(id).Trashed);
    }

    [Fact]
    public async Task Oturum_Dusunce_SignedOut()
    {
        _server.Unauthorized = true;
        Assert.Equal("SignedOut", await Pass());
        Assert.Equal(EngineState.SignedOut, _engine.Status.State);
    }
    [Fact]
    public async Task Uzak_Icerik_Degisikligi_Yerel_Kopyayi_Bayat_Birakmaz()
    {
        var id = _server.AddFile("tablo.txt", "v1");
        await Pass();
        // kullanıcı dosyayı açtı: hidrate (sunucu içeriği yerelde)
        var it = _fs.Items["tablo.txt"];
        it.Data = "v1"u8.ToArray();
        it.Hydrated = true;

        _server.Write(id, "v2-uzun");
        await Pass(false);

        var now = _fs.Items["tablo.txt"];
        Assert.Equal(7, now.Size);
        Assert.True(!now.Hydrated || _fs.Text("tablo.txt") == "v2-uzun");
        Assert.Equal("v2-uzun", System.Text.Encoding.UTF8.GetString(_server.Get(id).Content)); // sunucu ezilmedi
    }

    [Fact]
    public async Task Iki_Tarafta_Degisiklik_Iki_Surumu_De_Korur()
    {
        var id = _server.AddFile("ortak.txt", "taban");
        await Pass();
        var it = _fs.Items["ortak.txt"];
        it.Data = "taban"u8.ToArray();
        it.Hydrated = true;

        _server.Write(id, "uzak değişiklik");
        _fs.WriteFile("ortak.txt", "yerel değişiklik");
        for (var i = 0; i < 3; i++) await Pass(false);

        var serverTexts = _server.Nodes.Where(n => !n.Trashed && n.Kind == "file")
            .Select(n => System.Text.Encoding.UTF8.GetString(n.Content)).ToList();
        var localTexts = _fs.Items.Where(kv => !kv.Value.IsDir && kv.Value.Hydrated).Select(kv => _fs.Text(kv.Key)).ToList();
        var all = serverTexts.Concat(localTexts).ToList();
        Assert.Contains("uzak değişiklik", all);
        Assert.Contains("yerel değişiklik", all);
        Assert.Contains("yerel değişiklik", serverTexts); // yerel sürüm sunucuya (çakışma kopyası olarak) ulaştı
        Assert.True(_fs.Items.Count(kv => !kv.Value.IsDir) >= 2);
    }
}
