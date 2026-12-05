using System.Globalization;
using System.Text.Json;
using System.Threading.Channels;
using Own.Core.Api;
using Own.Core.Model;
using Own.Core.Platform;
using Own.Core.Rules;
using Own.Core.State;
using Own.Core.Transfer;

namespace Own.Core.Sync;

/// <summary>Motor ayarları (canlı okunur: ayar değişince yeniden başlatmak gerekmez).</summary>
public sealed record SyncOptions
{
    public string MachineName { get; init; } = Environment.MachineName;
    public Func<IgnoreRules> Ignore { get; init; } = () => new IgnoreRules(IgnoreRules.Defaults);
    public Func<long> UploadBytesPerSec { get; init; } = () => 0;
    public Func<long> DownloadBytesPerSec { get; init; } = () => 0;
    public TimeSpan FullScanInterval { get; init; } = TimeSpan.FromMinutes(30);
    /// <summary>Uzak tam döküm aralığı (güvenlik ağı; değişiklik akışı kaçırırsa).</summary>
    public TimeSpan FullDumpInterval { get; init; } = TimeSpan.FromHours(24);
    /// <summary>Tetikler bu süre birikir, sonra tek tur çalışır.</summary>
    public TimeSpan Coalesce { get; init; } = TimeSpan.FromSeconds(1);
    /// <summary>Eşitleme kökü var mı? (yoksa hiçbir işlem yapılmaz, §5.8)</summary>
    public Func<bool> RootExists { get; init; } = () => true;
    /// <summary>Uzun yoklama (<c>changes/wait</c>) açık mı (testlerde kapatılır).</summary>
    public bool LongPoll { get; init; } = true;
    /// <summary>Bir tetikte en çok kaç tur (sabit noktaya kadar, §5.5 e).</summary>
    public int MaxRounds { get; init; } = 5;
}

/// <summary>
/// Eşitleme motoru (§2.3, §5): tetikleri tek döngüde toplar, DB × disk × sunucuyu uzlaştırır, planı yürütür ve sabit noktaya
/// kadar yeniden planlar. Durum veritabanına yalnız bu döngü yazar. Duraklatmada tetikler birikir, devamda tek uzlaştırma;
/// hidrasyon (Cloud Files) duraklatmadan bağımsız çalışır.
/// </summary>
public sealed class SyncEngine
{
    private const string MetaSharedRoots = "shared_roots";
    private const string MetaDirty = "remote_dirty";
    private const string MetaLastDump = "last_full_dump";

    private readonly ApiClient _api;
    private readonly StateStore _store;
    private readonly ILocalFileSystem _fs;
    private readonly IPlaceholderOps _ph;
    private readonly INotifier _notifier;
    private readonly IClock _clock;
    private readonly SyncOptions _o;
    private readonly RemoteFeed _feed;
    private readonly Executor _exec;
    private readonly Channel<SyncTrigger> _triggers = Channel.CreateUnbounded<SyncTrigger>();
    private readonly SemaphoreSlim _pauseGate = new(1, 1);
    private volatile bool _paused;
    private volatile bool _online = true;
    private SyncStatus _status = SyncStatus.Initial;
    private volatile IReadOnlySet<string> _readOnlyKeys = new HashSet<string>();
    private volatile IReadOnlySet<string> _notInSyncKeys = new HashSet<string>();
    private volatile string _virtualFolder = PathMap.SharedFolderName;
    private AskMassDelete? _pendingMassDelete;
    private bool? _massDeleteAnswer;
    private readonly List<string> _pinRequests = [];
    private int _consecutiveFailures;

    public SyncEngine(ApiClient api, StateStore store, ILocalFileSystem fs, IPlaceholderOps ph, INotifier notifier, IClock clock, SyncOptions options)
    {
        _api = api;
        _store = store;
        _fs = fs;
        _ph = ph;
        _notifier = notifier;
        _clock = clock;
        _o = options;
        _feed = new RemoteFeed(api, store);
        _exec = new Executor(api, store, fs, ph, notifier, clock,
            new Throttle(options.UploadBytesPerSec, clock), new Throttle(options.DownloadBytesPerSec, clock));
        _exec.Progress += msg => SetStatus(_status with { State = EngineState.Syncing, LastError = null }, msg);
    }

    public SyncStatus Status => _status;

    /// <summary>Durum değişti (motor iş parçacığından; UI kendi iş parçacığına aktarır). İkinci değer: o anki işin açıklaması.</summary>
    public event Action<SyncStatus, string?>? StatusChanged;

