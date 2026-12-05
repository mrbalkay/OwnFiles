using Own.Core.Rules;

namespace Own.Core.Tests.Rules;

public class NameRulesTests
{
    // tests/unit/NamesTest.php ile birebir
    public static TheoryData<string> Gecersiz => new()
    {
        "", ".", "..", "a/b", "a\\b", "a:b", "a*b", "a?b", "a\"b", "a<b", "a>b", "a|b", "a\u0001b", "ad.", "ad ",
        "CON", "con.txt", "LPT9.log", "nul", new string('a', 256),
    };

    [Theory, MemberData(nameof(Gecersiz))]
    public void Gecersiz_Adlar_Reddedilir(string name)
    {
        var r = NameRules.Check(name);
        Assert.False(r.Ok);
        Assert.False(string.IsNullOrEmpty(r.Reason));
    }

    [Theory]
    [InlineData("Ödev.pdf")]
    [InlineData("CONSOLE.txt")]
    [InlineData(" baştaki boşluk.txt")]
    [InlineData("Ödev.pdf")]
    public void Gecerli_Adlar_Kabul_Edilir(string name) => Assert.True(NameRules.Check(name).Ok);

    [Fact]
    public void Sinir_255_Bayt_NFC_Sonrasi()
    {
        Assert.True(NameRules.Check(new string('a', 255)).Ok);
        // "ö" NFC'de 2 bayt: 127 * 2 = 254 bayt geçerli, 128 * 2 = 256 geçersiz
        Assert.True(NameRules.Check(new string('ö', 127)).Ok);
        Assert.False(NameRules.Check(new string('ö', 128)).Ok);
    }

    [Fact]
    public void Sebepler_Turkce()
    {
        Assert.Equal("sonda nokta olamaz", NameRules.Check("ad.").Reason);
        Assert.Equal("sonda boşluk olamaz", NameRules.Check("ad ").Reason);
        Assert.Equal("ayrılmış ad: CON", NameRules.Check("con.txt").Reason);
        Assert.Contains(":", NameRules.Check("a:b").Reason);
    }

    [Fact]
    public void Normalize_NFC_Doner() => Assert.Equal("Ödev.pdf", NameRules.Normalize("Ödev.pdf"));
}
