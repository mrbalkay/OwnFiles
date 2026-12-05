using Own.Core.Model;
using Own.Core.Rules;

namespace Own.Core.Sync;

/// <summary>Bir paylaşım kökü (<c>GET shared-with-me</c>) ve sahibinin adı.</summary>
public sealed record SharedRoot(string NodeId, string OwnerName);

/// <summary>
/// Düğüm ağacından yerel göreli yol üretimi (§5.7). Kendi kökümdeki düğümler (<c>parent_id = null</c>) eşitleme köküne,
/// paylaşım kökleri sanal "Benimle paylaşılanlar" klasörüne yerleşir. Kökte aynı adlı gerçek klasör varsa sanal klasör
/// "Benimle paylaşılanlar (Own)" olur; aynı adlı iki paylaşım kökü "Ad (Sahip)" ile ayrılır. Yolu çözülemeyen düğüm
/// (üstü bilinmiyor/erişilemez) için <c>null</c> döner.
/// </summary>
public sealed class PathMap
{
    public const string SharedFolderName = "Benimle paylaşılanlar";
    public const string SharedFolderAltName = "Benimle paylaşılanlar (Own)";

    private readonly Dictionary<string, (string? ParentId, string Name)> _nodes = new(StringComparer.Ordinal);
    private readonly Dictionary<string, string> _sharedRootNames = new(StringComparer.Ordinal);
    private readonly Dictionary<string, string?> _memo = new(StringComparer.Ordinal);

    public PathMap(IEnumerable<(string Id, string? ParentId, string Name)> nodes, IEnumerable<SharedRoot> sharedRoots)
    {
        foreach (var (id, parent, name) in nodes) _nodes[id] = (parent, name);
        var roots = sharedRoots.Where(s => _nodes.ContainsKey(s.NodeId)).ToList();
        foreach (var s in roots) _nodes[s.NodeId] = (null, _nodes[s.NodeId].Name);

        var ownRootKeys = _nodes.Where(kv => kv.Value.ParentId is null && roots.All(r => r.NodeId != kv.Key))
            .Select(kv => NameKey.Of(kv.Value.Name)).ToHashSet();
        VirtualFolder = ownRootKeys.Contains(NameKey.Of(SharedFolderName)) ? SharedFolderAltName : SharedFolderName;

        var used = new HashSet<string>();
        foreach (var group in roots.GroupBy(r => NameKey.Of(_nodes[r.NodeId].Name)))
        {
            var many = group.Count() > 1;
            foreach (var s in group)
            {
                var name = _nodes[s.NodeId].Name;
                var display = many ? ConflictFree(name, ConflictNamer.SanitizeComputer(s.OwnerName)) : name;
                var candidate = display;
                for (var n = 2; !used.Add(NameKey.Of(candidate)); n++) candidate = ConflictFree(name, $"{s.OwnerName} {n}");
                _sharedRootNames[s.NodeId] = candidate;
            }
        }
    }

    public static PathMap From(IEnumerable<RemoteNode> nodes, IEnumerable<SharedRoot> sharedRoots) =>
        new(nodes.Select(n => (n.Id, n.ParentId, n.Name)), sharedRoots);

    /// <summary>Sanal paylaşım klasörünün kökteki adı.</summary>
    public string VirtualFolder { get; }

    public bool IsSharedRoot(string nodeId) => _sharedRootNames.ContainsKey(nodeId);

    public string? PathOf(string nodeId) => PathOf(nodeId, 0);

    private string? PathOf(string id, int depth)
    {
        if (_memo.TryGetValue(id, out var m)) return m;
        if (depth > 256 || !_nodes.TryGetValue(id, out var n)) return null;
        string? path;
        if (_sharedRootNames.TryGetValue(id, out var shared)) path = RelPath.Combine(VirtualFolder, shared);
        else if (n.ParentId is null) path = n.Name;
        else path = PathOf(n.ParentId, depth + 1) is { } parent ? RelPath.Combine(parent, n.Name) : null;
        _memo[id] = path;
        return path;
    }

    private static string ConflictFree(string name, string suffix)
    {
        var dot = name.LastIndexOf('.');
        var (stem, ext) = dot <= 0 ? (name, "") : (name[..dot], name[dot..]);
        return $"{stem} ({suffix}){ext}";
    }
}
