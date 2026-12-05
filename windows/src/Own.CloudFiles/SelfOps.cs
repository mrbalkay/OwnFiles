using System.Collections.Concurrent;
using Own.Core.Rules;

namespace Own.CloudFiles;

/// <summary>
/// Motorun kendi disk işlemleri: işlemden önce yol buraya eklenir (5 sn ömür) ve izleyici bu yollardaki olaylardan tetik
/// üretmez (§4.6) — uzaktan gelen taşıma yerel "taşıma" olarak yeniden yüklenmez.
/// </summary>
public sealed class SelfOps(Func<DateTime>? now = null)
{
    public static readonly TimeSpan Lifetime = TimeSpan.FromSeconds(5);
    private readonly ConcurrentDictionary<string, DateTime> _until = new();
    private readonly Func<DateTime> _now = now ?? (() => DateTime.UtcNow);

    public void Mark(string relPath)
    {
        _until[NameKey.OfPath(relPath)] = _now() + Lifetime;
        if (_until.Count > 4096) Sweep();
    }

    /// <summary>Bu yol (ya da bir üstü) kısa süre önce motor tarafından değiştirildi mi?</summary>
    public bool IsSelf(string relPath)
    {
        var key = NameKey.OfPath(relPath);
        var now = _now();
        while (true)
        {
            if (_until.TryGetValue(key, out var until) && until > now) return true;
            var i = key.LastIndexOf('\\');
            if (i < 0) return false;
            key = key[..i];
        }
    }

    private void Sweep()
    {
        var now = _now();
        foreach (var (k, v) in _until)
            if (v <= now) _until.TryRemove(k, out _);
    }
}
