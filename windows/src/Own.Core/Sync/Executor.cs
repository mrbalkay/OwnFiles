using System.Globalization;
using System.Text.Json;
using Microsoft.Data.Sqlite;
using Own.Core.Api;
using Own.Core.Model;
using Own.Core.Platform;
using Own.Core.Rules;
using Own.Core.State;
using Own.Core.Transfer;

namespace Own.Core.Sync;

/// <summary>Bir yürütme turunun sonucu.</summary>
public sealed record ExecutionReport(int Succeeded, int Failed, bool Offline, bool SignedOut, bool QuotaFull,
    IReadOnlyList<string> DirtyNodeIds, AskMassDelete? MassDelete);

/// <summary>Motorun oturum kapandı (401) hatası.</summary>
public sealed class SignedOutException(ApiError inner) : Exception("Oturum kapandı — yeniden giriş yapın", inner);

/// <summary>
/// Planlayıcının işlemlerini sırayla yürütür (tasarım §5.5, §6). Kurallar:
/// <list type="bullet">
/// <item>Başarılı işlem kendi taban satırını yazar; <see cref="TrashRemote"/>/<see cref="RemoveLocal"/> satırları ancak işlem
/// başarıyla bitince silinir.</item>
/// <item>Bir işlem başarısız olursa aynı düğüm ve aynı yol (ve altı) için sonraki işlemler atlanır; öğe sonraki turda
/// yeniden planlanır (geçici hatada <c>retry_at</c> geri çekilmesiyle).</item>
/// <item>Sunucuya ulaşılamazsa tur durur (çevrimdışı); 401'de motor durur, yerel dosyalara dokunulmaz.</item>
/// <item>Kalıcı silme yoktur: uzak silme yalnız <c>nodes/trash</c>.</item>
/// </list>
/// Yalnız motor döngüsünden çağrılır (durum veritabanının tek yazarı).
/// </summary>
public sealed class Executor
{
    public const string MsgQuota = "Depolama alanı dolu — yüklemeler durduruldu";

    private readonly ApiClient _api;
    private readonly StateStore _store;
    private readonly ILocalFileSystem _fs;
    private readonly IPlaceholderOps _ph;
    private readonly INotifier _notifier;
    private readonly IClock _clock;
    private readonly Journal _journal;
    private readonly Uploader _uploader;
    private readonly Downloader _downloader;
    private readonly Random _rnd;
    private readonly Dictionary<string, long> _uploadOps = new(StringComparer.Ordinal); // yol anahtarı → günlük kaydı
    private readonly Dictionary<string, (long Op, string Temp)> _downloadOps = new(StringComparer.Ordinal); // düğüm → günlük + geçici dosya
    private readonly Dictionary<string, DateTimeOffset> _noticeSeen = new(StringComparer.Ordinal);

    public Executor(ApiClient api, StateStore store, ILocalFileSystem fs, IPlaceholderOps ph, INotifier notifier, IClock clock,
        Throttle? upload = null, Throttle? download = null, Random? rnd = null)
    {
        _api = api;
        _store = store;
        _fs = fs;
        _ph = ph;
        _notifier = notifier;
        _clock = clock;
        _journal = new Journal(store, () => clock.UtcNow);
        _uploader = new Uploader(api, fs, _journal, upload);
        _downloader = new Downloader(api, download);
        _rnd = rnd ?? new Random();
    }

    /// <summary>Yüklemeler 413 sonrası bu zamana kadar durur.</summary>
    public DateTimeOffset? QuotaBlockedUntil { get; private set; }

    /// <summary>Etkinlik/ilerleme bildirimi (işlem başladı: açıklama).</summary>
    public event Action<string>? Progress;

    // ================================================================== çökme sonrası

    /// <summary>Açılışta bitmemiş günlük kayıtları (§5.8): yükleme kimliği saklanır, indirme geçici dosyası silinir.</summary>
    public void Recover()
    {
        foreach (var step in Recovery.Plan(_journal.Unfinished()))
        {
            switch (step)
            {
                case RecoveryStep.ResumeUpload u:
                    _uploadOps[NameKey.OfPath(u.RelPath)] = u.OpId;
                    break;
                case RecoveryStep.DiscardTemp d:
                    try { if (File.Exists(d.TempPath)) File.Delete(d.TempPath); } catch (IOException) { }
                    _journal.Done(d.OpId);
                    break;
                default:
                    _journal.Done(step.OpId);
                    break;
            }
        }
    }

