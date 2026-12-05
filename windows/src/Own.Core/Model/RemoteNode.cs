namespace Own.Core.Model;

/// <summary>Düğüm sahibinin özeti.</summary>
public sealed record OwnerRef(long Id, string Name);

/// <summary>Sunucudaki Node nesnesi (docs/ARCHITECTURE.md §4 "Node nesnesi"; S2 ile <c>sha256</c>).</summary>
public sealed record RemoteNode
{
    public required string Id { get; init; }
    public string? ParentId { get; init; }
    public required string Kind { get; init; }
    public required string Name { get; init; }
    public long Size { get; init; }
    public string? Mime { get; init; }
    public DateTimeOffset? TrashedAt { get; init; }
    public DateTimeOffset? CreatedAt { get; init; }
    public DateTimeOffset? UpdatedAt { get; init; }
    public long Version { get; init; }
    public OwnerRef? Owner { get; init; }
    public string Access { get; init; } = "owner";
    public bool Shared { get; init; }
    public string? Sha256 { get; init; }
    public string? ShortcutTargetId { get; init; }

    public bool IsFolder => Kind == NodeKinds.Folder;
    public bool IsFile => Kind == NodeKinds.File;
    public bool IsShortcut => Kind == NodeKinds.Shortcut;
    public bool IsTrashed => TrashedAt is not null;
    public bool CanEdit => AccessLevels.CanEdit(Access);
}

public static class NodeKinds
{
    public const string Folder = "folder";
    public const string File = "file";
    public const string Shortcut = "shortcut";
}

/// <summary>Roller: viewer &lt; commenter &lt; editor &lt; owner.</summary>
public static class AccessLevels
{
    public const string Owner = "owner";
    public const string Editor = "editor";
    public const string Commenter = "commenter";
    public const string Viewer = "viewer";

    public static int Rank(string? access) => access switch
    {
        Owner => 4,
        Editor => 3,
        Commenter => 2,
        Viewer => 1,
        _ => 0,
    };

    public static bool CanEdit(string? access) => Rank(access) >= Rank(Editor);
}

/// <summary><c>GET changes</c> satırı: <c>{seq, node_id, op, at, subtree, node|null}</c>.</summary>
public sealed record ChangeRow
{
    public long Seq { get; init; }
    public required string NodeId { get; init; }
    public required string Op { get; init; }
    public DateTimeOffset? At { get; init; }
    public bool Subtree { get; init; }
    public RemoteNode? Node { get; init; }

    /// <summary>Düğüm artık yok (silindi, çöpte ya da erişim kalktı).</summary>
    public bool IsGone => Node is null || Node.IsTrashed;
}

public sealed record ChangesPage(IReadOnlyList<ChangeRow> Changes, long Cursor, bool More);

public sealed record ChangesWaitResult(bool Changed, long Cursor);

public sealed record UserInfo
{
    public long Id { get; init; }
    public string Email { get; init; } = "";
    public string Name { get; init; } = "";
    public bool IsAdmin { get; init; }
    public string? Locale { get; init; }
    public string? Timezone { get; init; }
    public long? QuotaBytes { get; init; }
    public long UsedBytes { get; init; }
}
