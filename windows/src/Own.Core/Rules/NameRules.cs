using System.Text;

namespace Own.Core.Rules;

/// <summary>Ad denetiminin sonucu; <see cref="Reason"/> Türkçe, kullanıcıya gösterilebilir.</summary>
public readonly record struct NameCheck(bool Ok, string? Reason)
{
    public static readonly NameCheck Valid = new(true, null);
    public static NameCheck Invalid(string reason) => new(false, reason);
}

/// <summary>
/// Sunucunun ad kurallarının (web/includes/names.php name_clean) birebir kopyası: Windows uyumlu adlar.
/// </summary>
public static class NameRules
{
    public const int MaxBytes = 255;

    private static readonly HashSet<string> Reserved = new(StringComparer.Ordinal)
    {
        "CON", "PRN", "AUX", "NUL",
        "COM1", "COM2", "COM3", "COM4", "COM5", "COM6", "COM7", "COM8", "COM9",
        "LPT1", "LPT2", "LPT3", "LPT4", "LPT5", "LPT6", "LPT7", "LPT8", "LPT9",
    };

    private const string Forbidden = "\\/:*?\"<>|";

    public static string Normalize(string name) => name.Normalize(NormalizationForm.FormC);

    public static NameCheck Check(string name)
    {
        var n = Normalize(name);
        if (n.Length == 0) return NameCheck.Invalid("ad boş olamaz");
        if (n is "." or "..") return NameCheck.Invalid("ad \".\" ya da \"..\" olamaz");
        if (Encoding.UTF8.GetByteCount(n) > MaxBytes) return NameCheck.Invalid("ad 255 baytı aşamaz");
        foreach (var c in n)
        {
            if (Forbidden.Contains(c)) return NameCheck.Invalid($"ad şu karakteri içeremez: {c}");
            if (c < 0x20 || c == 0x7F) return NameCheck.Invalid("ad denetim karakteri içeremez");
        }
        if (n.EndsWith('.')) return NameCheck.Invalid("sonda nokta olamaz");
        if (n.EndsWith(' ')) return NameCheck.Invalid("sonda boşluk olamaz");
        var dot = n.IndexOf('.');
        var stem = (dot < 0 ? n : n[..dot]).ToUpperInvariant();
        if (Reserved.Contains(stem)) return NameCheck.Invalid($"ayrılmış ad: {stem}");
        return NameCheck.Valid;
    }

    /// <summary>Ad <paramref name="maxBytes"/> UTF-8 baytına sığacak şekilde karakter sınırında kısaltılır.</summary>
    public static string TruncateUtf8(string s, int maxBytes)
    {
        if (Encoding.UTF8.GetByteCount(s) <= maxBytes) return s;
        var sb = new StringBuilder();
        var bytes = 0;
        foreach (var r in s.EnumerateRunes())
        {
            var len = r.Utf8SequenceLength;
            if (bytes + len > maxBytes) break;
            sb.Append(r.ToString());
            bytes += len;
        }
        return sb.ToString();
    }
}