    // ================================================================== yürütme

    public async Task<ExecutionReport> ExecuteAsync(IReadOnlyList<SyncAction> actions, CancellationToken ct)
    {
        var failedNodes = new HashSet<string>(StringComparer.Ordinal);
        var failedPaths = new List<string>();
        var dirty = new List<string>();
        var patchedVersion = new Dictionary<string, long>(StringComparer.Ordinal);
        int ok = 0, failed = 0;
        var offline = false;
        var quota = false;
        AskMassDelete? mass = null;

        foreach (var action in actions)
        {
            ct.ThrowIfCancellationRequested();
            if (Skipped(action, failedNodes, failedPaths)) continue;
            if (action is AskMassDelete m)
            {
                mass = m;
                continue;
            }
            if (action is Upload && QuotaBlockedUntil is { } qb && qb > _clock.UtcNow)
            {
                quota = true;
                continue;
            }
            try
            {
                await RunAsync(action, patchedVersion, ct);
                ok++;
            }
            catch (OperationCanceledException) when (ct.IsCancellationRequested)
            {
                throw;
            }
            catch (ServerUnreachableException)
            {
                offline = true;
                break;
            }
            catch (ApiError e) when (e.Status == 401)
            {
                return new ExecutionReport(ok, failed + 1, offline, true, quota, dirty, mass);
            }
            catch (Exception e)
            {
                failed++;
                if (NodeOf(action) is { } nid)
                {
                    failedNodes.Add(nid);
                    if (e is ApiError { Status: 409 or 404 } || e is RemoteVersionChangedException) dirty.Add(nid);
                }
                failedPaths.Add(action.RelPath);
                if (action is PatchRemote p) failedPaths.Add(p.FromPath);
                if (e is ApiError { Status: 413 })
                {
                    quota = true;
                    QuotaBlockedUntil = _clock.UtcNow.AddMinutes(30);
                    NotifyOnce("quota", NoticeLevel.Error, "Own", MsgQuota);
                }
                RecordFailure(action, e);
            }
        }
        return new ExecutionReport(ok, failed, offline, false, quota, dirty, mass);
    }

    private static string? NodeOf(SyncAction a) => a switch
    {
        Upload u => u.TargetNodeId,
        PatchRemote p => p.NodeId,
        TrashRemote t => t.NodeId,
        CreatePlaceholder c => c.NodeId,
        UpdatePlaceholder u => u.Node.Id,
        Download d => d.Node.Id,
        HydrateLocal h => h.NodeId,
        MoveLocal m => m.NodeId,
        RemoveLocal r => r.NodeId,
        RenameLocalForConflict r => r.NodeId,
        BindExisting b => b.Node.Id,
        UpdateBase u => u.NodeId,
        DeleteBase d => d.NodeId,
        _ => null,
    };

    private static bool Skipped(SyncAction a, HashSet<string> nodes, List<string> paths)
    {
        if (NodeOf(a) is { } n && nodes.Contains(n)) return true;
        if (a is Notify or AskMassDelete) return false;
        foreach (var p in paths)
            if (RelPath.SameKey(a.RelPath, p) || RelPath.IsUnder(a.RelPath, p) || (RelPath.IsUnder(p, a.RelPath) && a is TrashRemote or RemoveLocal))
                return true;
        return false;
    }

    private async Task RunAsync(SyncAction action, Dictionary<string, long> patched, CancellationToken ct)
    {
        switch (action)
        {
            case CreateRemoteFolder f: await CreateRemoteFolderAsync(f, ct); break;
            case Upload u: await UploadAsync(u, patched, ct); break;
            case PatchRemote p: await PatchAsync(p, patched, ct); break;
            case TrashRemote t: await TrashAsync(t, ct); break;
            case CreatePlaceholder c: await CreatePlaceholderAsync(c, ct); break;
            case UpdatePlaceholder u: UpdatePlaceholderLocal(u); break;
            case Download d: await DownloadAsync(d, ct); break;
            case HydrateLocal h: await HydrateAsync(h, ct); break;
            case MoveLocal m: DoMoveLocal(m); break;
            case RemoveLocal r: DoRemoveLocal(r); break;
            case RenameLocalForConflict r: RenameForConflict(r); break;
            case BindExisting b: Bind(b); break;
            case UpdateBase u: UpdateBaseRow(u); break;
            case DeleteBase d: _store.Delete(d.NodeId); break;
            case SetReadOnlyAttr s: _ph.SetReadOnly(s.RelPath, s.ReadOnly); break;
            case MarkReadonlyBlocked m: MarkState(m.NodeId, m.RelPath, SyncState.ReadonlyBlocked, m.Message, notify: true); break;
            case MarkError m: MarkState(m.NodeId, m.RelPath, SyncState.Error, m.Message, notify: true); break;
            case MarkPending m: MarkState(m.NodeId, m.RelPath, m.State, null, notify: false); break;
            case Notify n: Announce(n); break;
            default: throw new NotSupportedException(action.GetType().Name);
        }
    }

