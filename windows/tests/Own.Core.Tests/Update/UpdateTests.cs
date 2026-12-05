using System.Net;
using System.Security.Cryptography;
using Own.Core.Api;
using Own.Core.Tests.Fakes;
using Own.Core.Update;

namespace Own.Core.Tests.Update;

public class SemVerTests
{
    [Theory]
    [InlineData("0.10.0", "0.9.9", 1)]
    [InlineData("1.0.0", "0.99.99", 1)]
    [InlineData("0.1.0", "0.1.0", 0)]
    [InlineData("0.1.1", "0.1.2", -1)]
    public void Karsilastirma(string a, string b, int sign) => Assert.Equal(sign, Math.Sign(SemVer.Parse(a).CompareTo(SemVer.Parse(b))));

    [Theory]
    [InlineData("1.2")]
    [InlineData("1.2.3.4")]
    [InlineData("v1.2.3")]
    [InlineData("1.2.x")]
    [InlineData("01.2.3")]
    [InlineData("1.2.-3")]
    [InlineData("")]
    public void Gecersiz(string s) => Assert.False(SemVer.TryParse(s, out _));

    [Fact]
    public void Metin() => Assert.Equal("1.20.3", SemVer.Parse("1.20.3").ToString());
}

public class UpdateCheckerTests
{
    private static readonly byte[] Installer = "MZ sahte kurulum"u8.ToArray();
    private static string Sha(byte[] b) => Convert.ToHexStringLower(SHA256.HashData(b));

    private static FakeHandler Server(string version, byte[] file, string? sha = null, long? size = null, string? url = null) =>
        new((req, _) => req.RequestUri!.AbsolutePath switch
        {
            "/api/v1/desktop/update" => FakeHandler.Json(200,
                $$"""{"version":"{{version}}","url":"{{url ?? $"/api/v1/desktop/download/Own-Setup-{version}.exe"}}","sha256":"{{sha ?? Sha(file)}}","size":{{size ?? file.Length}},"notes":"Yenilikler"}"""),
            var p when p.StartsWith("/api/v1/desktop/download/") => new HttpResponseMessage(HttpStatusCode.OK) { Content = new ByteArrayContent(file) },
            _ => FakeHandler.Error(404, "not_found"),
        });

    [Fact]
    public async Task Guncel_204_Null()
    {
        using var d = new TempDir();
        var h = new FakeHandler(new HttpResponseMessage(HttpStatusCode.NoContent));
        Assert.Null(await new UpdateChecker(TestApi.Client(h), "0.1.0", d.Path).CheckAndDownloadAsync());
    }

    [Fact]
    public async Task Yeni_Surum_Indirilir_ve_Dogrulanir()
    {
        using var d = new TempDir();
        var h = Server("0.2.0", Installer);
        var r = await new UpdateChecker(TestApi.Client(h), "0.1.0", d.Path).CheckAndDownloadAsync();
        Assert.NotNull(r);
        Assert.Equal(Path.Combine(d.Path, "Own-Setup-0.2.0.exe"), r!.InstallerPath);
        Assert.Equal(Installer, File.ReadAllBytes(r.InstallerPath));
        Assert.Equal(Sha(Installer), r.Sha256);
        Assert.Equal("Yenilikler", r.Notes);
        Assert.Equal("?current=0.1.0", h.Requests[0].Uri.Query);
        Assert.Equal("Bearer tok", h.Requests[1].Authorization);
    }

    [Theory]
    [InlineData("0.1.0")]
    [InlineData("0.0.9")]
    public async Task Esit_ya_da_Eski_Surume_Guncelleme_Yok(string offered)
    {
        using var d = new TempDir();
        var h = Server(offered, Installer);
        Assert.Null(await new UpdateChecker(TestApi.Client(h), "0.1.0", d.Path).CheckAndDownloadAsync());
        Assert.Single(h.Requests);
        Assert.Empty(Directory.GetFiles(d.Path));
    }

    [Fact]
    public async Task Sha_Tutmazsa_Dosya_Silinir_ve_Null()
    {
        using var d = new TempDir();
        var c = new UpdateChecker(TestApi.Client(Server("0.2.0", Installer, sha: new string('0', 64))), "0.1.0", d.Path);
        Assert.Null(await c.CheckAndDownloadAsync());
        Assert.Contains("sha256", c.LastError);
        Assert.Empty(Directory.GetFiles(d.Path));
    }

    [Fact]
    public async Task Boyut_Tutmazsa_Dosya_Silinir()
    {
        using var d = new TempDir();
        var c = new UpdateChecker(TestApi.Client(Server("0.2.0", Installer, size: 999)), "0.1.0", d.Path);
        Assert.Null(await c.CheckAndDownloadAsync());
        Assert.Empty(Directory.GetFiles(d.Path));
    }

    [Theory]
    [InlineData("https://evil.example/Own-Setup-0.2.0.exe")]
    [InlineData("/api/v1/desktop/download/Own-Setup-0.3.0.exe")]
    [InlineData("/api/v1/desktop/download/../../x.exe")]
    [InlineData("/api/v1/desktop/download/kotu.exe")]
    public async Task Beklenmeyen_Adres_Reddedilir(string url)
    {
        using var d = new TempDir();
        var h = Server("0.2.0", Installer, url: url);
        var c = new UpdateChecker(TestApi.Client(h), "0.1.0", d.Path);
        Assert.Null(await c.CheckAndDownloadAsync());
        Assert.Single(h.Requests);
        Assert.NotNull(c.LastError);
    }

    [Fact]
    public async Task Yarida_Kesilen_Indirmede_Kismi_Dosya_Silinir()
    {
        using var d = new TempDir();
        var h = new FakeHandler((req, _) => req.RequestUri!.AbsolutePath == "/api/v1/desktop/update"
            ? FakeHandler.Json(200, $$"""{"version":"0.2.0","url":"/api/v1/desktop/download/Own-Setup-0.2.0.exe","sha256":"{{Sha(Installer)}}","size":{{Installer.Length}},"notes":null}""")
            : new HttpResponseMessage(HttpStatusCode.OK) { Content = new StreamContent(new FailingStream()) });
        await Assert.ThrowsAsync<ServerUnreachableException>(() => new UpdateChecker(TestApi.Client(h), "0.1.0", d.Path).CheckAndDownloadAsync());
        Assert.Empty(Directory.GetFiles(d.Path));
    }

    [Fact]
    public async Task Onceden_Indirilmis_Dogru_Dosya_Yeniden_Indirilmez()
    {
        using var d = new TempDir();
        File.WriteAllBytes(Path.Combine(d.Path, "Own-Setup-0.2.0.exe"), Installer);
        var h = Server("0.2.0", Installer);
        Assert.NotNull(await new UpdateChecker(TestApi.Client(h), "0.1.0", d.Path).CheckAndDownloadAsync());
        Assert.Single(h.Requests);
    }

    private sealed class FailingStream : Stream
    {
        private int _reads;
        public override bool CanRead => true;
        public override bool CanSeek => false;
        public override bool CanWrite => false;
        public override long Length => throw new NotSupportedException();
        public override long Position { get => 0; set { } }
        public override int Read(byte[] buffer, int offset, int count)
        {
            if (_reads++ > 0) throw new IOException("bağlantı koptu");
            buffer[offset] = 0x4D;
            return 1;
        }
        public override void Flush() { }
        public override long Seek(long offset, SeekOrigin origin) => throw new NotSupportedException();
        public override void SetLength(long value) => throw new NotSupportedException();
        public override void Write(byte[] buffer, int offset, int count) => throw new NotSupportedException();
    }
}
