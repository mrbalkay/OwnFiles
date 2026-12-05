using System.Net;
using System.Text;

namespace Own.Core.Tests.Fakes;

/// <summary>İstekleri kaydeden ve sırayla/işlevle yanıt veren sahte HTTP işleyicisi.</summary>
public sealed class FakeHandler : HttpMessageHandler
{
    public sealed record Seen(HttpMethod Method, Uri Uri, string? Authorization, string? Range, byte[] Body);

    private readonly Func<HttpRequestMessage, byte[], HttpResponseMessage> _respond;
    public List<Seen> Requests { get; } = [];

    public FakeHandler(Func<HttpRequestMessage, byte[], HttpResponseMessage> respond) => _respond = respond;

    public FakeHandler(params HttpResponseMessage[] queue)
    {
        var q = new Queue<HttpResponseMessage>(queue);
        _respond = (_, _) => q.Dequeue();
    }

    protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken ct)
    {
        var body = request.Content is null ? [] : await request.Content.ReadAsByteArrayAsync(ct);
        Requests.Add(new Seen(request.Method, request.RequestUri!, request.Headers.Authorization?.ToString(),
            request.Headers.Range?.ToString(), body));
        return _respond(request, body);
    }

    public static HttpResponseMessage Json(int status, string json) =>
        new((HttpStatusCode)status) { Content = new StringContent(json, Encoding.UTF8, "application/json") };

    public static HttpResponseMessage Error(int status, string code, string extra = "") =>
        Json(status, "{\"error\":{\"code\":\"" + code + "\",\"message\":\"x\"" + extra + "}}");

    public static string BodyText(Seen s) => Encoding.UTF8.GetString(s.Body);
}

public static class TestApi
{
    public static readonly Uri Server = new("https://own.test:8444");

    public static Own.Core.Api.ApiClient Client(FakeHandler h, string? token = "tok") =>
        new(new HttpClient(h), Server, () => token);

    public static string Node(string id, string name, string? parent = null, string kind = "file", long version = 1,
        string? sha = null, long size = 3, string access = "owner", string? trashed = null) =>
        $$"""{"id":"{{id}}","parent_id":{{Q(parent)}},"kind":"{{kind}}","name":"{{name}}","size":{{size}},"version":{{version}},"sha256":{{Q(sha)}},"access":"{{access}}","trashed_at":{{Q(trashed)}},"owner":{"id":1,"name":"Ayşe"},"created_at":"2026-11-30T10:00:00Z","updated_at":"2026-11-30T10:00:00Z"}""";

    private static string Q(string? s) => s is null ? "null" : "\"" + s + "\"";
}
