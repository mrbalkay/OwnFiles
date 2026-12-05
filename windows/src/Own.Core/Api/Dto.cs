using System.Text.Json;
using System.Text.Json.Serialization;
using Own.Core.Model;

namespace Own.Core.Api;

public sealed record PingResult(bool Ok, string? Version, int Schema);
public sealed record MeResult(UserInfo User);
public sealed record UsageResult(long UsedBytes, long? QuotaBytes, long TrashBytes, long VersionsBytes);
public sealed record PathEntry(string Id, string Name);
public sealed record FolderInfo(string Id, string Name, IReadOnlyList<PathEntry>? Path);
public sealed record NodeList(FolderInfo? Folder, IReadOnlyList<RemoteNode> Nodes);
public sealed record NodesResult(IReadOnlyList<RemoteNode> Nodes);
public sealed record NodeResult(RemoteNode Node, IReadOnlyList<PathEntry>? Path);
public sealed record BulkFailure(string Id, string Code);
public sealed record BulkResult(IReadOnlyList<RemoteNode>? Done, IReadOnlyList<BulkFailure>? Failed);

/// <summary><c>POST uploads</c> gövdesi.</summary>
public sealed record UploadStart
{
    public required string Filename { get; init; }
    public long Size { get; init; }
    public string? ParentId { get; init; }
    public string? Sha256 { get; init; }
    public string? OnConflict { get; init; }
    public string? TargetNodeId { get; init; }
    public long? IfVersion { get; init; }
    /// <summary>Dosyanın mtime'ı, UTC ISO-8601 <c>Z</c>.</summary>
    public string? ModifiedAt { get; init; }
}

public sealed record UploadComplete(string Status, RemoteNode Node);
public sealed record UploadStartResult(string? Id, long ChunkSize, long Received, UploadComplete? Complete);
public sealed record UploadPutResult(long Received, UploadComplete? Complete);
public sealed record UploadReceived(long Received);

public sealed record UpdateInfo(string Version, string Url, string Sha256, long Size, string? Notes);

public sealed record Member(long UserId, string Name, string Email, string Role, string? InheritedFrom);
public sealed record MemberOwner(long Id, string Name, string Email);
public sealed record MembersResult(MemberOwner Owner, IReadOnlyList<Member> Members);
public sealed record ShareInfo(long Id, string NodeId, string? NodeName, bool HasPassword, DateTimeOffset? ExpiresAt,
    bool AllowDownload, DateTimeOffset? RevokedAt, long AccessCount, DateTimeOffset? CreatedAt);
public sealed record SharesResult(IReadOnlyList<ShareInfo> Shares);
public sealed record ShareCreated(ShareInfo Share, string Url);

public sealed record DesktopStartResult(string PollToken, string UserCode, string LoginUrl, int ExpiresIn, int Interval);
public sealed record DesktopPollResult(string? Status, string? Token, UserInfo? User);

public sealed record ErrorBody(ErrorDetail? Error);
public sealed record ErrorDetail(string? Code, string? Message, string? Field);

[JsonSourceGenerationOptions(PropertyNamingPolicy = JsonKnownNamingPolicy.SnakeCaseLower,
    DefaultIgnoreCondition = JsonIgnoreCondition.WhenWritingNull)]
[JsonSerializable(typeof(PingResult))]
[JsonSerializable(typeof(MeResult))]
[JsonSerializable(typeof(UsageResult))]
[JsonSerializable(typeof(NodeList))]
[JsonSerializable(typeof(NodesResult))]
[JsonSerializable(typeof(NodeResult))]
[JsonSerializable(typeof(BulkResult))]
[JsonSerializable(typeof(ChangesPage))]
[JsonSerializable(typeof(ChangesWaitResult))]
[JsonSerializable(typeof(UploadStart))]
[JsonSerializable(typeof(UploadStartResult))]
[JsonSerializable(typeof(UploadPutResult))]
[JsonSerializable(typeof(UploadReceived))]
[JsonSerializable(typeof(UploadComplete))]
[JsonSerializable(typeof(UpdateInfo))]
[JsonSerializable(typeof(MembersResult))]
[JsonSerializable(typeof(SharesResult))]
[JsonSerializable(typeof(ShareCreated))]
[JsonSerializable(typeof(DesktopStartResult))]
[JsonSerializable(typeof(DesktopPollResult))]
[JsonSerializable(typeof(ErrorBody))]
[JsonSerializable(typeof(RemoteNode))]
[JsonSerializable(typeof(JsonElement))]
[JsonSerializable(typeof(Own.Core.Transfer.UploadJournal))]
[JsonSerializable(typeof(List<Own.Core.Sync.SharedRoot>))]
[JsonSerializable(typeof(List<string>))]
public sealed partial class OwnJsonContext : JsonSerializerContext;
