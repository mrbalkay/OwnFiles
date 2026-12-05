using Own.Core.Rules;

namespace Own.Core.Tests.Rules;

public class IgnoreRulesTests
{
    private static readonly IgnoreRules Def = new(IgnoreRules.Defaults);

    [Theory]
    [InlineData("~$rapor.docx")]
    [InlineData(".~lock.x#")]
    [InlineData("Thumbs.db")]
    [InlineData("thumbs.DB")]
    [InlineData("x.TMP")]
    [InlineData("desktop.ini")]
    [InlineData("video.mp4.partial")]
    [InlineData(".DS_Store")]
    [InlineData("Belgeler\\~$rapor.docx")]
    [InlineData("Belgeler\\Alt\\Thumbs.db")]
    public void Varsayilanlar_Dosyalari_Yok_Sayar(string path) => Assert.True(Def.IsIgnored(path, false));

    [Theory]
    [InlineData("rapor.docx")]
    [InlineData("Belgeler\\tmp.txt")]
    [InlineData("tmp")]
    [InlineData("Thumbs.db.yedek")]
    public void Normal_Dosyalar_Yok_Sayilmaz(string path) => Assert.False(Def.IsIgnored(path, false));

    [Fact]
    public void Ic_Klasor_Yok_Sayilirsa_Altindaki_Her_Sey_Yok_Sayilir()
    {
        Assert.True(Def.IsIgnored("$RECYCLE.BIN\\a.txt", false));
        Assert.True(Def.IsIgnored(".own-tmp\\x", false));
        Assert.True(Def.IsIgnored(".own-tmp", true));
    }

    [Fact]
    public void Egik_Cizgiyle_Biten_Yalniz_Klasor()
    {
        var r = new IgnoreRules(["build/"]);
        Assert.True(r.IsIgnored("build", true));
        Assert.False(r.IsIgnored("build", false));
        Assert.True(r.IsIgnored("proje\\build\\cikti.o", false));
        Assert.False(r.IsIgnored("proje\\build.txt", false));
    }

    [Fact]
    public void Yorum_ve_Bos_Satirlar_Atilir()
    {
        var r = new IgnoreRules(["# yorum", "", "  ", "*.bak"]);
        Assert.True(r.IsIgnored("a.bak", false));
        Assert.False(r.IsIgnored("# yorum", false));
    }

    [Fact]
    public void Soru_Isareti_Tek_Karakter()
    {
        var r = new IgnoreRules(["a?.txt"]);
        Assert.True(r.IsIgnored("ab.txt", false));
        Assert.False(r.IsIgnored("abc.txt", false));
    }

    [Fact]
    public void Ic_Gecici_Klasor_Kullanici_Listesinden_Bagimsiz()
    {
        var r = new IgnoreRules([]);
        Assert.True(r.IsIgnored(".own-tmp\\x", false));
    }
}
