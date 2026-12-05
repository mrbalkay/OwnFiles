namespace Own.Core.Model;

/// <summary>Bir öğenin eşitleme durumu (tasarım §5.2).</summary>
public enum SyncState
{
    Placeholder,
    Synced,
    Hydrating,
    LocalNew,
    LocalModified,
    Uploading,
    Downloading,
    Moving,
    Trashing,
    LocalRemoving,
    Conflict,
    Error,
    ReadonlyBlocked,
}

/// <summary>
/// Durum veritabanındaki satır = son başarılı eşitlemedeki <b>taban</b> (base): uzak sürüm + yerel parmak izi.
/// Değişiklikler hep tabana göre bulunur (yerel × taban × uzak).
/// </summary>
public sealed record SyncItem
{
    public required string NodeId { get; init; }
    public string? ParentId { get; init; }
    public required string Kind { get; init; }
    public required string Name { get; init; }
    /// <summary>Eşitleme köküne göre yol, ayıraç <c>\</c> ("Belgeler\Kira.pdf").</summary>
    public required string RelPath { get; init; }
    public long? RemoteVersion { get; init; }
    public string? RemoteSha256 { get; init; }
    public long? RemoteSize { get; init; }
    public string? RemoteMtime { get; init; }
    public string? LocalFileId { get; init; }
    public long? LocalSize { get; init; }
    /// <summary>Yerel değiştirilme zamanı, UTC tick.</summary>
    public long? LocalMtime { get; init; }
    public string Access { get; init; } = AccessLevels.Owner;
    public long? OwnerId { get; init; }
    public SyncState State { get; init; } = SyncState.Synced;
    public string? Error { get; init; }
    public DateTimeOffset? RetryAt { get; init; }
    public int Attempts { get; init; }

    public bool IsFolder => Kind == NodeKinds.Folder;
    public string PathKey => Rules.NameKey.OfPath(RelPath);
    public bool IsReadOnly => !AccessLevels.CanEdit(Access);
}

/// <summary>Durum penceresindeki etkinlik satırı.</summary>
public sealed record Activity(long Id, DateTimeOffset At, string Kind, string RelPath, string? Detail);

public static class ActivityKinds
{
    public const string Uploaded = "uploaded";
    public const string Downloaded = "downloaded";
    public const string Trashed = "trashed";
    public const string Removed = "removed";
    public const string Moved = "moved";
    public const string Conflict = "conflict";
    public const string Error = "error";
}
