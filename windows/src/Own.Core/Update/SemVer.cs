using System.Globalization;

namespace Own.Core.Update;

/// <summary>Basit anlamsal sürüm <c>x.y.z</c> (ön sürüm etiketi yok; sunucunun <c>semver_cmp</c>'iyle aynı).</summary>
public readonly record struct SemVer(int Major, int Minor, int Patch) : IComparable<SemVer>
{
    public static bool TryParse(string? s, out SemVer v)
    {
        v = default;
        var parts = (s ?? "").Trim().Split('.');
        if (parts.Length != 3) return false;
        var n = new int[3];
        for (var i = 0; i < 3; i++)
        {
            var p = parts[i];
            if (p.Length == 0 || p.Length > 9 || !p.All(char.IsAsciiDigit) || (p.Length > 1 && p[0] == '0')) return false;
            n[i] = int.Parse(p, CultureInfo.InvariantCulture);
        }
        v = new SemVer(n[0], n[1], n[2]);
        return true;
    }

    public static SemVer Parse(string s) => TryParse(s, out var v) ? v : throw new FormatException("Geçersiz sürüm: " + s);

    public int CompareTo(SemVer o) =>
        Major != o.Major ? Major.CompareTo(o.Major) : Minor != o.Minor ? Minor.CompareTo(o.Minor) : Patch.CompareTo(o.Patch);

    public static bool operator >(SemVer a, SemVer b) => a.CompareTo(b) > 0;
    public static bool operator <(SemVer a, SemVer b) => a.CompareTo(b) < 0;
    public static bool operator >=(SemVer a, SemVer b) => a.CompareTo(b) >= 0;
    public static bool operator <=(SemVer a, SemVer b) => a.CompareTo(b) <= 0;

    public override string ToString() => FormattableString.Invariant($"{Major}.{Minor}.{Patch}");
}
