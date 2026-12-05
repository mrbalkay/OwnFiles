using System.Net;
using System.Net.Http.Headers;
using Own.Core.Api;
using Own.Core.Tests.Fakes;

namespace Own.Core.Tests.Api;

public class ApiClientTests
{
    [Fact]
    public async Task Bearer_Basligi_Gonderilir()
    {
        var h = new FakeHandler(FakeHandler.Json(200, """{"user":{"id":7,"email":"a@x.com","name":"Ayşe","is_admin":false,"used_bytes":5}}"""));
        var me = await TestApi.Client(h, "abc").MeAsync();
        Assert.Equal(7, me.Id);
        Assert.Equal("Ayşe", me.Name);
        Assert.Equal("Bearer abc", h.Requests[0].Authorization);
        Assert.Equal("https://own.test:8444/api/v1/me", h.Requests[0].Uri.ToString());
    }

    [Fact]
    public async Task Hata_Govdesi_ApiError_Olur()
    {
        var h = new FakeHandler(FakeHandler.Error(409, "version_conflict", ",\"node\":" + TestApi.Node("n1", "a.txt", version: 5)));
        var e = await Assert.ThrowsAsync<ApiError>(() => TestApi.Client(h).PatchNodeAsync("n1", "b.txt", false, null, 4));
        Assert.True(e.Is(409, "version_conflict"));
        Assert.Equal(5, e.ConflictNode!.Version);
    }

    [Fact]
    public async Task Alan_ve_Ekler_Okunur()
    {
        var h = new FakeHandler(
            FakeHandler.Error(422, "validation_failed", ",\"field\":\"name\""),
            FakeHandler.Error(409, "offset_mismatch", ",\"received\":1024"),
            FakeHandler.Error(409, "name_exists", ",\"node_id\":\"n9\""));
        var api = TestApi.Client(h);
        var e1 = await Assert.ThrowsAsync<ApiError>(() => api.CreateFolderAsync(null, "x"));
        Assert.Equal("name", e1.Field);
        var e2 = await Assert.ThrowsAsync<ApiError>(() => api.UploadStatusAsync("u1"));
        Assert.Equal(1024, e2.Received);
        var e3 = await Assert.ThrowsAsync<ApiError>(() => api.CreateFolderAsync(null, "x"));
        Assert.Equal("n9", e3.NodeId);
    }

    [Fact]
    public async Task Json_Olmayan_Hata_Durum_Kodunu_Tasir()
    {
        var h = new FakeHandler(new HttpResponseMessage(HttpStatusCode.BadGateway) { Content = new StringContent("<html>") });
        var e = await Assert.ThrowsAsync<ApiError>(() => TestApi.Client(h).PingAsync());
        Assert.Equal(502, e.Status);
        Assert.Equal("http_502", e.Code);
    }

    [Fact]
    public async Task Retry_After_Okunur()
    {
        var r = FakeHandler.Error(429, "rate_limited");
        r.Headers.RetryAfter = new RetryConditionHeaderValue(TimeSpan.FromSeconds(30));
        var e = await Assert.ThrowsAsync<ApiError>(() => TestApi.Client(new FakeHandler(r)).PingAsync());
        Assert.Equal(TimeSpan.FromSeconds(30), e.RetryAfter);
    }

    [Fact]
    public async Task Ag_Hatasi_ServerUnreachable()
    {
        var h = new FakeHandler((_, _) => throw new HttpRequestException("dns"));
        var e = await Assert.ThrowsAsync<ServerUnreachableException>(() => TestApi.Client(h).PingAsync());
        Assert.Equal("Sunucuya ulaşılamıyor. Tailscale bağlı mı?", e.Message);
    }

    [Fact]
    public async Task Zaman_Asimi_ServerUnreachable()
    {
        var h = new FakeHandler((_, _) => throw new TaskCanceledException("timeout"));
        await Assert.ThrowsAsync<ServerUnreachableException>(() => TestApi.Client(h).PingAsync());
    }

