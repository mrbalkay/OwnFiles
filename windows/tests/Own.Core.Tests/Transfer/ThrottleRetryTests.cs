using Own.Core.Api;
using Own.Core.Tests.Fakes;
using Own.Core.Transfer;

namespace Own.Core.Tests.Transfer;

public class ThrottleTests
{
    [Fact]
    public async Task Yuz_KB_Saniyede_300_KB_Uc_Saniye()
    {
        var clock = new FakeClock();
        var t = new Throttle(() => 100 * 1024, clock);
        for (var i = 0; i < 30; i++) await t.WaitAsync(10 * 1024);
        Assert.InRange(clock.TotalDelayed.TotalSeconds, 2.99, 3.01);
    }

    [Fact]
    public async Task Sinirsiz_Beklemez()
    {
        var clock = new FakeClock();
        var t = new Throttle(() => 0, clock);
        await t.WaitAsync(10_000_000);
        Assert.Equal(TimeSpan.Zero, clock.TotalDelayed);
    }

    [Fact]
    public async Task Ayar_Canli_Degisir()
    {
        var clock = new FakeClock();
        long rate = 0;
        var t = new Throttle(() => rate, clock);
        await t.WaitAsync(1_000_000);
        rate = 1000;
        await t.WaitAsync(2000);
        Assert.InRange(clock.TotalDelayed.TotalSeconds, 1.99, 2.01);
    }

    [Fact]
    public async Task Bosta_Biriken_Jeton_En_Cok_Bir_Saniye()
    {
        var clock = new FakeClock();
        var t = new Throttle(() => 1000, clock);
        await t.WaitAsync(1); // saati başlat
        clock.UtcNow += TimeSpan.FromHours(1);
        var before = clock.TotalDelayed;
        await t.WaitAsync(3000);
        Assert.InRange((clock.TotalDelayed - before).TotalSeconds, 1.99, 2.01);
    }
}

public class RetryPolicyTests
{
    [Fact]
    public void Ilk_Bes_Saniye_Tavan_On_Bes_Dakika_Sarsinti_Yuzde_Yirmi()
    {
        var rnd = new Random(1);
        for (var i = 0; i < 200; i++)
        {
            Assert.InRange(RetryPolicy.Next(0, rnd).TotalSeconds, 4.0, 6.0);
            Assert.InRange(RetryPolicy.Next(30, rnd).TotalMinutes, 12.0, 18.0);
        }
        Assert.True(RetryPolicy.Next(1, new Random(2)) > RetryPolicy.Next(0, new Random(2)));
    }

    [Fact]
    public void Gecici_Hatalar()
    {
        Assert.True(RetryPolicy.IsTransient(new ServerUnreachableException()));
        Assert.True(RetryPolicy.IsTransient(new ApiError(503, "x", null)));
        Assert.True(RetryPolicy.IsTransient(new ApiError(429, "rate_limited", null)));
        Assert.True(RetryPolicy.IsTransient(new IOException("kilitli")));
        Assert.False(RetryPolicy.IsTransient(new ApiError(403, "forbidden", null)));
        Assert.False(RetryPolicy.IsTransient(new ApiError(409, "version_conflict", null)));
        Assert.False(RetryPolicy.IsTransient(new ApiError(413, "quota_exceeded", null)));
    }

    [Fact]
    public void Retry_After_Uyulur() =>
        Assert.Equal(TimeSpan.FromSeconds(42), RetryPolicy.DelayFor(new ApiError(429, "rate_limited", null, retryAfter: TimeSpan.FromSeconds(42)), 0, new Random()));
}
