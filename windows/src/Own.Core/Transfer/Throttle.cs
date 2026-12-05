using Own.Core.Platform;

namespace Own.Core.Transfer;

/// <summary>
/// Bant genişliği sınırı (jeton kovası). Hız her çağrıda <paramref name="bytesPerSec"/>'ten okunur (ayar canlı değişir);
/// 0 ya da negatif = sınırsız. Kova en çok 1 saniyelik veri biriktirir, boş başlar.
/// </summary>
public sealed class Throttle(Func<long> bytesPerSec, IClock? clock = null)
{
    private readonly IClock _clock = clock ?? SystemClock.Instance;
    private readonly object _lock = new();
    private double _tokens;
    private DateTimeOffset? _last;

    public static Throttle Unlimited { get; } = new(() => 0);

    public async ValueTask WaitAsync(int bytes, CancellationToken ct = default)
    {
        var rate = bytesPerSec();
        if (rate <= 0 || bytes <= 0) return;
        TimeSpan wait;
        lock (_lock)
        {
            var now = _clock.UtcNow;
            if (_last is { } last) _tokens = Math.Min(rate, _tokens + (now - last).TotalSeconds * rate);
            _last = now;
            _tokens -= bytes;
            wait = _tokens >= 0 ? TimeSpan.Zero : TimeSpan.FromSeconds(-_tokens / rate);
        }
        if (wait > TimeSpan.Zero) await _clock.Delay(wait, ct);
    }
}