    /// <summary>Toplu silme sorusu (§5.8): kullanıcı <see cref="AnswerMassDelete"/> ile yanıtlar.</summary>
    public event Action<AskMassDelete>? MassDeleteAsked;

    public bool IsPaused => _paused;

    /// <summary>Sanal "Benimle paylaşılanlar" klasörünün adı.</summary>
    public string VirtualFolder => _virtualFolder;

    public void Post(SyncTrigger t) => _triggers.Writer.TryWrite(t);

    public void Pause()
    {
        _paused = true;
        SetStatus(_status with { State = EngineState.Paused });
    }

    public void Resume()
    {
        if (!_paused) return;
        _paused = false;
        SetStatus(_status with { State = EngineState.Idle });
        Post(new SyncTrigger.FullScan());
    }

    /// <summary>Toplu silme yanıtı: <c>true</c> = sunucuda/yerelde de silinsin; <c>false</c> = geri getir.</summary>
    public void AnswerMassDelete(bool proceed)
    {
        _massDeleteAnswer = proceed;
        Post(new SyncTrigger.UserSyncNow());
    }

    /// <summary>Yol (ya da bir üstü) salt okunur ağaçta mı? (Cloud Files geri çağrılarından; iş parçacığı güvenli)</summary>
    public bool IsReadOnlyPath(string rel)
    {
        var keys = _readOnlyKeys;
        var key = NameKey.OfPath(rel);
        while (true)
        {
            if (keys.Contains(key)) return true;
            var i = key.LastIndexOf('/');
            if (i < 0) return false;
            key = key[..i];
        }
    }

    /// <summary>"Yer aç" güvenli mi (öğe eşit mi)? İş parçacığı güvenli.</summary>
    public bool CanDehydrate(string rel) => !_notInSyncKeys.Contains(NameKey.OfPath(rel));

    // ================================================================== döngü

    public async Task RunAsync(CancellationToken ct)
    {
        _exec.Recover();
        RefreshIndexes();
        SetStatus(new SyncStatus(_paused ? EngineState.Paused : EngineState.Starting));
        using var linked = CancellationTokenSource.CreateLinkedTokenSource(ct);
        var poll = _o.LongPoll ? Task.Run(() => LongPollLoopAsync(linked.Token), CancellationToken.None) : Task.CompletedTask;
        try
        {
            var full = true; // açılışta tam tarama
            var lastFull = _clock.UtcNow;
            while (!ct.IsCancellationRequested)
            {
                if (!_paused)
                {
                    var wasFull = full;
                    var outcome = await PassAsync(full, ct);
                    full = false;
                    if (outcome == PassOutcome.SignedOut) return;
                    if (wasFull && outcome == PassOutcome.Done) lastFull = _clock.UtcNow;
                }
                // Sonraki tetik ya da tam tarama zamanı
                var wait = _o.FullScanInterval - (_clock.UtcNow - lastFull);
                if (wait < TimeSpan.Zero) wait = TimeSpan.Zero;
                if (!_online) wait = TimeSpan.FromSeconds(Math.Min(wait.TotalSeconds, RetryPolicy.Next(Math.Min(_consecutiveFailures, 5), Random.Shared).TotalSeconds));
                var trigger = await NextTriggerAsync(wait, ct);
                if (trigger is null)
                {
                    full = true;
                    continue;
                }
                if (trigger is SyncTrigger.FullScan or SyncTrigger.UserSyncNow) full = true;
                // Kısa süre içinde gelenleri birleştir
                await Task.Delay(_o.Coalesce, ct);
                while (_triggers.Reader.TryRead(out var more))
                {
                    if (more is SyncTrigger.FullScan or SyncTrigger.UserSyncNow) full = true;
                    Collect(more);
                }
                Collect(trigger);
            }
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
        }
        finally
        {
            await linked.CancelAsync();
            try { await poll; } catch (OperationCanceledException) { }
        }
    }

    private void Collect(SyncTrigger t)
    {
        if (t is SyncTrigger.PinChanged { Unpinned: true } p) lock (_pinRequests) _pinRequests.Add(p.RelPath);
        if (t is SyncTrigger.StalePlaceholder s) MarkDirty([s.NodeId]);
    }

