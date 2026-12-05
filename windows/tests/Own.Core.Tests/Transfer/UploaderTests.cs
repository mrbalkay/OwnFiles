using System.Net;
using System.Security.Cryptography;
using System.Text.RegularExpressions;
using Own.Core.Api;
using Own.Core.State;
using Own.Core.Tests.Fakes;
using Own.Core.Transfer;

namespace Own.Core.Tests.Transfer;

public class UploaderTests
{
    private const long Chunk = 52428800;
    private const long Mtime = 638000000000000000; // 2022-08-…
    private static readonly string NodeJson = TestApi.Node("n1", "a.bin", version: 4);

    /// <summary>Basit sahte yükleme sunucusu: alınan baytları sayar, isteğe göre hata enjekte eder.</summary>
    private sealed class FakeUploadServer
    {
        public long Received;
        public int Posts, Puts, StatusCalls;
        public long Size;
        public Func<int, long, HttpResponseMessage?>? PutHook; // (put sırası, offset) → yanıtı değiştir
        public bool StatusNotFound;
        public readonly List<long> PutOffsets = [];
        public readonly List<string> PutQueries = [];
        public string? LastPostBody;

        public HttpResponseMessage Handle(HttpRequestMessage req, byte[] body)
        {
            var path = req.RequestUri!.AbsolutePath;
            if (req.Method == HttpMethod.Post && path.EndsWith("/uploads"))
            {
                Posts++;
                LastPostBody = System.Text.Encoding.UTF8.GetString(body);
                Size = long.Parse(Regex.Match(LastPostBody, "\"size\":(\\d+)").Groups[1].Value);
                Received = 0;
                return FakeHandler.Json(201, $$"""{"id":"u-1","chunk_size":{{Chunk}},"received":0}""");
            }
            if (req.Method == HttpMethod.Get && path.EndsWith("/uploads/u-1"))
            {
                StatusCalls++;
                return StatusNotFound ? FakeHandler.Error(404, "not_found") : FakeHandler.Json(200, $$"""{"received":{{Received}}}""");
            }
            if (req.Method == HttpMethod.Put)
            {
                Puts++;
                var offset = long.Parse(Regex.Match(req.RequestUri.Query, "offset=(\\d+)").Groups[1].Value);
                PutOffsets.Add(offset);
                PutQueries.Add(req.RequestUri.Query);
                if (PutHook?.Invoke(Puts, offset) is { } hooked) return hooked;
                if (offset != Received) return FakeHandler.Error(409, "offset_mismatch", $",\"received\":{Received}");
                Received += body.Length;
                var complete = req.RequestUri.Query.Contains("complete=1") && Received == Size;
                return FakeHandler.Json(200, complete
                    ? $$$"""{"received":{{{Received}}},"complete":{"status":"versioned","node":{{{NodeJson}}}}}"""
                    : $$"""{"received":{{Received}}}""");
            }
            return FakeHandler.Error(500, "unexpected");
        }
    }

    private static (Uploader, FakeUploadServer, FakeHandler) Setup(MemoryFileSystem fs, Journal? j = null, Throttle? t = null, FakeUploadServer? srv = null)
    {
        srv ??= new FakeUploadServer();
        var h = new FakeHandler(srv.Handle);
        return (new Uploader(TestApi.Client(h), fs, j, t), srv, h);
    }

    [Fact]
    public async Task Ayni_Icerik_Sunucuda_Varsa_Parca_Gonderilmez()
    {
        var fs = new MemoryFileSystem();
        fs.Put("a.txt", "abc"u8.ToArray(), Mtime);
        var h = new FakeHandler(FakeHandler.Json(200, $$$"""{"id":null,"complete":{"status":"created","node":{{{NodeJson}}}}}"""));
        var r = await new Uploader(TestApi.Client(h), fs).UploadAsync(new UploadRequest("a.txt", "a.txt", "f1", null, null));
        Assert.Equal("created", r.Status);
        Assert.Single(h.Requests);
        Assert.Equal(Convert.ToHexStringLower(SHA256.HashData("abc"u8.ToArray())), r.Sha256);
        var body = FakeHandler.BodyText(h.Requests[0]);
        Assert.Contains("\"parent_id\":\"f1\"", body);
        Assert.Contains("\"on_conflict\":\"fail\"", body);
        Assert.Contains("\"modified_at\":\"" + new DateTime(Mtime, DateTimeKind.Utc).ToString("yyyy-MM-dd'T'HH:mm:ss'Z'") + "\"", body);
    }

