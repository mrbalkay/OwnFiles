using System.Globalization;
using System.Text;

namespace Own.Core.Rules;

/// <summary>
/// Çakışma kopyası adı: <c>"ad (çakışan kopya &lt;bilgisayar&gt; YYYY-MM-DD HH.MM).uz"</c>. Yalnız son uzantı korunur,
/// baştaki nokta uzantı sayılmaz; ad doluysa <c>" 2"</c>, <c>" 3"</c>… eklenir; 255 bayt sınırında gövde kısaltılır.
/// </summary>
public static class ConflictNamer
{
    public static string Make(string name, string computer, DateTime localTime, Func<string, bool> exists)
    {
        name = NameRules.Normalize(name);
        var pc = SanitizeComputer(computer);
        var stamp = localTime.ToString("yyyy-MM-dd HH.mm", CultureInfo.InvariantCulture);
        var dot = name.LastIndexOf('.');
        var (stem, ext) = dot <= 0 ? (name, "") : (name[..dot], name[dot..]);
        for (var n = 1; ; n++)
        {
            var add = $" (çakışan kopya {pc} {stamp}{(n > 1 ? " " + n.ToString(CultureInfo.InvariantCulture) : "")})";
            var room = NameRules.MaxBytes - Encoding.UTF8.GetByteCount(add) - Encoding.UTF8.GetByteCount(ext);
            var s = NameRules.TruncateUtf8(stem, Math.Max(1, room));
            var candidate = s + add + ext;
            if (!exists(candidate)) return candidate;
            if (n > 10_000) throw new InvalidOperationException("Çakışma adı üretilemedi");
        }
    }

    /// <summary>Bilgisayar adındaki ad kurallarına aykırı karakterler <c>_</c> olur; boşsa "Windows".</summary>
    public static string SanitizeComputer(string computer)
    {
        var sb = new StringBuilder();
        foreach (var c in computer.Trim())
            sb.Append("\\/:*?\"<>|()".Contains(c) || c < 0x20 || c == 0x7F ? '_' : c);
        var s = sb.ToString().Trim().TrimEnd('.');
        return s.Length == 0 ? "Windows" : NameRules.TruncateUtf8(s, 60);
    }
}