    // ------------------------------------------------------------------ uzak

    private string? ResolveFolderId(string? given, string parentRel)
    {
        if (given is not null || parentRel.Length == 0) return given;
        var folder = _store.ByPath(parentRel);
        if (folder is null || !folder.IsFolder) throw new DirectoryNotFoundException("Üst klasör henüz sunucuda yok: " + parentRel);
        return folder.NodeId;
    }

    private async Task CreateRemoteFolderAsync(CreateRemoteFolder f, CancellationToken ct)
    {
        var pid = ResolveFolderId(f.ParentId, f.ParentRelPath);
        var name = NameRules.Normalize(RelPath.Name(f.RelPath));
        RemoteNode node;
        try
        {
            node = await _api.CreateFolderAsync(pid, name, ct);
        }
        catch (ApiError e) when (e.Is(409, "name_exists") && e.ConflictNode is { IsFolder: true } existing)
        {
            node = existing; // aynı adlı uzak klasörle birleştir (satır 6)
        }
        _ph.Convert(f.RelPath, node);
        WriteBase(node, f.RelPath, SyncState.Synced, _fs.Stat(f.RelPath));
        _store.AddActivity(_clock.UtcNow, ActivityKinds.Uploaded, f.RelPath, "Klasör oluşturuldu");
    }

    private async Task UploadAsync(Upload u, Dictionary<string, long> patched, CancellationToken ct)
    {
        var pid = u.TargetNodeId is null ? ResolveFolderId(u.ParentId, u.ParentRelPath) : u.ParentId;
        var ifVersion = u.TargetNodeId is not null && patched.TryGetValue(u.TargetNodeId, out var pv) ? pv : u.IfVersion;
        var key = NameKey.OfPath(u.RelPath);
        if (!_uploadOps.TryGetValue(key, out var opId))
        {
            opId = _journal.Plan(OpKind.Upload, u.TargetNodeId, u.RelPath);
            _uploadOps[key] = opId;
        }
        _journal.Running(opId);
        Progress?.Invoke("Yükleniyor: " + u.RelPath);
        if (u.TargetNodeId is not null) TrySetInSync(u.RelPath, false);
        UploadOutcome outcome;
        try
        {
            outcome = await _uploader.UploadAsync(new UploadRequest(u.RelPath, NameRules.Normalize(RelPath.Name(u.RelPath)), pid,
                u.TargetNodeId, ifVersion, u.OnConflict, opId), null, ct);
        }
        catch (Exception e) when (!RetryPolicy.IsTransient(e) || e is FileChangedDuringUploadException or FileNotFoundException)
        {
            _journal.Done(opId); // kalıcı hata ya da dosya değişti: kayıt kapanır, öğe yeniden planlanır
            _uploadOps.Remove(key);
            throw;
        }
        _journal.Done(opId);
        _uploadOps.Remove(key);

        var rel = u.RelPath;
        if (outcome.Status == "conflict_copy")
        {
            // Sunucu kopyayı oluşturdu (§5.6): yerel dosya kopyanın adına taşınır, özgün adın uzak sürümü sonraki turda iner.
            var copyRel = RelPath.Combine(RelPath.Parent(rel), outcome.Node.Name);
            if (!RelPath.SameKey(copyRel, rel))
            {
                _fs.Move(rel, copyRel);
                if (u.TargetNodeId is not null && _store.ByNode(u.TargetNodeId) is { } orig)
                    _store.Upsert(orig with { LocalFileId = null });
                rel = copyRel;
            }
            Announce(new Notify(NotifyKind.Conflict, rel, $"Çakışma: {RelPath.Name(u.RelPath)} — iki sürüm de saklandı"));
        }
        _ph.Convert(rel, outcome.Node);
        var stat = _fs.Stat(rel);
        WriteBase(outcome.Node, rel, SyncState.Synced,
            stat is null ? null : stat with { Size = outcome.Size, MtimeUtcTicks = outcome.MtimeUtcTicks, Sha256 = outcome.Sha256 });
        if (outcome.Status != "unchanged")
            _store.AddActivity(_clock.UtcNow, ActivityKinds.Uploaded, rel, u.TargetNodeId is null ? null : "Yeni sürüm");
    }