    [Fact]
    public async Task Kullanici_Iptali_Iptal_Olarak_Kalir()
    {
        using var cts = new CancellationTokenSource();
        cts.Cancel();
        var h = new FakeHandler((_, _) => throw new TaskCanceledException());
        await Assert.ThrowsAnyAsync<OperationCanceledException>(() => TestApi.Client(h).PingAsync(cts.Token));
    }

    [Fact]
    public async Task Changes_Node_Null_ve_Subtree()
    {
        var json = """{"changes":[{"seq":5,"node_id":"a","op":"trash","at":"2026-12-01T10:00:00Z","subtree":false,"node":null},""" +
                   """{"seq":6,"node_id":"b","op":"move","at":"2026-12-01T10:00:00Z","subtree":true,"node":""" + TestApi.Node("b", "Klasör", kind: "folder", access: "editor") + "}],\"cursor\":6,\"more\":true}";
        var h = new FakeHandler(FakeHandler.Json(200, json));
        var p = await TestApi.Client(h).ChangesAsync(4, 500);
        Assert.Equal("https://own.test:8444/api/v1/changes?cursor=4&limit=500", h.Requests[0].Uri.ToString());
        Assert.Equal(6, p.Cursor);
        Assert.True(p.More);
        Assert.True(p.Changes[0].IsGone);
        Assert.True(p.Changes[1].Subtree);
        Assert.Equal("editor", p.Changes[1].Node!.Access);
        Assert.True(p.Changes[1].Node!.IsFolder);
    }

    [Fact]
    public async Task ChangesWait()
    {
        var h = new FakeHandler(FakeHandler.Json(200, """{"changed":true,"cursor":12}"""));
        var r = await TestApi.Client(h).ChangesWaitAsync(10, 25);
        Assert.True(r.Changed);
        Assert.Equal(12, r.Cursor);
        Assert.Equal("/api/v1/changes/wait", h.Requests[0].Uri.AbsolutePath);
        Assert.Equal("?cursor=10&timeout=25", h.Requests[0].Uri.Query);
    }

    [Fact]
    public async Task Upload_Dedupe_200_Complete()
    {
        var h = new FakeHandler(FakeHandler.Json(200, """{"id":null,"complete":{"status":"created","node":""" + TestApi.Node("n1", "a.txt") + "}}"));
        var r = await TestApi.Client(h).UploadStartAsync(new UploadStart
        {
            Filename = "a.txt", Size = 3, Sha256 = new string('a', 64), TargetNodeId = "n1", IfVersion = 2,
            ModifiedAt = "2026-12-01T10:00:00Z", OnConflict = "fail",
        });
        Assert.Null(r.Id);
        Assert.Equal("created", r.Complete!.Status);
        var body = FakeHandler.BodyText(h.Requests[0]);
        Assert.Contains("\"target_node_id\":\"n1\"", body);
        Assert.Contains("\"if_version\":2", body);
        Assert.Contains("\"modified_at\":\"2026-12-01T10:00:00Z\"", body);
        Assert.DoesNotContain("parent_id", body);
    }

    [Fact]
    public async Task Upload_Put_Offset_ve_Complete()
    {
        var h = new FakeHandler(FakeHandler.Json(200, """{"received":3,"complete":{"status":"versioned","node":""" + TestApi.Node("n1", "a.txt", version: 3) + "}}"));
        var r = await TestApi.Client(h).UploadPutAsync("u-1", 0, new ByteArrayContent([1, 2, 3]), complete: true);
        Assert.Equal("?offset=0&complete=1", h.Requests[0].Uri.Query);
        Assert.Equal(3, r.Received);
        Assert.Equal("versioned", r.Complete!.Status);
        Assert.Equal([1, 2, 3], h.Requests[0].Body);
    }

    [Fact]
    public async Task Patch_Tasima_Kok_Icin_Null_Parent_Gonderir()
    {
        var h = new FakeHandler(FakeHandler.Json(200, """{"node":""" + TestApi.Node("n1", "a.txt") + "}"));
        await TestApi.Client(h).PatchNodeAsync("n1", null, move: true, parentId: null, ifVersion: 3);
        Assert.Equal("""{"parent_id":null,"if_version":3}""", FakeHandler.BodyText(h.Requests[0]));
    }

