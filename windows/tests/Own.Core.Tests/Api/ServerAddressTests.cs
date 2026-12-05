using Own.Core.Api;

namespace Own.Core.Tests.Api;

public class ServerAddressTests
{
    [Theory]
    [InlineData("https://balkays.taild9431e.ts.net:8444/", "https://balkays.taild9431e.ts.net:8444/")]
    [InlineData("balkays.taild9431e.ts.net:8444", "https://balkays.taild9431e.ts.net:8444/")]
    [InlineData("  https://x.com/ownfiles/  ", "https://x.com/ownfiles")]
    [InlineData("HTTPS://X.COM", "https://x.com/")]
    public void Gecerli(string input, string expected) => Assert.Equal(expected, ServerAddress.Parse(input).ToString());

    [Theory]
    [InlineData("http://x.com")]
    [InlineData("ftp://x.com")]
    [InlineData("https://u:p@x.com")]
    [InlineData("https://x.com/?a=1")]
    [InlineData("https://x.com/#a")]
    [InlineData("")]
    [InlineData("http://localhost:8099")]
    public void Gecersiz(string input) => Assert.Throws<FormatException>(() => ServerAddress.Parse(input));

    [Fact]
    public void Gelistirme_Bayragiyla_Yalniz_Localhost_Http()
    {
        Assert.Equal("http://127.0.0.1:8099/", ServerAddress.Parse("http://127.0.0.1:8099", allowDevHttp: true).ToString());
        Assert.Throws<FormatException>(() => ServerAddress.Parse("http://x.com", allowDevHttp: true));
    }

    [Fact]
    public void Ayni_Kok()
    {
        var s = new Uri("https://x.com:8444");
        Assert.True(ServerAddress.IsSameOrigin(s, new Uri("https://X.com:8444/app/#/a")));
        Assert.False(ServerAddress.IsSameOrigin(s, new Uri("https://x.com/app")));
        Assert.False(ServerAddress.IsSameOrigin(s, new Uri("https://y.com:8444/app")));
    }
}
