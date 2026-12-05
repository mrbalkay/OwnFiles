using System.Globalization;
using System.Net;
using System.Net.Http.Headers;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;
using System.Text.Encodings.Web;
using System.Text.Json.Serialization.Metadata;
using System.Text.Unicode;
using Own.Core.Model;

namespace Own.Core.Api;

/// <summary><c>GET nodes/{id}/content</c> yanıtı. Çağıran <see cref="IDisposable.Dispose"/> ile kapatır.</summary>
public sealed class ContentResponse(HttpResponseMessage response, Stream stream) : IDisposable
{
    public Stream Stream { get; } = stream;
    public int StatusCode => (int)response.StatusCode;
    /// <summary>Bu yanıttaki gövde uzunluğu (bilinmiyorsa -1).</summary>
    public long Length => response.Content.Headers.ContentLength ?? -1;
    /// <summary>206'da <c>Content-Range</c> başlangıcı; 200'de 0.</summary>
    public long Offset => response.Content.Headers.ContentRange?.From ?? 0;
    /// <summary>Tüm dosyanın boyutu (206'da Content-Range'den, 200'de Content-Length).</summary>
    public long? TotalLength => response.Content.Headers.ContentRange?.Length ?? response.Content.Headers.ContentLength;
    public bool IsPartial => response.StatusCode == HttpStatusCode.PartialContent;
    /// <summary><c>X-OwnFiles-Version</c> (S2).</summary>
    public long? Version => Header("X-OwnFiles-Version") is { } v && long.TryParse(v, NumberStyles.None, CultureInfo.InvariantCulture, out var n) ? n : null;
    /// <summary><c>X-OwnFiles-SHA256</c> (S2).</summary>
    public string? Sha256 => Header("X-OwnFiles-SHA256")?.ToLowerInvariant();
    public string? ETag => response.Headers.ETag?.Tag;

    private string? Header(string name) =>
        response.Headers.TryGetValues(name, out var v) ? v.FirstOrDefault() :
        response.Content.Headers.TryGetValues(name, out var c) ? c.FirstOrDefault() : null;

    public void Dispose()
    {
        Stream.Dispose();
        response.Dispose();
    }
}

/// <summary>
/// OwnFiles REST istemcisi (<c>/api/v1/…</c>, Bearer). Ağ hataları <see cref="ServerUnreachableException"/>,
/// sunucu hataları <see cref="ApiError"/> olarak fırlatılır. Kalıcı silme (purge) uçları bilerek yoktur.
/// </summary>
public sealed class ApiClient
{
    private readonly HttpClient _http;
    private readonly Func<string?> _token;

    public ApiClient(HttpClient http, Uri server, Func<string?> token)
    {
        _http = http;
        _token = token;
        Server = server;
        ApiBase = new Uri(server.AbsoluteUri.TrimEnd('/') + "/api/v1/");
    }

    public Uri Server { get; }
    public Uri ApiBase { get; }

    private static OwnJsonContext Json => OwnJsonContext.Default;

    private static readonly JsonSerializerOptions BodyOptions = new() { Encoder = JavaScriptEncoder.Create(UnicodeRanges.All) };

    // ------------------------------------------------------------------ hesap

    public Task<PingResult> PingAsync(CancellationToken ct = default) => GetAsync("ping", Json.PingResult, ct);

    public async Task<UserInfo> MeAsync(CancellationToken ct = default) => (await GetAsync("me", Json.MeResult, ct)).User;

    public Task<UsageResult> UsageAsync(CancellationToken ct = default) => GetAsync("usage", Json.UsageResult, ct);

    // ------------------------------------------------------------------ düğümler

    public Task<NodeList> ListChildrenAsync(string? parentId, CancellationToken ct = default) =>
        GetAsync("nodes?parent=" + Uri.EscapeDataString(parentId ?? "root"), Json.NodeList, ct);

    public Task<NodeResult> GetNodeAsync(string id, CancellationToken ct = default) =>
        GetAsync("nodes/" + Id(id), Json.NodeResult, ct);

    public async Task<IReadOnlyList<RemoteNode>> SharedWithMeAsync(CancellationToken ct = default) =>
        (await GetAsync("shared-with-me", Json.NodesResult, ct)).Nodes;

    public async Task<RemoteNode> CreateFolderAsync(string? parentId, string name, CancellationToken ct = default)
    {
        var body = new JsonObject { ["parent_id"] = parentId, ["name"] = name };
        return (await SendJsonAsync(HttpMethod.Post, "folders", body, Json.NodeResult, ct)).Node;
    }

