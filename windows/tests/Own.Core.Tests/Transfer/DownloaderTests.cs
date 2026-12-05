using System.Net;
using System.Net.Http.Headers;
using System.Security.Cryptography;
using Own.Core.Api;
using Own.Core.Model;
using Own.Core.Tests.Fakes;
using Own.Core.Transfer;

namespace Own.Core.Tests.Transfer;

public class DownloaderTests
{
    private static readonly byte[] Data = "merhaba dünya"u8.ToArray();
    private static string Sha(byte[] b) => Convert.ToHexStringLower(SHA256.HashData(b));

    private static RemoteNode N(string? sha = null, long version = 2) => new()
    {
        Id = "n1", Name = "a.txt", Kind = "file", Size = Data.Length, Version = version, Sha256 = sha ?? Sha(Data),
    };

    private static HttpResponseMessage Full(byte[] b, long version = 2)
    {
        var r = new HttpResponseMessage(HttpStatusCode.OK) { Content = new ByteArrayContent(b) };
        r.Headers.Add("X-OwnFiles-Version", version.ToString());
        return r;
    }

    [Fact]
    public async Task Indirir_ve_Dogrular()
    {
        using var d = new TempDir();
        var h = new FakeHandler(Full(Data));
        var r = await new Downloader(TestApi.Client(h)).DownloadAsync(N(), d.File("t"));
        Assert.Equal(Data, File.ReadAllBytes(d.File("t")));
        Assert.Equal(Sha(Data), r.Sha256);
        Assert.Null(h.Requests[0].Range);
    }

    [Fact]
    public async Task Kesilen_Indirme_Range_Ile_Devam()
    {
        using var d = new TempDir();
        File.WriteAllBytes(d.File("t"), Data[..5]);
        var resp = new HttpResponseMessage(HttpStatusCode.PartialContent) { Content = new ByteArrayContent(Data[5..]) };
        resp.Content.Headers.ContentRange = new ContentRangeHeaderValue(5, Data.Length - 1, Data.Length);
        var h = new FakeHandler(resp);
        await new Downloader(TestApi.Client(h)).DownloadAsync(N(), d.File("t"));
        Assert.Equal("bytes=5-", h.Requests[0].Range);
        Assert.Equal(Data, File.ReadAllBytes(d.File("t")));
    }

    [Fact]
    public async Task Sunucu_Range_Yok_Sayarsa_Bastan_Yazilir()
    {
        using var d = new TempDir();
        File.WriteAllBytes(d.File("t"), "xxxxx"u8.ToArray());
        await new Downloader(TestApi.Client(new FakeHandler(Full(Data)))).DownloadAsync(N(), d.File("t"));
        Assert.Equal(Data, File.ReadAllBytes(d.File("t")));
    }

    [Fact]
    public async Task Sha_Uyusmazsa_Gecici_Dosya_Silinir()
    {
        using var d = new TempDir();
        var h = new FakeHandler(Full("bozuk içerik!"u8.ToArray()));
        await Assert.ThrowsAsync<ChecksumMismatchException>(() => new Downloader(TestApi.Client(h)).DownloadAsync(N(), d.File("t")));
        Assert.False(File.Exists(d.File("t")));
    }

    [Fact]
    public async Task Surum_Degistiyse_Reddedilir()
    {
        using var d = new TempDir();
        var h = new FakeHandler(Full(Data, version: 3));
        var e = await Assert.ThrowsAsync<RemoteVersionChangedException>(() => new Downloader(TestApi.Client(h)).DownloadAsync(N(), d.File("t")));
        Assert.Equal(3, e.Actual);
        Assert.False(File.Exists(d.File("t")));
    }

    [Fact]
    public async Task Bant_Siniri_Indirmede()
    {
        using var d = new TempDir();
        var big = new byte[200 * 1024];
        var clock = new FakeClock();
        var node = N(Sha(big)) with { Size = big.Length };
        await new Downloader(TestApi.Client(new FakeHandler(Full(big))), new Throttle(() => 100 * 1024, clock)).DownloadAsync(node, d.File("t"));
        Assert.InRange(clock.TotalDelayed.TotalSeconds, 1.9, 2.1);
    }
}