    [Fact]
    public async Task Yeni_Surum_Hedef_ve_IfVersion_Gonderir_Parent_Gondermez()
    {
        var fs = new MemoryFileSystem();
        fs.Put("a.txt", "abc"u8.ToArray());
        var (up, srv, _) = Setup(fs);
        var r = await up.UploadAsync(new UploadRequest("a.txt", "a.txt", "f1", "n1", 3));
        Assert.Equal("versioned", r.Status);
        Assert.Contains("\"target_node_id\":\"n1\"", srv.LastPostBody);
        Assert.Contains("\"if_version\":3", srv.LastPostBody);
        Assert.DoesNotContain("parent_id", srv.LastPostBody);
    }

    [Fact]
    public async Task Buyuk_Dosya_Uc_Parca_Son_Parcada_Complete()
    {
        var fs = new MemoryFileSystem();
        fs.PutPattern("v.bin", 120L * 1024 * 1024);
        var (up, srv, _) = Setup(fs);
        long last = 0;
        var r = await up.UploadAsync(new UploadRequest("v.bin", "v.bin", null, null, null), new Api.SyncProgress(v => last = v));
        Assert.Equal([0, Chunk, 2 * Chunk], srv.PutOffsets);
        Assert.DoesNotContain("complete", srv.PutQueries[0]);
        Assert.DoesNotContain("complete", srv.PutQueries[1]);
        Assert.Contains("complete=1", srv.PutQueries[2]);
        Assert.Equal(120L * 1024 * 1024, srv.Received);
        Assert.Equal(120L * 1024 * 1024, last);
        Assert.Equal("versioned", r.Status);
    }

    [Fact]
    public async Task Baglanti_Koparsa_Yeni_Surecte_Gunlukten_Devam()
    {
        using var d = new TempDir();
        using var store = StateStore.Open(d.File("state.db"));
        var journal = new Journal(store);
        var jid = journal.Plan(OpKind.Upload, null, "v.bin");
        var fs = new MemoryFileSystem();
        fs.PutPattern("v.bin", 120L * 1024 * 1024);
        var srv = new FakeUploadServer { PutHook = (n, _) => n == 2 ? throw new HttpRequestException("koptu") : null };
        var (up, _, _) = Setup(fs, journal, srv: srv);
        await Assert.ThrowsAsync<ServerUnreachableException>(() => up.UploadAsync(new UploadRequest("v.bin", "v.bin", null, null, null, JournalId: jid)));
        Assert.Contains("u-1", journal.Get(jid)!.Payload);

        // "yeni süreç": yeni Uploader, aynı günlük kaydı
        srv.PutHook = null;
        var (up2, _, _) = Setup(fs, journal, srv: srv);
        var r = await up2.UploadAsync(new UploadRequest("v.bin", "v.bin", null, null, null, JournalId: jid));
        Assert.Equal(1, srv.Posts);
        Assert.Equal(1, srv.StatusCalls);
        Assert.Equal([0, Chunk, Chunk, 2 * Chunk], srv.PutOffsets);
        Assert.Equal("versioned", r.Status);
    }

    [Fact]
    public async Task Offset_Uyusmazligi_Received_Ten_Devam()
    {
        var fs = new MemoryFileSystem();
        fs.PutPattern("v.bin", Chunk + 10);
        var srv = new FakeUploadServer();
        srv.PutHook = (n, _) =>
        {
            if (n != 1) return null;
            srv.Received = 5; // sunucu 5 bayt almış ama yanıt kaybolmuş gibi
            return FakeHandler.Error(409, "offset_mismatch", ",\"received\":5");
        };
        var (up, _, _) = Setup(fs, srv: srv);
        var r = await up.UploadAsync(new UploadRequest("v.bin", "v.bin", null, null, null));
        Assert.Equal([0, 5, Chunk + 5], srv.PutOffsets);
        Assert.Equal(Chunk + 10, srv.Received);
        Assert.Equal("versioned", r.Status);
    }

    [Fact]
    public async Task Suresi_Dolmus_Yukleme_Bastan()
    {
        using var d = new TempDir();
        using var store = StateStore.Open(d.File("state.db"));
        var journal = new Journal(store);
        var jid = journal.Plan(OpKind.Upload, null, "a.txt");
        var fs = new MemoryFileSystem();
        fs.Put("a.txt", "abc"u8.ToArray(), Mtime);
        journal.Update(jid, $$"""{"upload_id":"u-1","sha256":"{{new string('a', 64)}}","size":3,"mtime_ticks":{{Mtime}}}""");
        var srv = new FakeUploadServer { StatusNotFound = true };
        var (up, _, _) = Setup(fs, journal, srv: srv);
        var r = await up.UploadAsync(new UploadRequest("a.txt", "a.txt", null, null, null, JournalId: jid));
        Assert.Equal(1, srv.StatusCalls);
        Assert.Equal(1, srv.Posts);
        Assert.Equal("versioned", r.Status);
    }