    /// <summary>
    /// <c>PATCH nodes/{id}</c>: ad değişimi ve/veya taşıma. <paramref name="move"/> doğruysa <c>parent_id</c> gönderilir
    /// (null = kök). <paramref name="ifVersion"/> tutmazsa 409 <c>version_conflict</c>.
    /// </summary>
    public async Task<RemoteNode> PatchNodeAsync(string id, string? name, bool move, string? parentId, long? ifVersion, CancellationToken ct = default)
    {
        var body = new JsonObject();
        if (name is not null) body["name"] = name;
        if (move) body["parent_id"] = parentId;
        if (ifVersion is not null) body["if_version"] = ifVersion;
        return (await SendJsonAsync(HttpMethod.Patch, "nodes/" + Id(id), body, Json.NodeResult, ct)).Node;
    }

    /// <summary>Çöpe taşır (sunucu 30 gün saklar). Kalıcı silme istemcide yoktur.</summary>
    public Task<BulkResult> TrashAsync(IEnumerable<string> ids, CancellationToken ct = default) =>
        SendJsonAsync(HttpMethod.Post, "nodes/trash", new JsonObject { ["ids"] = IdArray(ids) }, Json.BulkResult, ct);

    public Task<BulkResult> MoveAsync(IEnumerable<string> ids, string? parentId, CancellationToken ct = default) =>
        SendJsonAsync(HttpMethod.Post, "nodes/move", new JsonObject { ["ids"] = IdArray(ids), ["parent_id"] = parentId }, Json.BulkResult, ct);

    // ------------------------------------------------------------------ değişiklik akışı

    public Task<ChangesPage> ChangesAsync(long cursor, int limit = 1000, CancellationToken ct = default) =>
        GetAsync(FormattableString.Invariant($"changes?cursor={cursor}&limit={limit}"), Json.ChangesPage, ct);

    /// <summary>Uzun yoklama (S3): değişiklik varsa hemen, yoksa <paramref name="timeoutSeconds"/> sonra döner.</summary>
    public Task<ChangesWaitResult> ChangesWaitAsync(long cursor, int timeoutSeconds = 25, CancellationToken ct = default) =>
        GetAsync(FormattableString.Invariant($"changes/wait?cursor={cursor}&timeout={timeoutSeconds}"), Json.ChangesWaitResult, ct);

    // ------------------------------------------------------------------ yükleme

    public async Task<UploadStartResult> UploadStartAsync(UploadStart start, CancellationToken ct = default)
    {
        using var req = new HttpRequestMessage(HttpMethod.Post, new Uri(ApiBase, "uploads"))
        {
            Content = JsonContent(JsonSerializer.Serialize(start, Json.UploadStart)),
        };
        return await SendAsync(req, Json.UploadStartResult, ct);
    }

    /// <summary><c>PUT uploads/{id}?offset=N[&amp;complete=1]</c>; gövde ham bayt.</summary>
    public async Task<UploadPutResult> UploadPutAsync(string id, long offset, HttpContent chunk, bool complete, CancellationToken ct = default)
    {
        var q = FormattableString.Invariant($"uploads/{Id(id)}?offset={offset}") + (complete ? "&complete=1" : "");
        using var req = new HttpRequestMessage(HttpMethod.Put, new Uri(ApiBase, q)) { Content = chunk };
        chunk.Headers.ContentType ??= new MediaTypeHeaderValue("application/octet-stream");
        return await SendAsync(req, Json.UploadPutResult, ct);
    }

    public async Task<long> UploadStatusAsync(string id, CancellationToken ct = default) =>
        (await GetAsync("uploads/" + Id(id), Json.UploadReceived, ct)).Received;

    public Task<UploadComplete> UploadCompleteAsync(string id, CancellationToken ct = default) =>
        SendJsonAsync(HttpMethod.Post, "uploads/" + Id(id) + "/complete", new JsonObject(), Json.UploadComplete, ct);

    // ------------------------------------------------------------------ indirme

