using System.Text.Json;
using Own.Core.Model;

namespace Own.Core.Api;

/// <summary>Sunucunun <c>{"error":{code,message,...}}</c> yanıtı.</summary>
public sealed class ApiError : Exception
{
    public ApiError(int status, string code, string? message, string? field = null, JsonElement? extra = null, TimeSpan? retryAfter = null)
        : base(message is { Length: > 0 } ? $"{status} {code}: {message}" : $"{status} {code}")
    {
        Status = status;
        Code = code;
        Field = field;
        Extra = extra;
        RetryAfter = retryAfter;
    }

    public int Status { get; }
    public string Code { get; }
    public string? Field { get; }
    /// <summary>Hata nesnesinin tamamı (<c>node</c>, <c>received</c>, <c>node_id</c> gibi ekler için).</summary>
    public JsonElement? Extra { get; }
    public TimeSpan? RetryAfter { get; }

    public bool Is(int status, string code) => Status == status && Code == code;

    /// <summary>409 <c>offset_mismatch</c> ekindeki <c>received</c>.</summary>
    public long? Received => Extra is { } e && e.TryGetProperty("received", out var r) && r.TryGetInt64(out var v) ? v : null;

    /// <summary>409 <c>name_exists</c> ekindeki <c>node_id</c>.</summary>
    public string? NodeId => Extra is { } e && e.TryGetProperty("node_id", out var r) && r.ValueKind == JsonValueKind.String ? r.GetString() : null;

    /// <summary>409 <c>version_conflict</c> ekindeki güncel düğüm.</summary>
    public RemoteNode? ConflictNode => Extra is { } e && e.TryGetProperty("node", out var n) && n.ValueKind == JsonValueKind.Object
        ? n.Deserialize(OwnJsonContext.Default.RemoteNode)
        : null;
}

/// <summary>DNS, bağlantı, TLS ya da zaman aşımı hatası: sunucuya hiç ulaşılamadı.</summary>
public sealed class ServerUnreachableException : Exception
{
    public const string UserMessage = "Sunucuya ulaşılamıyor. Tailscale bağlı mı?";

    public ServerUnreachableException(Exception? inner = null) : base(UserMessage, inner) { }
}
