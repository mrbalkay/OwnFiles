using Own.Core.Api;

namespace Own.Core.Transfer;

/// <summary>Yeniden deneme (§5.8): üstel geri çekilme 5 sn → 15 dk tavan, ±%20 sarsıntı.</summary>
public static class RetryPolicy
{
    public static readonly TimeSpan First = TimeSpan.FromSeconds(5);
    public static readonly TimeSpan Max = TimeSpan.FromMinutes(15);

    /// <param name="attempts">Şimdiye kadarki başarısız deneme sayısı (0 = ilk hata).</param>
    public static TimeSpan Next(int attempts, Random rnd)
    {
        var baseSec = First.TotalSeconds * Math.Pow(3, Math.Clamp(attempts, 0, 20));
        var capped = Math.Min(baseSec, Max.TotalSeconds);
        var jitter = 1 + ((rnd.NextDouble() * 2) - 1) * 0.2;
        return TimeSpan.FromSeconds(capped * jitter);
    }

    /// <summary>Geçici hata mı (ağ, zaman aşımı, 5xx, 408, 429)? 4xx kalıcıdır (409 planlayıcıya döner).</summary>
    public static bool IsTransient(Exception e) => e switch
    {
        ServerUnreachableException => true,
        HttpRequestException => true,
        TimeoutException => true,
        ApiError a => a.Status >= 500 || a.Status is 408 or 429,
        IOException => true, // yerel dosya kilitli (Word açık) vb.
        _ => false,
    };

    /// <summary>Bekleme süresi: 429'da <c>Retry-After</c>, değilse geri çekilme.</summary>
    public static TimeSpan DelayFor(Exception e, int attempts, Random rnd) =>
        e is ApiError { Status: 429, RetryAfter: { } ra } && ra > TimeSpan.Zero ? ra : Next(attempts, rnd);
}