    private async Task PatchAsync(PatchRemote p, Dictionary<string, long> patched, CancellationToken ct)
    {
        var pid = p.Move ? ResolveFolderId(p.NewParentId, p.NewParentRelPath) : null;
        var node = await _api.PatchNodeAsync(p.NodeId, p.NewName, p.Move, pid, p.IfVersion, ct);
        patched[p.NodeId] = node.Version;
        _store.InTransaction(() =>
        {
            var old = _store.ByNode(p.NodeId);
            MoveDescendants(p.FromPath, p.RelPath);
            var stat = _fs.Stat(p.RelPath);
            _store.Upsert(Base(node, p.RelPath, SyncState.Synced, stat, old));
        });
        _store.AddActivity(_clock.UtcNow, ActivityKinds.Moved, p.RelPath, p.FromPath);
    }

    private async Task TrashAsync(TrashRemote t, CancellationToken ct)
    {
        var res = await _api.TrashAsync([t.NodeId], ct);
        var fail = res.Failed?.FirstOrDefault(f => f.Id == t.NodeId);
        if (fail is not null && fail.Code is not ("not_found" or "already_trashed"))
            throw new ApiError(409, fail.Code, "Çöpe atılamadı: " + t.RelPath);
        _store.InTransaction(() =>
        {
            foreach (var d in _store.Descendants(t.RelPath)) _store.Delete(d.NodeId);
            _store.Delete(t.NodeId);
        });
        _store.AddActivity(_clock.UtcNow, ActivityKinds.Trashed, t.RelPath, "Sunucu çöp kutusunda 30 gün saklanır");
    }

    // ------------------------------------------------------------------ yerel

    private async Task CreatePlaceholderAsync(CreatePlaceholder c, CancellationToken ct)
    {
        var node = c.Node ?? (await _api.GetNodeAsync(c.NodeId, ct)).Node;
        if (node.IsTrashed) throw new ApiError(404, "not_found", "Düğüm çöpte");
        var existing = _fs.Stat(c.RelPath);
        if (existing is null)
            _ph.Create(RelPath.Parent(c.RelPath), [node with { Name = RelPath.Name(c.RelPath) }]);
        else if (existing.IsDir != node.IsFolder)
            throw new IOException("Hedef yolda farklı türde yerel öğe var: " + c.RelPath);
        else if (!existing.IsDir)
            throw new IOException("Hedef yolda yerel dosya var: " + c.RelPath); // planlayıcı bunu önler; veri ezilmez
        var stat = _fs.Stat(c.RelPath);
        WriteBase(node, c.RelPath, node.IsFolder ? SyncState.Synced : SyncState.Placeholder, stat);
    }

    private void UpdatePlaceholderLocal(UpdatePlaceholder u)
    {
        var before = _store.ByNode(u.Node.Id);
        var now = _fs.Stat(u.RelPath) ?? throw new FileNotFoundException(u.RelPath);
        if (before is not null && now.Hydrated && (now.Size != before.LocalSize || now.MtimeUtcTicks != before.LocalMtime))
            throw new IOException("Yerel dosya bu arada değişti: " + u.RelPath); // sonraki turda satır 4
        _ph.Update(u.RelPath, u.Node, dehydrate: true);
        WriteBase(u.Node, u.RelPath, SyncState.Placeholder, _fs.Stat(u.RelPath));
    }

