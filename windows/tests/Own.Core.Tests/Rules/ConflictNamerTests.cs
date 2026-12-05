using System.Text;
using Own.Core.Rules;

namespace Own.Core.Tests.Rules;

public class ConflictNamerTests
{
    private static readonly DateTime T = new(2026, 12, 5, 14, 30, 59, DateTimeKind.Local);
    private static bool None(string _) => false;

    [Theory]
    [InlineData("Rapor.docx", "Rapor (çakışan kopya MASAÜSTÜ-PC 2026-12-05 14.30).docx")]
    [InlineData("README", "README (çakışan kopya MASAÜSTÜ-PC 2026-12-05 14.30)")]
    [InlineData(".gitignore", ".gitignore (çakışan kopya MASAÜSTÜ-PC 2026-12-05 14.30)")]
    [InlineData("arşiv.tar.gz", "arşiv.tar (çakışan kopya MASAÜSTÜ-PC 2026-12-05 14.30).gz")]
    public void Tasarim_Ornekleri(string name, string expected) =>
        Assert.Equal(expected, ConflictNamer.Make(name, "MASAÜSTÜ-PC", T, None));

    [Fact]
    public void Ad_Varsa_Sira_Numarasi()
    {
        var taken = new HashSet<string>
        {
            "Rapor (çakışan kopya PC 2026-12-05 14.30).docx",
            "rapor (çakışan kopya pc 2026-12-05 14.30 2).DOCX",
        };
        var r = ConflictNamer.Make("Rapor.docx", "PC", T, n => taken.Any(t => NameKey.Of(t) == NameKey.Of(n)));
        Assert.Equal("Rapor (çakışan kopya PC 2026-12-05 14.30 3).docx", r);
    }

    [Fact]
    public void Bilgisayar_Adindaki_Gecersiz_Karakterler_Alt_Cizgi() =>
        Assert.Equal("a (çakışan kopya PC_1_ 2026-12-05 14.30).txt", ConflictNamer.Make("a.txt", "PC:1?", T, None));

    [Fact]
    public void Bos_Bilgisayar_Adi() =>
        Assert.Equal("a (çakışan kopya Windows 2026-12-05 14.30).txt", ConflictNamer.Make("a.txt", "  ", T, None));

    [Fact]
    public void Uzun_Ad_255_Bayta_Kisaltilir_Uzanti_Korunur()
    {
        var name = new string('ş', 120) + ".docx"; // 240 + 5 bayt
        var r = ConflictNamer.Make(name, "PC", T, None);
        Assert.True(Encoding.UTF8.GetByteCount(r) <= 255);
        Assert.EndsWith(" (çakışan kopya PC 2026-12-05 14.30).docx", r);
        Assert.StartsWith("şşş", r);
        Assert.True(NameRules.Check(r).Ok);
    }

    [Fact]
    public void Sonuc_Gecerli_Ad() => Assert.True(NameRules.Check(ConflictNamer.Make("x.y.z", "BİLGİSAYAR", T, None)).Ok);
}