    [Fact]
    public async Task Gunlukteki_Kayit_Baska_Surume_Aitse_Kullanilmaz()
    {
        using var d = new TempDir();
        using var store = StateStore.Open(d.File("state.db"));
        var journal = new Journal(store);
        var jid = journal.Plan(OpKind.Upload, null, "a.txt");
        journal.Update(jid, $$"""{"upload_id":"u-1","sha256":"x","size":3,"mtime_ticks":1}""");
        var fs = new MemoryFileSystem();
        fs.Put("a.txt", "abc"u8.ToArray(), Mtime);
        var (up, srv, _) = Setup(fs, journal);
        await up.UploadAsync(new UploadRequest("a.txt", "a.txt", null, null, null, JournalId: jid));
        Assert.Equal(0, srv.StatusCalls);
        Assert.Equal(1, srv.Posts);
    }

    [Fact]
    public async Task Hash_Sirasinda_Dosya_Degisirse_Iptal()
    {
        var fs = new MemoryFileSystem();
        fs.Put("a.txt", "abc"u8.ToArray(), Mtime);
        var calls = 0;
        fs.StatHook = (_, o) => ++calls >= 2 ? o! with { MtimeUtcTicks = Mtime + 1 } : o;
        var (up, srv, _) = Setup(fs);
        await Assert.ThrowsAsync<FileChangedDuringUploadException>(() => up.UploadAsync(new UploadRequest("a.txt", "a.txt", null, null, null)));
        Assert.Equal(0, srv.Posts);
    }

    [Fact]
    public async Task Bos_Dosya_Tek_Bos_Parca()
    {
        var fs = new MemoryFileSystem();
        fs.Put("bos.txt", []);
        var (up, srv, _) = Setup(fs);
        var r = await up.UploadAsync(new UploadRequest("bos.txt", "bos.txt", null, null, null));
        Assert.Equal([0L], srv.PutOffsets);
        Assert.Contains("complete=1", srv.PutQueries[0]);
        Assert.Equal("versioned", r.Status);
    }

    [Fact]
    public async Task Bant_Siniri_Uygulanir()
    {
        var clock = new FakeClock();
        var fs = new MemoryFileSystem();
        fs.PutPattern("v.bin", 300 * 1024);
        var (up, _, _) = Setup(fs, t: new Throttle(() => 100 * 1024, clock));
        await up.UploadAsync(new UploadRequest("v.bin", "v.bin", null, null, null));
        Assert.InRange(clock.TotalDelayed.TotalSeconds, 2.9, 3.1);
    }

    [Fact]
    public async Task Sunucu_Cakisma_Kopyasi_Sonucu_Doner()
    {
        var fs = new MemoryFileSystem();
        fs.Put("a.txt", "abc"u8.ToArray());
        var copy = TestApi.Node("n2", "a (çakışan kopya PC 2026-12-05 14.30).txt");
        var h = new FakeHandler(
            FakeHandler.Json(201, $$"""{"id":"u-1","chunk_size":{{Chunk}},"received":0}"""),
            FakeHandler.Json(200, $$$"""{"received":3,"complete":{"status":"conflict_copy","node":{{{copy}}}}}"""));
        var r = await new Uploader(TestApi.Client(h), fs).UploadAsync(new UploadRequest("a.txt", "a.txt", null, "n1", 2));
        Assert.Equal("conflict_copy", r.Status);
        Assert.Equal("n2", r.Node.Id);
    }

    [Fact]
    public async Task Complete_Donmezse_Ayri_Complete_Cagrisi()
    {
        var fs = new MemoryFileSystem();
        fs.Put("a.txt", "abc"u8.ToArray());
        var h = new FakeHandler(
            FakeHandler.Json(201, $$"""{"id":"u-1","chunk_size":{{Chunk}},"received":0}"""),
            FakeHandler.Json(200, """{"received":3}"""),
            FakeHandler.Json(200, $$"""{"status":"created","node":{{NodeJson}}}"""));
        var r = await new Uploader(TestApi.Client(h), fs).UploadAsync(new UploadRequest("a.txt", "a.txt", null, null, null));
        Assert.Equal("/api/v1/uploads/u-1/complete", h.Requests[2].Uri.AbsolutePath);
        Assert.Equal("created", r.Status);
    }
}
