using Own.Core.Model;

namespace Own.Core.Api;

public sealed record LoginStart(string PollToken, string UserCode, Uri LoginUrl, TimeSpan ExpiresIn, TimeSpan Interval);

/// <summary>Tarayıcıyla girişin sonucu.</summary>
public abstract record LoginResult
{
    public sealed record Approved(string Token, UserInfo User) : LoginResult;
    public sealed record Denied : LoginResult;
    public sealed record Expired : LoginResult;
    public sealed record Used : LoginResult;
}

/// <summary>
/// Tarayıcıyla masaüstü girişi (S1): <c>start</c> → kullanıcı web'de onaylar → <c>poll</c>. Parola uygulamaya yazılmaz.
/// </summary>
public sealed class DesktopLogin(ApiClient api, Func<TimeSpan, CancellationToken, Task>? delay = null, Func<DateTimeOffset>? now = null)
{
    private readonly Func<TimeSpan, CancellationToken, Task> _delay = delay ?? Task.Delay;
    private readonly Func<DateTimeOffset> _now = now ?? (() => DateTimeOffset.UtcNow);

    public async Task<LoginStart> StartAsync(string deviceName, CancellationToken ct = default)
    {
        var name = string.IsNullOrWhiteSpace(deviceName) ? "Windows" : deviceName.Trim();
        if (name.Length > 120) name = name[..120];
        var r = await api.DesktopStartAsync(name, ct);
        if (!Uri.TryCreate(r.LoginUrl, UriKind.Absolute, out var url) || url.Scheme != api.Server.Scheme
            || !ServerAddress.IsSameOrigin(api.Server, url))
            throw new InvalidOperationException("Sunucunun verdiği giriş adresi sunucuyla aynı kökte değil; açılmadı.");
        return new LoginStart(r.PollToken, r.UserCode, url, TimeSpan.FromSeconds(Math.Max(1, r.ExpiresIn)),
            TimeSpan.FromSeconds(Math.Clamp(r.Interval, 1, 30)));
    }

    public async Task<LoginResult> PollUntilDoneAsync(LoginStart s, CancellationToken ct = default)
    {
        var deadline = _now() + s.ExpiresIn;
        while (true)
        {
            ct.ThrowIfCancellationRequested();
            var (status, body) = await api.DesktopPollAsync(s.PollToken, ct);
            switch (status)
            {
                case 200 when body.Token is { Length: > 0 } token && body.User is not null:
                    return new LoginResult.Approved(token, body.User);
                case 410:
                    return body.Status switch
                    {
                        "denied" => new LoginResult.Denied(),
                        "used" => new LoginResult.Used(),
                        _ => new LoginResult.Expired(),
                    };
            }
            if (_now() >= deadline) return new LoginResult.Expired();
            await _delay(s.Interval, ct);
        }
    }
}