    private async Task DownloadAsync(Download d, CancellationToken ct)
    {
        var n = d.Node;
        if (!_downloadOps.TryGetValue(n.Id, out var op))
        {
            var temp = _fs.TempPath();
            op = (_journal.Plan(OpKind.Download, n.Id, d.RelPath, JsonSerializer.Serialize(new Dictionary<string, string> { ["temp"] = temp })), temp);
            _downloadOps[n.Id] = op;
        }
        _journal.Running(op.Op);
        Progress?.Invoke("İndiriliyor: " + d.RelPath);
        DownloadOutcome result;
        try
        {
            result = await _downloader.DownloadAsync(n, op.Temp, null, ct);
        }
        catch (Exception e) when (e is ChecksumMismatchException or RemoteVersionChangedException || !RetryPolicy.IsTransient(e))
        {
            Forget(n.Id);
            throw;
        }

        // Yerel dosya bu arada değiştiyse uygulanmaz (satır 4'e döner).
        var before = _store.ByNode(n.Id);
        var now = _fs.Stat(d.RelPath);
        if (now is not null && before is not null && now.Hydrated && (now.Size != before.LocalSize || now.MtimeUtcTicks != before.LocalMtime))
        {
            Forget(n.Id);
            throw new IOException("Yerel dosya bu arada değişti: " + d.RelPath);
        }
        if (n.UpdatedAt is { } at)
        {
            try { File.SetLastWriteTimeUtc(result.TempPath, at.UtcDateTime); } catch (IOException) { }
        }
        _fs.ReplaceFromTemp(result.TempPath, d.RelPath); // kilitliyse IOException → geri çekilmeyle yeniden
        _journal.Done(op.Op);
        _downloadOps.Remove(n.Id);
        _ph.Convert(d.RelPath, n);
        if (!n.CanEdit) _ph.SetReadOnly(d.RelPath, true);
        WriteBase(n, d.RelPath, SyncState.Synced, _fs.Stat(d.RelPath) is { } s ? s with { Sha256 = result.Sha256 } : null);
        _store.AddActivity(_clock.UtcNow, ActivityKinds.Downloaded, d.RelPath);
    }

    private void Forget(string nodeId)
    {
        if (!_downloadOps.Remove(nodeId, out var op)) return;
        try { if (File.Exists(op.Temp)) File.Delete(op.Temp); } catch (IOException) { }
        _journal.Done(op.Op);
    }

    private async Task HydrateAsync(HydrateLocal h, CancellationToken ct)
    {
        Progress?.Invoke("İndiriliyor: " + h.RelPath);
        await Task.Run(() => _ph.Hydrate(h.RelPath), ct);
        if (_store.ByNode(h.NodeId) is { } b && _fs.Stat(h.RelPath) is { } s)
            _store.Upsert(b with { LocalSize = s.Size, LocalMtime = s.MtimeUtcTicks, LocalFileId = s.FileId ?? b.LocalFileId, State = SyncState.Synced, Error = null, Attempts = 0, RetryAt = null });
    }

    private void DoMoveLocal(MoveLocal m)
    {
        _fs.Move(m.FromPath, m.RelPath);
        if (m.NodeId is null || _store.ByNode(m.NodeId) is not { } b) return;
        _store.InTransaction(() =>
        {
            MoveDescendants(b.RelPath, m.RelPath);
            _store.Upsert(b with { RelPath = m.RelPath });
        });
        _store.AddActivity(_clock.UtcNow, ActivityKinds.Moved, m.RelPath, m.FromPath);
    }

    /// <summary>Klasörün alt öğelerinin taban yollarını yeni öneke taşır.</summary>
    private void MoveDescendants(string from, string to)
    {
        if (RelPath.SameKey(from, to) && from == to) return;
        foreach (var d in _store.Descendants(from).OrderBy(d => RelPath.Depth(d.RelPath)))
        {
            var suffix = d.RelPath[(from.Length + 1)..];
            _store.Upsert(d with { RelPath = RelPath.Combine(to, suffix) });
        }
    }

    private void DoRemoveLocal(RemoveLocal r)
    {
        var now = _fs.Stat(r.RelPath);
        if (now is not null)
        {
            // Son güvenlik ağı: tabanı olmayan ya da tabandan farklı yerel içerik varsa silinmez.
            if (r.IsDir) EnsureSafeToRemoveTree(r.RelPath);
            else if (r.NodeId is not null && _store.ByNode(r.NodeId) is { } b && now.Hydrated
                     && (now.Size != b.LocalSize || now.MtimeUtcTicks != b.LocalMtime))
                throw new IOException("Yerel dosya değişmiş; silinmedi: " + r.RelPath);
            _fs.Delete(r.RelPath, r.IsDir);
        }
        _store.InTransaction(() =>
        {
            foreach (var d in _store.Descendants(r.RelPath)) _store.Delete(d.NodeId);
            if (r.NodeId is not null) _store.Delete(r.NodeId);
        });
        _store.AddActivity(_clock.UtcNow, ActivityKinds.Removed, r.RelPath, "Sunucuda silindi");
    }