    /// <summary><c>GET nodes/{id}/content</c>, isteğe bağlı <c>Range: bytes=from-to</c>.</summary>
    public async Task<ContentResponse> OpenContentAsync(string id, long? from = null, long? to = null, CancellationToken ct = default)
    {
        var req = new HttpRequestMessage(HttpMethod.Get, new Uri(ApiBase, "nodes/" + Id(id) + "/content"));
        if (from is not null || to is not null) req.Headers.Range = new RangeHeaderValue(from ?? 0, to);
        var resp = await SendRawAsync(req, HttpCompletionOption.ResponseHeadersRead, ct);
        if (!resp.IsSuccessStatusCode)
        {
            using (resp) throw await ToErrorAsync(resp, ct);
        }
        var stream = await resp.Content.ReadAsStreamAsync(ct);
        return new ContentResponse(resp, stream);
    }

    /// <summary>
    /// Sunucuya göreli bir indirme adresini (yalnız <c>/api/v1/</c> altı) Bearer ile <paramref name="dest"/>'e indirir.
    /// </summary>
    public async Task DownloadAsync(string relativeUrl, Stream dest, IProgress<long>? progress = null, CancellationToken ct = default)
    {
        if (!relativeUrl.StartsWith("/api/v1/", StringComparison.Ordinal) || relativeUrl.Contains("..", StringComparison.Ordinal)
            || relativeUrl.Contains("//", StringComparison.Ordinal))
            throw new ArgumentException("Yalnız /api/v1/ altındaki adresler indirilebilir.", nameof(relativeUrl));
        var url = new Uri(new Uri(Server.GetLeftPart(UriPartial.Authority)), relativeUrl);
        using var req = new HttpRequestMessage(HttpMethod.Get, url);
        using var resp = await SendRawAsync(req, HttpCompletionOption.ResponseHeadersRead, ct);
        if (!resp.IsSuccessStatusCode) throw await ToErrorAsync(resp, ct);
        await using var src = await resp.Content.ReadAsStreamAsync(ct);
        var buf = new byte[81920];
        long total = 0;
        int n;
        try
        {
            while ((n = await src.ReadAsync(buf, ct)) > 0)
            {
                await dest.WriteAsync(buf.AsMemory(0, n), ct);
                total += n;
                progress?.Report(total);
            }
        }
        catch (IOException e) when (!ct.IsCancellationRequested)
        {
            throw new ServerUnreachableException(e);
        }
    }

    // ------------------------------------------------------------------ güncelleme

    /// <summary><c>GET desktop/update?current=</c>: 204 → null.</summary>
    public async Task<UpdateInfo?> DesktopUpdateAsync(string current, CancellationToken ct = default)
    {
        using var req = new HttpRequestMessage(HttpMethod.Get, new Uri(ApiBase, "desktop/update?current=" + Uri.EscapeDataString(current)));
        using var resp = await SendRawAsync(req, HttpCompletionOption.ResponseContentRead, ct);
        if (resp.StatusCode == HttpStatusCode.NoContent) return null;
        if (!resp.IsSuccessStatusCode) throw await ToErrorAsync(resp, ct);
        return await ReadAsync(resp, Json.UpdateInfo, ct);
    }

    // ------------------------------------------------------------------ paylaşım (P2 için)

    public Task<MembersResult> MembersAsync(string nodeId, CancellationToken ct = default) =>
        GetAsync("nodes/" + Id(nodeId) + "/members", Json.MembersResult, ct);

    public async Task<SharesResult> SharesAsync(string? nodeId = null, CancellationToken ct = default) =>
        await GetAsync("shares" + (nodeId is null ? "" : "?node_id=" + Uri.EscapeDataString(nodeId)), Json.SharesResult, ct);

    public Task<ShareCreated> CreateShareAsync(string nodeId, CancellationToken ct = default) =>
        SendJsonAsync(HttpMethod.Post, "shares", new JsonObject { ["node_id"] = nodeId }, Json.ShareCreated, ct);

    // ------------------------------------------------------------------ masaüstü girişi

    public Task<DesktopStartResult> DesktopStartAsync(string deviceName, CancellationToken ct = default) =>
        SendJsonAsync(HttpMethod.Post, "auth/desktop/start",
            new JsonObject { ["device_name"] = deviceName, ["platform"] = "windows" }, Json.DesktopStartResult, ct);

    /// <summary><c>POST auth/desktop/poll</c>: HTTP durumu (202/200/410) ve gövde.</summary>
    public async Task<(int Status, DesktopPollResult Body)> DesktopPollAsync(string pollToken, CancellationToken ct = default)
    {
        using var req = new HttpRequestMessage(HttpMethod.Post, new Uri(ApiBase, "auth/desktop/poll"))
        {
            Content = JsonContent(new JsonObject { ["poll_token"] = pollToken }.ToJsonString(BodyOptions)),
        };
        using var resp = await SendRawAsync(req, HttpCompletionOption.ResponseContentRead, ct, sendToken: false);
        var code = (int)resp.StatusCode;
        if (code is 200 or 202 or 410)
            return (code, await ReadAsync(resp, Json.DesktopPollResult, ct));
        throw await ToErrorAsync(resp, ct);
    }

