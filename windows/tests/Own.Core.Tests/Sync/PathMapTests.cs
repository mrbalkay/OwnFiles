using Own.Core.Sync;

namespace Own.Core.Tests.Sync;

public class PathMapTests
{
    [Fact]
    public void Kendi_Agaci_ve_Paylasim_Koku()
    {
        var m = new PathMap(
        [
            ("f1", null, "Belgeler"), ("n1", "f1", "a.txt"),
            ("s1", "owner-folder", "Proje"), ("s1c", "s1", "plan.docx"),
            ("orphan", "unknown", "x.txt"),
        ], [new SharedRoot("s1", "Mehmet")]);
        Assert.Equal("Belgeler\\a.txt", m.PathOf("n1"));
        Assert.Equal("Benimle paylaşılanlar\\Proje\\plan.docx", m.PathOf("s1c"));
        Assert.Equal("Benimle paylaşılanlar", m.VirtualFolder);
        Assert.True(m.IsSharedRoot("s1"));
        Assert.Null(m.PathOf("orphan"));
        Assert.Null(m.PathOf("yok"));
    }

    [Fact]
    public void Kokte_Ayni_Adli_Gercek_Klasor_Varsa_Sanal_Klasor_Own_Eki_Alir()
    {
        var m = new PathMap([("r", null, "BENİMLE paylaşılanlar"), ("s1", null, "Proje")], [new SharedRoot("s1", "Ali")]);
        Assert.Equal("Benimle paylaşılanlar (Own)", m.VirtualFolder);
        Assert.Equal("Benimle paylaşılanlar (Own)\\Proje", m.PathOf("s1"));
        Assert.Equal("BENİMLE paylaşılanlar", m.PathOf("r"));
    }

    [Fact]
    public void Ayni_Adli_Paylasim_Kokleri_Sahip_Adiyla_Ayrilir()
    {
        var m = new PathMap([("a", "x", "Proje"), ("b", "y", "proje"), ("c", "z", "Notlar.txt"), ("d", "w", "Notlar.txt")],
            [new SharedRoot("a", "Ali"), new SharedRoot("b", "Veli"), new SharedRoot("c", "Ali"), new SharedRoot("d", "Ali")]);
        Assert.Equal("Benimle paylaşılanlar\\Proje (Ali)", m.PathOf("a"));
        Assert.Equal("Benimle paylaşılanlar\\proje (Veli)", m.PathOf("b"));
        Assert.Equal("Benimle paylaşılanlar\\Notlar (Ali).txt", m.PathOf("c"));
        Assert.Equal("Benimle paylaşılanlar\\Notlar (Ali 2).txt", m.PathOf("d"));
    }

    [Fact]
    public void Dongu_Sonsuz_Dongu_Yaratmaz()
    {
        var m = new PathMap([("a", "b", "A"), ("b", "a", "B")], []);
        Assert.Null(m.PathOf("a"));
    }
}
