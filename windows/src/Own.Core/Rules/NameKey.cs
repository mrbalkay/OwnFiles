using System.Text;

namespace Own.Core.Rules;

/// <summary>
/// Sunucunun <c>name_key</c> işleviyle birebir karşılaştırma anahtarı: NFC + "İ" → "i" + Unicode tam harf katlama
/// (PHP <c>MB_CASE_FOLD</c>). Aynı klasörde anahtarı aynı olan iki ad bulunamaz (NTFS de büyük/küçük harf duyarsızdır).
/// </summary>
public static class NameKey
{
    // Tam katlamada basit küçük harfe çevirmeden farklı sonuç veren yaygın karakterler.
    private static readonly Dictionary<int, string> Special = new()
    {
        [0x00DF] = "ss",  // ß
        [0x1E9E] = "ss",  // ẞ
        [0x03C2] = "σ",   // ς son sigma
        [0x00B5] = "μ",   // µ mikro
        [0x017F] = "s",   // ſ uzun s
        [0x0149] = "ʼn",  // ŉ
        [0xFB00] = "ff", [0xFB01] = "fi", [0xFB02] = "fl", [0xFB03] = "ffi", [0xFB04] = "ffl", [0xFB05] = "st", [0xFB06] = "st",
        [0x1E9B] = "ṡ",
        [0x0345] = "ι",
    };

    public static string Of(string name)
    {
        var n = name.Normalize(NormalizationForm.FormC).Replace("İ", "i", StringComparison.Ordinal);
        var sb = new StringBuilder(n.Length);
        foreach (var r in n.EnumerateRunes())
        {
            if (Special.TryGetValue(r.Value, out var s)) sb.Append(s);
            else sb.Append(Rune.ToLowerInvariant(r).ToString());
        }
        return sb.ToString();
    }

    /// <summary>Göreli yolun anahtarı; ayıraç olarak <c>/</c> kullanılır (<c>\</c> ve <c>/</c> eşdeğer).</summary>
    public static string OfPath(string relPath) =>
        string.Join('/', relPath.Split(['\\', '/'], StringSplitOptions.RemoveEmptyEntries).Select(Of));
}