    // ------------------------------------------------------------------ altyapı

    private static string Id(string id)
    {
        if (id.Length == 0 || id.Any(c => !(char.IsAsciiLetterOrDigit(c) || c == '-')))
            throw new ArgumentException("Geçersiz düğüm kimliği.", nameof(id));
        return id;
    }

    private static JsonArray IdArray(IEnumerable<string> ids) => new(ids.Select(i => (JsonNode?)JsonValue.Create(Id(i))).ToArray());

    private static StringContent JsonContent(string json) => new(json, Encoding.UTF8, "application/json");

    private async Task<T> GetAsync<T>(string path, JsonTypeInfo<T> type, CancellationToken ct)
    {
        using var req = new HttpRequestMessage(HttpMethod.Get, new Uri(ApiBase, path));
        return await SendAsync(req, type, ct);
    }

    private async Task<T> SendJsonAsync<T>(HttpMethod method, string path, JsonObject body, JsonTypeInfo<T> type, CancellationToken ct)
    {
        using var req = new HttpRequestMessage(method, new Uri(ApiBase, path)) { Content = JsonContent(body.ToJsonString(BodyOptions)) };
        return await SendAsync(req, type, ct);
    }

    private async Task<T> SendAsync<T>(HttpRequestMessage req, JsonTypeInfo<T> type, CancellationToken ct)
    {
        using var resp = await SendRawAsync(req, HttpCompletionOption.ResponseContentRead, ct);
        if (!resp.IsSuccessStatusCode) throw await ToErrorAsync(resp, ct);
        return await ReadAsync(resp, type, ct);
    }

    private static async Task<T> ReadAsync<T>(HttpResponseMessage resp, JsonTypeInfo<T> type, CancellationToken ct)
    {
        await using var s = await resp.Content.ReadAsStreamAsync(ct);
        return await JsonSerializer.DeserializeAsync(s, type, ct)
            ?? throw new ApiError((int)resp.StatusCode, "invalid_response", "Boş yanıt");
    }

    private async Task<HttpResponseMessage> SendRawAsync(HttpRequestMessage req, HttpCompletionOption option, CancellationToken ct, bool sendToken = true)
    {
        if (sendToken && _token() is { Length: > 0 } t) req.Headers.Authorization = new AuthenticationHeaderValue("Bearer", t);
        req.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
        try
        {
            return await _http.SendAsync(req, option, ct);
        }
        catch (HttpRequestException e)
        {
            throw new ServerUnreachableException(e);
        }
        catch (TaskCanceledException e) when (!ct.IsCancellationRequested)
        {
            throw new ServerUnreachableException(e); // HttpClient zaman aşımı
        }
    }

    private static async Task<ApiError> ToErrorAsync(HttpResponseMessage resp, CancellationToken ct)
    {
        var status = (int)resp.StatusCode;
        TimeSpan? retry = resp.Headers.RetryAfter?.Delta
            ?? (resp.Headers.RetryAfter?.Date is { } d ? d - DateTimeOffset.UtcNow : null);
        string code = "http_" + status;
        string? field = null;
        string? message = resp.ReasonPhrase;
        JsonElement? extra = null;
        try
        {
            var text = await resp.Content.ReadAsStringAsync(ct);
            if (text.Length > 0)
            {
                using var doc = JsonDocument.Parse(text);
                if (doc.RootElement.ValueKind == JsonValueKind.Object && doc.RootElement.TryGetProperty("error", out var err)
                    && err.ValueKind == JsonValueKind.Object)
                {
                    extra = err.Clone();
                    if (err.TryGetProperty("code", out var c) && c.ValueKind == JsonValueKind.String) code = c.GetString()!;
                    if (err.TryGetProperty("message", out var m) && m.ValueKind == JsonValueKind.String) message = m.GetString();
                    if (err.TryGetProperty("field", out var f) && f.ValueKind == JsonValueKind.String) field = f.GetString();
                }
            }
        }
        catch (JsonException)
        {
            // gövde JSON değil: durum kodu yeterli
        }
        return new ApiError(status, code, message, field, extra, retry);
    }
}