    private async Task<SyncTrigger?> NextTriggerAsync(TimeSpan wait, CancellationToken ct)
    {
        if (_triggers.Reader.TryRead(out var ready)) return ready;
        using var timeout = CancellationTokenSource.CreateLinkedTokenSource(ct);
        timeout.CancelAfter(wait);
        try
        {
            return await _triggers.Reader.ReadAsync(timeout.Token);
        }
        catch (OperationCanceledException) when (!ct.IsCancellationRequested)
        {
            return null;
        }
    }

    private async Task LongPollLoopAsync(CancellationToken ct)
    {
        var failures = 0;
        while (!ct.IsCancellationRequested)
        {
            try
            {
                if (_paused || _status.State == EngineState.SignedOut)
                {
                    await _clock.Delay(TimeSpan.FromSeconds(5), ct);
                    continue;
                }
                if (await _feed.WaitAsync(ct)) Post(new SyncTrigger.RemoteChanged());
                if (!_online) Post(new SyncTrigger.RemoteChanged()); // bağlantı geri geldi
                failures = 0;
            }
            catch (OperationCanceledException) when (ct.IsCancellationRequested)
            {
                return;
            }
            catch (ApiError e) when (e.Status == 401)
            {
                Post(new SyncTrigger.RemoteChanged()); // tur 401'i görüp oturumu kapatır
                await _clock.Delay(TimeSpan.FromSeconds(30), ct);
            }
            catch (Exception e) when (e is ServerUnreachableException or ApiError or HttpRequestException or IOException)
            {
                await _clock.Delay(RetryPolicy.Next(Math.Min(failures++, 5), Random.Shared), ct);
            }
        }
    }

    /// <summary>Testler için: tek uzlaştırma turu (döngü ve uzun yoklama olmadan).</summary>
    internal async Task<string> RunSinglePassAsync(bool full = true, CancellationToken ct = default)
    {
        RefreshIndexes();
        return (await PassAsync(full, ct)).ToString();
    }

    private enum PassOutcome
    {
        Done,
        Offline,
        SignedOut,
        Failed,
    }

    /// <summary>Bir uzlaştırma: uzak çekim → (sabit noktaya kadar) tarama + plan + yürütme → imleç.</summary>
    private async Task<PassOutcome> PassAsync(bool full, CancellationToken ct)
    {
        if (!_o.RootExists())
        {
            SetStatus(_status with { State = EngineState.RootMissing, LastError = "Eşitleme klasörü bulunamadı" });
            return PassOutcome.Failed;
        }
        SetStatus(_status with { State = EngineState.Syncing, LastError = null });
        if (_retryRequested)
        {
            _retryRequested = false;
            foreach (var e in _store.InState(SyncState.Error)) _store.Upsert(e with { RetryAt = null });
        }
        try
        {
            for (var round = 0; round < _o.MaxRounds; round++)
            {
                var remote = await PullRemoteAsync(full && round == 0, ct);
                var actions = Plan(remote.Snapshot);
                actions = ApplyMassDeleteAnswer(actions);
                var real = actions.Count(a => a is not (Notify or MarkPending or AskMassDelete));
                SetStatus(_status with { Pending = real });
                var report = await _exec.ExecuteAsync(actions, ct);
                if (report.SignedOut) return SignedOut();
                // İmleç ancak satırların planı DB'ye işlendikten sonra (başarısız düğümler "kirli" listesine alınır)
                if (report.DirtyNodeIds.Count > 0) MarkDirty(report.DirtyNodeIds);
                foreach (var id in remote.Resolved) UnmarkDirty(id, report.DirtyNodeIds);
                _feed.CommitCursor(remote.Cursor);
                if (remote.WasDump) _store.SetMeta(MetaLastDump, _clock.UtcNow.ToString("O", CultureInfo.InvariantCulture));
                if (report.MassDelete is { } m && _pendingMassDelete is null)
                {
                    _pendingMassDelete = m;
                    MassDeleteAsked?.Invoke(m);
                    _notifier.Notify(NoticeLevel.Warning, "Own",
                        m.Remote ? $"{m.Count} öğe silindi — sunucuda da çöpe atılsın mı?" : $"Sunucuda {m.Count} öğe silindi — bu bilgisayardan da kaldırılsın mı?");
                }
                if (report.Offline) return Offline();
                _online = true;
                _consecutiveFailures = 0;
                if (report.Succeeded == 0 || real == 0) break;
                full = false;
            }
            await HandleUnpinsAsync(ct);
            RefreshIndexes();
            var errors = _store.InState(SyncState.Error).Count;
            SetStatus(_status with
            {
                State = _paused ? EngineState.Paused : errors > 0 ? EngineState.Error : EngineState.Idle,
                Pending = 0,
                LastSync = _clock.UtcNow,
                LastError = errors > 0 ? $"{errors} öğe eşitlenemedi" : null,
                QuotaFull = _exec.QuotaBlockedUntil is { } q && q > _clock.UtcNow,
            });
            return PassOutcome.Done;
        }
        catch (ServerUnreachableException)
        {
            return Offline();
        }
        catch (ApiError e) when (e.Status == 401)
        {
            return SignedOut();
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception e) when (e is ApiError or IOException or HttpRequestException or UnauthorizedAccessException)
        {
            _consecutiveFailures++;
            SetStatus(_status with { State = EngineState.Error, LastError = e.Message });
            return PassOutcome.Failed;
        }
    }

