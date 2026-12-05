using Own.Core.Rules;

namespace Own.Core.Tests.Rules;

public class NameKeyTests
{
    [Fact]
    public void NFD_ve_Buyuk_Kucuk_Harf_Duyarsiz() => Assert.Equal(NameKey.Of("Ödev.pdf"), NameKey.Of("ödev.PDF"));

    [Fact]
    public void Turkce_Noktali_I() => Assert.Equal(NameKey.Of("İSTANBUL"), NameKey.Of("istanbul"));

    [Fact]
    public void Tam_Harf_Katlama_Eszet() => Assert.Equal(NameKey.Of("STRASSE"), NameKey.Of("Straße"));

    [Fact]
    public void Son_Sigma() => Assert.Equal(NameKey.Of("ΟΔΟΣ"), NameKey.Of("οδος"));

    [Fact]
    public void Farkli_Adlar_Farkli() => Assert.NotEqual(NameKey.Of("a.txt"), NameKey.Of("b.txt"));

    [Fact]
    public void Noktasiz_i_Ayri_Kalir() => Assert.NotEqual(NameKey.Of("ılık"), NameKey.Of("ilik"));

    [Fact]
    public void Yol_Anahtari_Ayiraclari_Birlestirir() =>
        Assert.Equal(NameKey.OfPath("Belgeler\\Ödev.PDF"), NameKey.OfPath("belgeler/ödev.pdf"));
}
