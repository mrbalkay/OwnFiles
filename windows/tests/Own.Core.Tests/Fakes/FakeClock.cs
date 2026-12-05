using Own.Core.Platform;

namespace Own.Core.Tests.Fakes;

/// <summary>Elle ilerleyen saat; Delay beklemeden zamanı ileri alır.</summary>
public sealed class FakeClock(DateTimeOffset? start = null) : IClock
{
    public DateTimeOffset UtcNow { get; set; } = start ?? DateTimeOffset.Parse("2026-12-05T10:00:00Z");
    public TimeSpan TotalDelayed { get; private set; }

    public Task Delay(TimeSpan delay, CancellationToken ct)
    {
        ct.ThrowIfCancellationRequested();
        UtcNow += delay;
        TotalDelayed += delay;
        return Task.CompletedTask;
    }
}