    private void EnsureSafeToRemoveTree(string rel)
    {
        var bases = _store.Descendants(rel).ToDictionary(b => b.PathKey);
        foreach (var l in _fs.Scan())
        {
            if (!RelPath.IsUnder(l.RelPath, rel)) continue;
            if (!bases.TryGetValue(NameKey.OfPath(l.RelPath), out var b))
                throw new IOException("Klasörde eşitlenmemiş öğe var; silinmedi: " + l.RelPath);
            if (!l.IsDir && l.Hydrated && (l.Size != b.LocalSize || l.MtimeUtcTicks != b.LocalMtime))
                throw new IOException("Klasörde değişmiş dosya var; silinmedi: " + l.RelPath);
        }
    }

    private void RenameForConflict(RenameLocalForConflict r)
    {
        _fs.Move(r.FromPath, r.RelPath);
        // Taşınan yerel dosya artık bu düğüme ait değil: FileId bağı çözülür (aksi halde "taşıma" sanılırdı).
        if (r.NodeId is not null && _store.ByNode(r.NodeId) is { } b) _store.Upsert(b with { LocalFileId = null });
        _store.AddActivity(_clock.UtcNow, ActivityKinds.Conflict, r.RelPath, "Yerel kopya: " + RelPath.Name(r.FromPath));
    }

    private void Bind(BindExisting b)
    {
        _ph.Convert(b.RelPath, b.Node);
        var stat = _fs.Stat(b.RelPath);
        WriteBase(b.Node, b.RelPath, SyncState.Synced, stat is null || b.Node.IsFolder ? stat : stat with { Sha256 = b.Node.Sha256 });
    }

    private void UpdateBaseRow(UpdateBase u)
    {
        var old = _store.ByNode(u.NodeId);
        var stat = _fs.Stat(u.RelPath);
        if (u.Node is null && old is null) return;
        if (old is not null && !RelPath.SameKey(old.RelPath, u.RelPath) && old.IsFolder)
            _store.InTransaction(() => MoveDescendants(old.RelPath, u.RelPath));
        var row = u.Node is not null
            ? Base(u.Node, u.RelPath, StateFor(u.Node, stat), stat, old)
            : old! with
            {
                RelPath = u.RelPath,
                LocalSize = stat?.Size ?? old.LocalSize,
                LocalMtime = stat?.MtimeUtcTicks ?? old.LocalMtime,
                LocalFileId = stat?.FileId ?? old.LocalFileId,
                State = stat is { Hydrated: false } ? SyncState.Placeholder : SyncState.Synced,
                Error = null,
                Attempts = 0,
                RetryAt = null,
            };
        _store.Upsert(row);
        TrySetInSync(u.RelPath, true);
    }

    private static SyncState StateFor(RemoteNode n, LocalObs? stat) =>
        !n.IsFolder && stat is { Hydrated: false } ? SyncState.Placeholder : SyncState.Synced;

    private void MarkState(string? nodeId, string rel, SyncState state, string? message, bool notify)
    {
        if (nodeId is not null && _store.ByNode(nodeId) is { } b)
        {
            var changed = b.State != state || b.Error != message;
            var attempts = state == SyncState.Error ? b.Attempts + 1 : b.Attempts;
            _store.Upsert(b with
            {
                State = state,
                Error = message,
                Attempts = attempts,
                RetryAt = state == SyncState.Error ? _clock.UtcNow + RetryPolicy.Next(b.Attempts, _rnd) : null,
            });
            if (state is SyncState.Error or SyncState.ReadonlyBlocked) TrySetInSync(rel, false);
            if (!changed) return;
        }
        if (notify && message is not null)
        {
            if (NotifyOnce(state + "|" + NameKey.OfPath(rel), state == SyncState.Error ? NoticeLevel.Error : NoticeLevel.Warning,
                    RelPath.Name(rel), message))
                _store.AddActivity(_clock.UtcNow, ActivityKinds.Error, rel, message);
        }
    }