    [Fact]
    public async Task Patch_Yalniz_Ad()
    {
        var h = new FakeHandler(FakeHandler.Json(200, """{"node":""" + TestApi.Node("n1", "A.txt") + "}"));
        await TestApi.Client(h).PatchNodeAsync("n1", "A.txt", move: false, parentId: null, ifVersion: 3);
        Assert.Equal("""{"name":"A.txt","if_version":3}""", FakeHandler.BodyText(h.Requests[0]));
    }

    [Fact]
    public async Task Trash_Kimlikleri_Gonderir()
    {
        var h = new FakeHandler(FakeHandler.Json(200, """{"done":[],"failed":[]}"""));
        await TestApi.Client(h).TrashAsync(["a-1", "b-2"]);
        Assert.Equal("/api/v1/nodes/trash", h.Requests[0].Uri.AbsolutePath);
        Assert.Equal("""{"ids":["a-1","b-2"]}""", FakeHandler.BodyText(h.Requests[0]));
    }

    [Fact]
    public async Task Gecersiz_Kimlik_Yola_Girmez()
    {
        var api = TestApi.Client(new FakeHandler());
        await Assert.ThrowsAsync<ArgumentException>(() => api.GetNodeAsync("../me"));
    }

    [Fact]
    public async Task Icerik_Range_ve_Surum_Basliklari()
    {
        var resp = new HttpResponseMessage(HttpStatusCode.PartialContent) { Content = new ByteArrayContent([4, 5]) };
        resp.Content.Headers.ContentRange = new ContentRangeHeaderValue(3, 4, 5);
        resp.Headers.Add("X-OwnFiles-Version", "7");
        resp.Headers.Add("X-OwnFiles-SHA256", new string('A', 64));
        var h = new FakeHandler(resp);
        using var c = await TestApi.Client(h).OpenContentAsync("n1", 3, null);
        Assert.Equal("bytes=3-", h.Requests[0].Range);
        Assert.True(c.IsPartial);
        Assert.Equal(3, c.Offset);
        Assert.Equal(5, c.TotalLength);
        Assert.Equal(7, c.Version);
        Assert.Equal(new string('a', 64), c.Sha256);
    }

    [Fact]
    public async Task Guncelleme_204_Null()
    {
        var h = new FakeHandler(new HttpResponseMessage(HttpStatusCode.NoContent));
        Assert.Null(await TestApi.Client(h).DesktopUpdateAsync("0.1.0"));
        Assert.Equal("?current=0.1.0", h.Requests[0].Uri.Query);
    }

    [Fact]
    public async Task Indirme_Yalniz_Api_Altindan()
    {
        var api = TestApi.Client(new FakeHandler());
        await Assert.ThrowsAsync<ArgumentException>(() => api.DownloadAsync("https://evil.example/x.exe", Stream.Null));
        await Assert.ThrowsAsync<ArgumentException>(() => api.DownloadAsync("/api/v1/../../x", Stream.Null));
    }

    [Fact]
    public async Task Indirme_Kok_Sunucuya_Gore()
    {
        var h = new FakeHandler(new HttpResponseMessage(HttpStatusCode.OK) { Content = new ByteArrayContent([1, 2]) });
        using var ms = new MemoryStream();
        long last = 0;
        await TestApi.Client(h).DownloadAsync("/api/v1/desktop/download/Own-Setup-0.2.0.exe", ms, new SyncProgress(v => last = v));
        Assert.Equal("https://own.test:8444/api/v1/desktop/download/Own-Setup-0.2.0.exe", h.Requests[0].Uri.ToString());
        Assert.Equal("Bearer tok", h.Requests[0].Authorization);
        Assert.Equal(2, ms.Length);
        Assert.Equal(2, last);
    }
}

/// <summary>Eşzamanlı ilerleme bildirimi (Progress&lt;T&gt; bağlama göre zamanlar; testte kararlılık için).</summary>
public sealed class SyncProgress(Action<long> a) : IProgress<long>
{
    public void Report(long value) => a(value);
}
