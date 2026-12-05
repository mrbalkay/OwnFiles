using Own.Core.Rules;

namespace Own.Core.Sync;

/// <summary>Eşitleme köküne göre yollar: ayıraç <c>\</c>, kök = <c>""</c>.</summary>
public static class RelPath
{
    public const char Sep = '\\';

    public static string Combine(string parent, string name) => parent.Length == 0 ? name : parent + Sep + name;

    public static string Parent(string rel)
    {
        var i = rel.LastIndexOf(Sep);
        return i < 0 ? "" : rel[..i];
    }

    public static string Name(string rel)
    {
        var i = rel.LastIndexOf(Sep);
        return i < 0 ? rel : rel[(i + 1)..];
    }

    public static int Depth(string rel) => rel.Length == 0 ? 0 : rel.Count(c => c == Sep) + 1;

    /// <summary><c>/</c> ayıraçlarını <c>\</c> yapar, baştaki/sondaki ayıraçları atar.</summary>
    public static string Normalize(string rel) => string.Join(Sep, rel.Split(['\\', '/'], StringSplitOptions.RemoveEmptyEntries));

    /// <summary>Aynı yol mu (ad anahtarıyla: büyük/küçük harf ve NFC/NFD duyarsız)?</summary>
    public static bool SameKey(string a, string b) => NameKey.OfPath(a) == NameKey.OfPath(b);

    /// <summary><paramref name="path"/>, <paramref name="ancestor"/>'ın kesin altında mı (anahtarla)?</summary>
    public static bool IsUnder(string path, string ancestor)
    {
        if (ancestor.Length == 0) return path.Length > 0;
        return NameKey.OfPath(path).StartsWith(NameKey.OfPath(ancestor) + "/", StringComparison.Ordinal);
    }

    /// <summary>
    /// Göreli yol güvenli mi: boş öğe, <c>.</c>/<c>..</c> ya da ad kurallarına aykırı öğe yok (kök dışına çıkış yok).
    /// </summary>
    public static bool IsSafe(string rel) =>
        rel.Length > 0 && rel.Split(Sep).All(p => NameRules.Check(p).Ok);
}
