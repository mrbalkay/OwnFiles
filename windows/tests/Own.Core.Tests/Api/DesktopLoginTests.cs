using Own.Core.Api;
using Own.Core.Tests.Fakes;

namespace Own.Core.Tests.Api;

public class DesktopLoginTests
{
    private const string Start = """{"poll_token":"PT","user_code":"ABCD-EFGH","login_url":"https://own.test:8444/app/#/desktop-login/ABCD-EFGH","expires_in":600,"interval":2}""";

    private static DesktopLogin Login(FakeHandler h, List<TimeSpan>? waits = null, Func<DateTimeOffset>? now = null) =>
        new(TestApi.Client(h, token: null), (t, _) => { waits?.Add(t); return Task.CompletedTask; }, now);

    [Fact]
    public async Task Start_Cihaz_Adi_ve_Platform()
    {
        var h = new FakeHandler(FakeHandler.Json(201, Start));
        var s = await Login(h).StartAsync("MASAÜSTÜ-PC");
        Assert.Equal("ABCD-EFGH", s.UserCode);
        Assert.Equal(TimeSpan.FromSeconds(2), s.Interval);
        Assert.Equal("""{"device_name":"MASAÜSTÜ-PC","platform":"windows"}""", FakeHandler.BodyText(h.Requests[0]));
        Assert.Null(h.Requests[0].Authorization);
    }

    [Fact]
    public async Task Baska_Koke_Isaret_Eden_Giris_Adresi_Reddedilir()
    {
        var h = new FakeHandler(FakeHandler.Json(201, Start.Replace("own.test:8444", "evil.test")));
        await Assert.ThrowsAsync<InvalidOperationException>(() => Login(h).StartAsync("PC"));
        var h2 = new FakeHandler(FakeHandler.Json(201, Start.Replace("https://own.test:8444", "http://own.test:8444")));
        await Assert.ThrowsAsync<InvalidOperationException>(() => Login(h2).StartAsync("PC"));
    }

    [Fact]
    public async Task Bekle_Bekle_Onay()
    {
        var h = new FakeHandler(
            FakeHandler.Json(201, Start),
            FakeHandler.Json(202, """{"status":"pending"}"""),
            FakeHandler.Json(202, """{"status":"pending"}"""),
            FakeHandler.Json(200, """{"token":"T0K","user":{"id":3,"email":"a@x.com","name":"Ayşe"}}"""));
        var waits = new List<TimeSpan>();
        var login = Login(h, waits);
        var r = await login.PollUntilDoneAsync(await login.StartAsync("PC"));
        var ok = Assert.IsType<LoginResult.Approved>(r);
        Assert.Equal("T0K", ok.Token);
        Assert.Equal(3, ok.User.Id);
        Assert.Equal(2, waits.Count);
        Assert.All(waits, w => Assert.Equal(TimeSpan.FromSeconds(2), w));
        Assert.Equal("""{"poll_token":"PT"}""", FakeHandler.BodyText(h.Requests[1]));
    }

    [Theory]
    [InlineData("denied", typeof(LoginResult.Denied))]
    [InlineData("expired", typeof(LoginResult.Expired))]
    [InlineData("used", typeof(LoginResult.Used))]
    public async Task Status_410_Eslemesi(string status, Type expected)
    {
        var h = new FakeHandler(FakeHandler.Json(201, Start), FakeHandler.Json(410, $$"""{"status":"{{status}}"}"""));
        var login = Login(h);
        var r = await login.PollUntilDoneAsync(await login.StartAsync("PC"));
        Assert.IsType(expected, r);
    }

    [Fact]
    public async Task Yerel_Sure_Dolunca_Expired()
    {
        var t = DateTimeOffset.Parse("2026-12-05T10:00:00Z");
        var h = new FakeHandler((req, _) => req.RequestUri!.AbsolutePath.EndsWith("start")
            ? FakeHandler.Json(201, Start) : FakeHandler.Json(202, """{"status":"pending"}"""));
        var login = new DesktopLogin(TestApi.Client(h, null), (d, _) => { t += d; return Task.CompletedTask; }, () => t);
        var r = await login.PollUntilDoneAsync(await login.StartAsync("PC"));
        Assert.IsType<LoginResult.Expired>(r);
        Assert.InRange(h.Requests.Count, 300, 303);
    }

    [Fact]
    public async Task Beklenmeyen_Durum_Hata()
    {
        var h = new FakeHandler(FakeHandler.Json(201, Start), FakeHandler.Error(429, "rate_limited"));
        var login = Login(h);
        var s = await login.StartAsync("PC");
        var e = await Assert.ThrowsAsync<ApiError>(() => login.PollUntilDoneAsync(s));
        Assert.Equal(429, e.Status);
    }
}
