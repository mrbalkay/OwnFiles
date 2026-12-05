namespace Own.Core.Rules;

/// <summary>
/// Yerelden yükleme yönünde göz ardı edilecek adlar. Kalıplar glob (<c>*</c>, <c>?</c>), büyük/küçük harf duyarsız,
/// her yol öğesine (ad) uygulanır; <c>/</c> ile biten kalıp yalnız klasörlerle eşleşir. Bir üst klasör göz ardı edilirse
/// altındaki her şey göz ardı edilir. <c>#</c> ile başlayan satırlar yorumdur.
/// </summary>
public sealed class IgnoreRules
{
    /// <summary>Motorun kendi geçici klasörü; kullanıcı listesinden bağımsız, her zaman göz ardı edilir.</summary>
    public const string InternalTempDir = ".own-tmp";

    public static IReadOnlyList<string> Defaults { get; } =
    [
        "Thumbs.db", "desktop.ini", "~$*", "*.tmp", ".~lock*", "*.partial", ".DS_Store",
        "$RECYCLE.BIN/", "System Volume Information/",
    ];

    private readonly List<(string Pattern, bool DirOnly)> _rules = [];

    public IgnoreRules(IEnumerable<string> patterns)
    {
        _rules.Add((InternalTempDir, false));
        foreach (var raw in patterns)
        {
            var p = raw.Trim();
            if (p.Length == 0 || p.StartsWith('#')) continue;
            var dirOnly = p.EndsWith('/') || p.EndsWith('\\');
            p = p.TrimEnd('/', '\\');
            if (p.Length > 0) _rules.Add((p, dirOnly));
        }
    }

    public IReadOnlyList<string> Patterns => _rules.Skip(1).Select(r => r.DirOnly ? r.Pattern + "/" : r.Pattern).ToList();

    public bool IsIgnored(string relPath, bool isDir)
    {
        var parts = relPath.Split(['\\', '/'], StringSplitOptions.RemoveEmptyEntries);
        for (var i = 0; i < parts.Length; i++)
        {
            var segmentIsDir = i < parts.Length - 1 || isDir;
            foreach (var (pattern, dirOnly) in _rules)
            {
                if (dirOnly && !segmentIsDir) continue;
                if (Glob(pattern, parts[i])) return true;
            }
        }
        return false;
    }

    /// <summary>Büyük/küçük harf duyarsız glob eşleşmesi (<c>*</c> her dizi, <c>?</c> tek karakter).</summary>
    public static bool Glob(string pattern, string text)
    {
        var p = NameKey.Of(pattern);
        var t = NameKey.Of(text);
        int pi = 0, ti = 0, star = -1, mark = 0;
        while (ti < t.Length)
        {
            if (pi < p.Length && (p[pi] == '?' || p[pi] == t[ti])) { pi++; ti++; }
            else if (pi < p.Length && p[pi] == '*') { star = pi++; mark = ti; }
            else if (star >= 0) { pi = star + 1; ti = ++mark; }
            else return false;
        }
        while (pi < p.Length && p[pi] == '*') pi++;
        return pi == p.Length;
    }
}