    private PassOutcome Offline()
    {
        _online = false;
        _consecutiveFailures++;
        SetStatus(_status with { State = EngineState.Offline, LastError = ServerUnreachableException.UserMessage });
        return PassOutcome.Offline;
    }

    private PassOutcome SignedOut()
    {
        SetStatus(_status with { State = EngineState.SignedOut, LastError = "Oturum kapandı — yeniden giriş yapın" });
        return PassOutcome.SignedOut;
    }

    private IReadOnlyList<SyncAction> ApplyMassDeleteAnswer(IReadOnlyList<SyncAction> actions)
    {
        if (_massDeleteAnswer is not { } answer) return actions;
        var ask = actions.OfType<AskMassDelete>().FirstOrDefault();
        _massDeleteAnswer = null;
        _pendingMassDelete = null;
        if (ask is null) return actions;
        var rest = actions.Where(a => a is not AskMassDelete).ToList();
        if (answer) rest.AddRange(ask.Held);
        else if (ask.Remote)
        {
            // "Geri yükle": yerelde silinenler sunucudan yeniden yer tutucu olarak gelir
            foreach (var t in ask.Held.OfType<TrashRemote>()) rest.Add(new CreatePlaceholder(t.NodeId, t.RelPath, null));
        }
        else
        {
            // Uzakta silinenler yerelde kalır: bağ çözülür, sonraki turda yerel yeni olarak yüklenir
            foreach (var r in ask.Held.OfType<RemoveLocal>().Where(r => r.NodeId is not null)) rest.Add(new DeleteBase(r.NodeId!, r.RelPath));
        }
        return Planner.Order(rest);
    }

    // ================================================================== planlama

    private IReadOnlyList<SyncAction> Plan(RemoteSnapshot snapshot)
    {
        var bases = _store.All();
        var locals = _fs.Scan().ToList();
        var ctx = new PlanContext
        {
            MachineName = _o.MachineName,
            LocalNow = _clock.UtcNow.ToLocalTime().DateTime,
            UtcNow = _clock.UtcNow,
            Online = _online,
            Ignore = _o.Ignore(),
        };
        return Reconciler.PlanAll(bases, locals, snapshot, ctx, _virtualFolder, Hash);
    }

