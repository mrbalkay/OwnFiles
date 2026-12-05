using Own.Core.Rules;
using Own.Core.Sync;

namespace Own.CloudFiles;

/// <summary>
/// Yerel değişiklik izleyicisi (§2.3): <see cref="FileSystemWatcher"/> (içeride ReadDirectoryChangesW, alt ağaç, 64 KB tampon).
/// Olaylar yol başına 2 sn geri tepme ile birleştirilir; tampon taşarsa tam tarama tetiklenir. <c>.own-tmp</c>, göz ardı
/// kalıpları ve motorun kendi işlemleri (<see cref="SelfOps"/>) tetik üretmez. Pin/unpin öznitelik değişimi
/// <see cref="SyncTrigger.PinChanged"/> olarak iletilir.
/// </summary>
public sealed class LocalWatcher : IDisposable
{
    public static readonly TimeSpan Debounce = TimeSpan.FromSeconds(2);

    private readonly string _root;
    private readonly Action<SyncTrigger> _post;
    private readonly Func<IgnoreRules> _ignore;
    private readonly SelfOps _self;
    private readonly FileSystemWatcher _w;
    private readonly Dictionary<string, (SyncTrigger Trigger, DateTime At)> _pending = new();
    private readonly Lock _lock = new();
    private readonly Timer _timer;

    public LocalWatcher(string root, Action<SyncTrigger> post, Func<IgnoreRules> ignore, SelfOps self)
    {
        _root = Path.GetFullPath(root).TrimEnd('\\');
        _post = post;
        _ignore = ignore;
        _self = self;
        _w = new FileSystemWatcher(_root)
        {
            IncludeSubdirectories = true,
            InternalBufferSize = 64 * 1024,
            NotifyFilter = NotifyFilters.FileName | NotifyFilters.DirectoryName | NotifyFilters.Size | NotifyFilters.LastWrite
                | NotifyFilters.Attributes | NotifyFilters.CreationTime,
        };
        _w.Created += (_, e) => Queue(e.FullPath, isDelete: false);
        _w.Changed += (_, e) => Queue(e.FullPath, isDelete: false);
        _w.Deleted += (_, e) => Queue(e.FullPath, isDelete: true);
        _w.Renamed += (_, e) => OnRenamed(e.OldFullPath, e.FullPath);
        _w.Error += (_, _) => _post(new SyncTrigger.FullScan());
        _timer = new Timer(_ => Flush(), null, TimeSpan.FromMilliseconds(500), TimeSpan.FromMilliseconds(500));
    }

    public void Start() => _w.EnableRaisingEvents = true;

    public void Stop() => _w.EnableRaisingEvents = false;

    private string? Rel(string full)
    {
        if (!full.StartsWith(_root + "\\", StringComparison.OrdinalIgnoreCase)) return null;
        var rel = full[(_root.Length + 1)..];
        return rel.Split('\\')[0] == IgnoreRules.InternalTempDir ? null : rel;
    }

    private bool Skip(string rel, bool isDir) => _self.IsSelf(rel) || _ignore().IsIgnored(rel, isDir);

    private void Queue(string full, bool isDelete)
    {
        var rel = Rel(full);
        if (rel is null) return;
        var isDir = !isDelete && Directory.Exists(full);
        if (Skip(rel, isDir)) return;
        SyncTrigger t;
        if (isDelete) t = new SyncTrigger.LocalDeleted(rel);
        else
        {
            t = new SyncTrigger.LocalChanged(rel);
            try
            {
                if (File.Exists(full) || Directory.Exists(full))
                {
                    var a = (uint)File.GetAttributes(full);
                    var pinned = (a & Native.FILE_ATTRIBUTE_PINNED) != 0;
                    var unpinned = (a & Native.FILE_ATTRIBUTE_UNPINNED) != 0;
                    var dehydrated = PlaceholderOps.IsDehydrated(a);
                    if ((pinned && dehydrated) || (pinned && isDir) || (unpinned && !dehydrated && !isDir))
                        t = new SyncTrigger.PinChanged(rel, pinned, unpinned);
                }
            }
            catch (IOException)
            {
            }
            catch (UnauthorizedAccessException)
            {
            }
        }
        lock (_lock) _pending[NameKey.OfPath(rel)] = (t, DateTime.UtcNow);
    }

    private void OnRenamed(string oldFull, string newFull)
    {
        var from = Rel(oldFull);
        var to = Rel(newFull);
        if (from is null && to is null) return;
        if (from is null)
        {
            Queue(newFull, isDelete: false); // kök dışından/geçici klasörden içeri: yeni
            return;
        }
        if (_self.IsSelf(from) || (to is not null && _self.IsSelf(to))) return;
        lock (_lock)
        {
            _pending.Remove(NameKey.OfPath(from));
            _pending["→" + NameKey.OfPath(from)] = (new SyncTrigger.LocalRenamed(from, to), DateTime.UtcNow);
        }
    }

    private void Flush()
    {
        List<SyncTrigger> ready = [];
        lock (_lock)
        {
            var cutoff = DateTime.UtcNow - Debounce;
            foreach (var (k, v) in _pending.ToList())
            {
                if (v.At > cutoff) continue;
                ready.Add(v.Trigger);
                _pending.Remove(k);
            }
        }
        foreach (var t in ready) _post(t);
    }

    public void Dispose()
    {
        _w.EnableRaisingEvents = false;
        _w.Dispose();
        _timer.Dispose();
    }
}