    private void Announce(Notify n)
    {
        var level = n.Kind switch
        {
            NotifyKind.Conflict => NoticeLevel.Warning,
            NotifyKind.Error => NoticeLevel.Error,
            NotifyKind.ReadOnly => NoticeLevel.Warning,
            _ => NoticeLevel.Info,
        };
        if (!NotifyOnce(n.Kind + "|" + NameKey.OfPath(n.RelPath) + "|" + n.Message, level, "Own", n.Message)) return;
        var kind = n.Kind == NotifyKind.Conflict ? ActivityKinds.Conflict : n.Kind == NotifyKind.Error ? ActivityKinds.Error : ActivityKinds.Uploaded;
        if (n.Kind is NotifyKind.Conflict or NotifyKind.Error or NotifyKind.ReadOnly)
            _store.AddActivity(_clock.UtcNow, n.Kind == NotifyKind.ReadOnly ? ActivityKinds.Error : kind, n.RelPath, n.Message);
    }

    /// <summary>Aynı bildirim bir saat içinde bir kez.</summary>
    private bool NotifyOnce(string key, NoticeLevel level, string title, string message)
    {
        var now = _clock.UtcNow;
        if (_noticeSeen.TryGetValue(key, out var at) && now - at < TimeSpan.FromHours(1)) return false;
        _noticeSeen[key] = now;
        _notifier.Notify(level, title, message);
        return true;
    }

    private void RecordFailure(SyncAction action, Exception e)
    {
        var message = e switch
        {
            ApiError a when a.Is(422, "validation_failed") => "Geçersiz ad: " + a.Message,
            ApiError { Status: 403 } => "Bu paylaşımda düzenleme yetkiniz yok",
            ApiError { Status: 413 } => MsgQuota,
            ApiError a => a.Message,
            DirectoryNotFoundException => null, // üst klasör sonraki turda
            FileChangedDuringUploadException => null,
            IOException io => io.Message,
            SqliteException => null, // yol çakışması: sonraki turda yeniden planlanır
            _ => e.Message,
        };
        var nodeId = NodeOf(action);
        if (nodeId is null || _store.ByNode(nodeId) is not { } b) return;
        var state = e is ApiError { Status: 403 } ? SyncState.ReadonlyBlocked : SyncState.Error;
        _store.Upsert(b with
        {
            State = message is null ? b.State : state,
            Error = message ?? b.Error,
            Attempts = b.Attempts + 1,
            RetryAt = _clock.UtcNow + RetryPolicy.DelayFor(e, b.Attempts, _rnd),
        });
        if (message is not null && !RetryPolicy.IsTransient(e))
            NotifyOnce("err|" + NameKey.OfPath(action.RelPath), NoticeLevel.Error, RelPath.Name(action.RelPath), message);
        else if (message is not null && b.Attempts + 1 >= 3)
            NotifyOnce("err|" + NameKey.OfPath(action.RelPath), NoticeLevel.Warning, RelPath.Name(action.RelPath), message);
    }

    private void TrySetInSync(string rel, bool inSync)
    {
        try
        {
            _ph.SetInSync(rel, inSync);
        }
        catch (Exception e) when (e is IOException or UnauthorizedAccessException)
        {
        }
    }

    // ------------------------------------------------------------------ taban satırı

    private void WriteBase(RemoteNode node, string rel, SyncState state, LocalObs? stat) =>
        _store.Upsert(Base(node, rel, state, stat, _store.ByNode(node.Id)));

    private static SyncItem Base(RemoteNode node, string rel, SyncState state, LocalObs? stat, SyncItem? old) => new()
    {
        NodeId = node.Id,
        ParentId = node.ParentId,
        Kind = node.Kind,
        Name = node.Name,
        RelPath = rel,
        RemoteVersion = node.Version,
        RemoteSha256 = node.Sha256 ?? (stat?.Sha256) ?? old?.RemoteSha256,
        RemoteSize = node.IsFile ? node.Size : null,
        RemoteMtime = node.UpdatedAt?.UtcDateTime.ToString("yyyy-MM-dd'T'HH:mm:ss'Z'", CultureInfo.InvariantCulture),
        LocalFileId = stat?.FileId ?? old?.LocalFileId,
        LocalSize = stat?.Size ?? old?.LocalSize,
        LocalMtime = stat?.MtimeUtcTicks ?? old?.LocalMtime,
        Access = node.Access,
        OwnerId = node.Owner?.Id ?? old?.OwnerId,
        State = state,
        Error = null,
        RetryAt = null,
        Attempts = 0,
    };
}