    private string? Hash(LocalObs l)
    {
        try
        {
            using var s = _fs.OpenRead(l.RelPath);
            return Hashing.Sha256Async(s).GetAwaiter().GetResult();
        }
        catch (Exception e) when (e is IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    private sealed record RemotePull(RemoteSnapshot Snapshot, long Cursor, bool WasDump, IReadOnlyList<string> Resolved);

    /// <summary>Uzak gözlemler: ilk eşitlemede/24 saatte bir tam döküm, yoksa <c>changes</c> + alt ağaç dökümleri + kirli düğümler.</summary>
    private async Task<RemotePull> PullRemoteAsync(bool allowDump, CancellationToken ct)
    {
        var needDump = _store.Cursor == 0 || _store.Count == 0 && _store.Meta(MetaLastDump) is null
            || allowDump && LastDumpOlderThan(_o.FullDumpInterval);
        if (needDump)
        {
            var dump = await _feed.DumpAsync(ct);
            SaveSharedRoots(dump.SharedRoots);
            var nodes = dump.Nodes.Where(n => !n.IsShortcut).ToList();
            var map = PathMap.From(nodes, dump.SharedRoots);
            _virtualFolder = map.VirtualFolder;
            var obs = nodes.ToDictionary(n => n.Id, n => new RemoteObs(n, map.PathOf(n.Id)));
            return new RemotePull(new RemoteSnapshot(obs, Complete: true), Math.Max(dump.Cursor, 1), true, Dirty());
        }

        var batch = await _feed.PullAsync(ct);
        var changed = new Dictionary<string, RemoteNode?>(StringComparer.Ordinal);
        foreach (var row in batch.Rows) changed[row.NodeId] = row.IsGone ? null : row.Node;
        foreach (var folderId in batch.SubtreeFolderIds)
            foreach (var n in await _feed.DumpSubtreeAsync(folderId, ct))
                changed[n.Id] = n;
        var dirty = Dirty();
        foreach (var id in dirty.Where(id => !changed.ContainsKey(id)))
        {
            try
            {
                var n = (await _api.GetNodeAsync(id, ct)).Node;
                changed[id] = n.IsTrashed ? null : n;
            }
            catch (ApiError e) when (e.Status is 404 or 403)
            {
                changed[id] = null;
            }
        }

        // Paylaşım kökleri: yeni paylaşım ya da üstü bilinmeyen paylaşılan düğüm → yeniden oku
        var roots = LoadSharedRoots();
        var known = _store.All().ToDictionary(b => b.NodeId);
        var needRoots = batch.Rows.Any(r => r.Op is "share" or "unshare")
            || changed.Values.Any(n => n is not null && n.Access != AccessLevels.Owner && n.ParentId is { } p
                && !known.ContainsKey(p) && !changed.ContainsKey(p) && roots.All(r => r.NodeId != n.Id));
        if (needRoots)
        {
            roots = (await _api.SharedWithMeAsync(ct)).Where(s => !s.IsTrashed).Select(s => new SharedRoot(s.Id, s.Owner?.Name ?? "")).ToList();
            SaveSharedRoots(roots);
            foreach (var s in await _api.SharedWithMeAsync(ct))
                if (!s.IsTrashed && !known.ContainsKey(s.Id) && !changed.ContainsKey(s.Id))
                {
                    changed[s.Id] = s;
                    if (s.IsFolder) foreach (var n in await _feed.DumpSubtreeAsync(s.Id, ct)) changed.TryAdd(n.Id, n);
                }
        }

        // Yol haritası: taban ağacı + değişen düğümler
        var tree = new Dictionary<string, (string Id, string? ParentId, string Name)>(StringComparer.Ordinal);
        foreach (var b in known.Values) tree[b.NodeId] = (b.NodeId, b.ParentId, b.Name);
        foreach (var (id, n) in changed)
        {
            if (n is null) tree.Remove(id);
            else tree[id] = (n.Id, n.ParentId, n.Name);
        }
        var map2 = new PathMap(tree.Values, roots);
        _virtualFolder = map2.VirtualFolder;
        var obs2 = new Dictionary<string, RemoteObs>(StringComparer.Ordinal);
        foreach (var (id, n) in changed)
        {
            if (n is not null && n.IsShortcut) continue;
            obs2[id] = n is null ? RemoteObs.Deleted : new RemoteObs(n, map2.PathOf(id));
        }
        // Üst klasörü taşınan/adı değişen öğelerin yolları da değişir: tabanı bilinen torunlara yeni yol bilgisi
        foreach (var b in known.Values)
        {
            if (obs2.ContainsKey(b.NodeId)) continue;
            var p = map2.PathOf(b.NodeId);
            if (p is null || p == b.RelPath) continue;
            obs2[b.NodeId] = new RemoteObs(ToNode(b), p);
        }
        return new RemotePull(new RemoteSnapshot(obs2, Complete: false), batch.Cursor, false, dirty);
    }

    /// <summary>Tabandaki bilgilerden düğüm (yalnız yolu değişen torunlar için; içerik aynı sayılır).</summary>
    private static RemoteNode ToNode(SyncItem b) => new()
    {
        Id = b.NodeId,
        ParentId = b.ParentId,
        Kind = b.Kind,
        Name = b.Name,
        Size = b.RemoteSize ?? 0,
        Version = b.RemoteVersion ?? 0,
        Sha256 = b.RemoteSha256,
        Access = b.Access,
        Owner = b.OwnerId is { } o ? new OwnerRef(o, "") : null,
        UpdatedAt = b.RemoteMtime is { } m && DateTimeOffset.TryParse(m, CultureInfo.InvariantCulture, DateTimeStyles.AssumeUniversal, out var t) ? t : null,
    };

    private bool LastDumpOlderThan(TimeSpan age)
    {
        var v = _store.Meta(MetaLastDump);
        return v is null || !DateTimeOffset.TryParse(v, CultureInfo.InvariantCulture, DateTimeStyles.RoundtripKind, out var at) || _clock.UtcNow - at > age;
    }

    private List<SharedRoot> LoadSharedRoots()
    {
        var json = _store.Meta(MetaSharedRoots);
        if (json is null) return [];
        try
        {
            return JsonSerializer.Deserialize(json, OwnJsonContext.Default.ListSharedRoot) ?? [];
        }
        catch (JsonException)
        {
            return [];
        }
    }

    private void SaveSharedRoots(IReadOnlyList<SharedRoot> roots) =>
        _store.SetMeta(MetaSharedRoots, JsonSerializer.Serialize(roots.ToList(), OwnJsonContext.Default.ListSharedRoot));

    private List<string> Dirty()
    {
        var json = _store.Meta(MetaDirty);
        if (json is null) return [];
        try
        {
            return JsonSerializer.Deserialize(json, OwnJsonContext.Default.ListString) ?? [];
        }
        catch (JsonException)
        {
            return [];
        }
    }

    private void MarkDirty(IEnumerable<string> ids)
    {
        var set = Dirty().ToHashSet();
        set.UnionWith(ids);
        _store.SetMeta(MetaDirty, JsonSerializer.Serialize(set.Take(1000).ToList(), OwnJsonContext.Default.ListString));
    }

    private void UnmarkDirty(string id, IReadOnlyList<string> stillDirty)
    {
        if (stillDirty.Contains(id)) return;
        var list = Dirty();
        if (list.Remove(id)) _store.SetMeta(MetaDirty, list.Count == 0 ? null : JsonSerializer.Serialize(list, OwnJsonContext.Default.ListString));
    }

    // ================================================================== "Yer aç"

    private async Task HandleUnpinsAsync(CancellationToken ct)
    {
        List<string> paths;
        lock (_pinRequests)
        {
            paths = [.. _pinRequests];
            _pinRequests.Clear();
        }
        foreach (var rel in paths.Distinct())
        {
            var b = _store.ByPath(rel);
            var l = _fs.Stat(rel);
            if (b is null || l is null || b.IsFolder || !l.Hydrated) continue;
            if (b.State is not (SyncState.Synced or SyncState.Placeholder) || l.Size != b.LocalSize || l.MtimeUtcTicks != b.LocalMtime)
                continue; // eşit değil: önce yükleme (§4.5)
            try
            {
                await Task.Run(() => _ph.Dehydrate(rel), ct);
                if (_fs.Stat(rel) is { } after)
                    _store.Upsert(b with { State = SyncState.Placeholder, LocalSize = after.Size, LocalMtime = after.MtimeUtcTicks });
            }
            catch (IOException)
            {
                // dosya açık: sonraki tetikte
            }
        }
    }

    // ================================================================== durum

    private void RefreshIndexes()
    {
        _activity = _store.RecentActivity();
        _errors = _store.InState(SyncState.Error, SyncState.ReadonlyBlocked);
        var items = _store.All();
        _readOnlyKeys = items.Where(i => i.IsReadOnly).Select(i => i.PathKey).ToHashSet();
        _notInSyncKeys = items.Where(i => i.State is not (SyncState.Synced or SyncState.Placeholder)).Select(i => i.PathKey).ToHashSet();
    }

    private void SetStatus(SyncStatus s, string? detail = null)
    {
        _status = s;
        try
        {
            StatusChanged?.Invoke(s, detail);
        }
        catch (Exception)
        {
            // UI hatası motoru durdurmasın
        }
    }

    private volatile IReadOnlyList<Activity> _activity = [];
    private volatile IReadOnlyList<SyncItem> _errors = [];

    /// <summary>Durum penceresi için son etkinlikler (her turdan sonra yenilenen anlık görüntü; iş parçacığı güvenli).</summary>
    public IReadOnlyList<Activity> RecentActivity => _activity;

    /// <summary>Hatalı/engellenmiş öğeler (anlık görüntü).</summary>
    public IReadOnlyList<SyncItem> Errors => _errors;

    /// <summary>Hatalı öğeleri hemen yeniden denemek için geri çekilmeyi sıfırlar ("Yeniden dene").</summary>
    public void RetryErrors()
    {
        _retryRequested = true;
        Post(new SyncTrigger.UserSyncNow());
    }

    private volatile bool _retryRequested;
}
