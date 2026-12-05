using Own.Core.Model;
using Own.Core.Sync;

namespace Own.Core.Tests.Sync;

/// <summary>Planlayıcı testleri için kısa kurucular.</summary>
internal static class P
{
    public const string ShaA = "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";
    public const string ShaB = "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb";
    public const string ShaC = "cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc";
    public const string Shared = "Benimle paylaşılanlar";
    public static readonly DateTime Now = new(2026, 12, 5, 14, 30, 0, DateTimeKind.Local);

    public static SyncItem Base(string path = "Belgeler\\a.txt", string id = "n1", string? parent = "f1", long ver = 3, string? sha = ShaA,
        long size = 10, long mtime = 100, string access = "owner", string kind = "file", long owner = 1, SyncState state = SyncState.Synced) => new()
    {
        NodeId = id, ParentId = parent, Kind = kind, Name = RelPath.Name(path), RelPath = path, RemoteVersion = ver,
        RemoteSha256 = kind == "file" ? sha : null, RemoteSize = size, LocalSize = kind == "file" ? size : null,
        LocalMtime = kind == "file" ? mtime : null, LocalFileId = "fid-" + id, Access = access, OwnerId = owner, State = state,
    };

    public static SyncItem Dir(string path, string id, string? parent = null, string access = "owner", long owner = 1) =>
        Base(path, id, parent, kind: "folder", access: access, owner: owner);

    public static LocalObs Local(string path = "Belgeler\\a.txt", long size = 10, long mtime = 100, string? sha = null, bool hydrated = true,
        bool pinned = false, bool dir = false, string fid = "fid-n1") =>
        new(path, dir, dir ? 0 : size, dir ? 0 : mtime, fid, sha, pinned, hydrated);

    public static RemoteNode Node(string id = "n1", string name = "a.txt", string? parent = "f1", long ver = 3, string? sha = ShaA,
        long size = 10, string access = "owner", string kind = "file", long owner = 1) => new()
    {
        Id = id, Name = name, ParentId = parent, Version = ver, Sha256 = kind == "file" ? sha : null, Size = size, Access = access,
        Kind = kind, Owner = new OwnerRef(owner, "Ayşe"),
    };

    public static RemoteObs R(RemoteNode n, string path) => new(n, path);

    public static readonly Dictionary<string, ParentInfo> Folders = new(StringComparer.OrdinalIgnoreCase)
    {
        [""] = new(ParentKind.Root, ""),
        ["Belgeler"] = new(ParentKind.Folder, "Belgeler", "f1", "owner", 1),
        ["Arşiv"] = new(ParentKind.Folder, "Arşiv", "f2", "owner", 1),
        [Shared] = new(ParentKind.VirtualShared, Shared),
        [Shared + "\\Proje"] = new(ParentKind.Folder, Shared + "\\Proje", "s1", "editor", 2),
        [Shared + "\\Proje\\Alt"] = new(ParentKind.Folder, Shared + "\\Proje\\Alt", "s1a", "editor", 2),
        [Shared + "\\Okuma"] = new(ParentKind.Folder, Shared + "\\Okuma", "s2", "viewer", 3),
        ["Yeni"] = new(ParentKind.PendingFolder, "Yeni"),
    };

    public static PlanContext Ctx(HashSet<string>? taken = null, HashSet<string>? localOnly = null, bool online = true,
        Func<string, bool>? subtreeChanged = null, Func<string, bool>? unsynced = null) => new()
    {
        MachineName = "PC",
        LocalNow = Now,
        UtcNow = DateTimeOffset.Parse("2026-12-05T11:30:00Z"),
        Online = online,
        NameTaken = p => taken?.Contains(p) ?? false,
        LocalOnlyExistsAt = p => localOnly?.Contains(p) ?? false,
        Parent = p => Folders.TryGetValue(RelPath.Parent(p), out var f) ? f : new ParentInfo(ParentKind.Missing, RelPath.Parent(p)),
        RemoteSubtreeChanged = subtreeChanged ?? (_ => false),
        HasUnsyncedDescendants = unsynced ?? (_ => false),
    };

    public static IReadOnlyList<SyncAction> Plan(SyncItem? b, LocalObs? l, RemoteObs? r, PlanContext? ctx = null) =>
        Planner.Plan(new PlanInput(b, l, r, ctx ?? Ctx()));

    public static string Conflict(string name) => ConflictName(name, "");

    public static string ConflictName(string stemExt, string n)
    {
        var dot = stemExt.LastIndexOf('.');
        var (stem, ext) = dot <= 0 ? (stemExt, "") : (stemExt[..dot], stemExt[dot..]);
        return $"{stem} (çakışan kopya PC 2026-12-05 14.30{(n.Length > 0 ? " " + n : "")}){ext}";
    }
}
