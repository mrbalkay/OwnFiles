using System.Text;
using Own.Core.Model;
using Own.Core.Platform;
using Own.Core.Sync;

namespace Own.Core.Tests.Fakes;

/// <summary>Klasörlü bellek içi dosya sistemi + yer tutucu işlemleri (motor testleri için; yollar <c>\</c> ayıraçlı).</summary>
public sealed class TreeFileSystem : ILocalFileSystem, IPlaceholderOps
{
    public sealed class Item
    {
        public bool IsDir;
        public byte[] Data = [];
        public long Size;
        public long Mtime = 638000000000000000;
        public bool Hydrated = true;
        public bool Placeholder;
        public bool InSync;
        public bool ReadOnly;
        public string? NodeId;
        public required string FileId;
    }

    private readonly Dictionary<string, Item> _items = new(StringComparer.OrdinalIgnoreCase);
    private int _nextFileId = 1;

    public IReadOnlyDictionary<string, Item> Items => _items;
    public bool Exists(string rel) => _items.ContainsKey(rel);
    public string Text(string rel) => Encoding.UTF8.GetString(_items[rel].Data);

    private Item New(bool dir) => new() { IsDir = dir, FileId = "f" + _nextFileId++ };

    public void WriteFile(string rel, string content, long mtime = 638100000000000000)
    {
        var data = Encoding.UTF8.GetBytes(content);
        if (!_items.TryGetValue(rel, out var it)) _items[rel] = it = New(false);
        it.Data = data;
        it.Size = data.Length;
        it.Mtime = mtime;
        it.Hydrated = true;
        it.InSync = false;
    }

    public void MakeDir(string rel)
    {
        if (!_items.ContainsKey(rel)) _items[rel] = New(true);
    }

    private static string Join(string parent, string name) => parent.Length == 0 ? name : parent + "\\" + name;
    private static bool Under(string path, string root) => path.StartsWith(root + "\\", StringComparison.OrdinalIgnoreCase);

    // ---------------------------------------------------------------- ILocalFileSystem

    public IEnumerable<LocalObs> Scan() => _items.Select(kv => Obs(kv.Key, kv.Value)).ToList();

    public LocalObs? Stat(string rel) => _items.TryGetValue(rel, out var it) ? Obs(rel, it) : null;

    private static LocalObs Obs(string rel, Item it) =>
        new(rel, it.IsDir, it.IsDir ? 0 : it.Size, it.Mtime, it.FileId, Hydrated: it.IsDir || it.Hydrated);

    public Stream OpenRead(string rel)
    {
        var it = _items[rel];
        if (!it.Hydrated) throw new IOException("yer tutucu (hidrate değil)");
        return new MemoryStream(it.Data, writable: false);
    }

    public void Move(string from, string to)
    {
        foreach (var key in _items.Keys.Where(k => k.Equals(from, StringComparison.OrdinalIgnoreCase) || Under(k, from)).ToList())
        {
            var it = _items[key];
            _items.Remove(key);
            _items[to + key[from.Length..]] = it;
        }
    }

    public void Delete(string rel, bool recursive)
    {
        foreach (var key in _items.Keys.Where(k => k.Equals(rel, StringComparison.OrdinalIgnoreCase) || recursive && Under(k, rel)).ToList())
            _items.Remove(key);
    }

    public void CreateDir(string rel) => MakeDir(rel);

    public void ReplaceFromTemp(string tempFullPath, string rel)
    {
        var data = File.ReadAllBytes(tempFullPath);
        File.Delete(tempFullPath);
        if (!_items.TryGetValue(rel, out var it)) _items[rel] = it = New(false);
        it.Data = data;
        it.Size = data.Length;
        it.Hydrated = true;
    }

    public string TempPath() => Path.Combine(Path.GetTempPath(), "own-tree-" + Guid.NewGuid().ToString("N"));

    // ---------------------------------------------------------------- IPlaceholderOps

    public List<string> Log { get; } = [];

    public void Create(string parentRel, IEnumerable<RemoteNode> nodes)
    {
        foreach (var n in nodes)
        {
            var rel = Join(parentRel, n.Name);
            Log.Add("create " + rel);
            var it = New(n.IsFolder);
            it.Placeholder = true;
            it.InSync = true;
            it.NodeId = n.Id;
            it.Size = n.Size;
            it.Hydrated = n.IsFolder;
            it.Mtime = (n.UpdatedAt ?? DateTimeOffset.UnixEpoch).UtcTicks;
            _items[rel] = it;
        }
    }

    public void Update(string rel, RemoteNode node, bool dehydrate)
    {
        Log.Add("update " + rel);
        var it = _items[rel];
        it.NodeId = node.Id;
        it.Size = node.Size;
        it.InSync = true;
        if (dehydrate)
        {
            it.Hydrated = false;
            it.Data = [];
        }
    }

    public void Convert(string rel, RemoteNode node)
    {
        Log.Add("convert " + rel);
        var it = _items[rel];
        it.Placeholder = true;
        it.NodeId = node.Id;
        it.InSync = true;
    }

    public void SetInSync(string rel, bool inSync)
    {
        if (_items.TryGetValue(rel, out var it)) it.InSync = inSync;
    }

    public void SetReadOnly(string rel, bool readOnly)
    {
        if (_items.TryGetValue(rel, out var it)) it.ReadOnly = readOnly;
    }

    public void Hydrate(string rel) => Log.Add("hydrate " + rel);

    public void Dehydrate(string rel)
    {
        Log.Add("dehydrate " + rel);
        var it = _items[rel];
        it.Hydrated = false;
        it.Data = [];
    }
}
