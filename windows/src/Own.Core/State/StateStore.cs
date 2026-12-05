using System.Globalization;
using Microsoft.Data.Sqlite;
using Own.Core.Model;
using Own.Core.Rules;

namespace Own.Core.State;

/// <summary>
/// Yerel durum veritabanı (SQLite, WAL, <c>synchronous=FULL</c>). Tek yazar: eşitleme motoru döngüsü.
/// Dosya: <c>%LOCALAPPDATA%\Own\&lt;hesap&gt;\state.db</c>.
/// </summary>
public sealed class StateStore : IDisposable
{
    public const int SchemaVersion = 1;
    public const int ActivityLimit = 200;

    private readonly SqliteConnection _db;
    private SqliteTransaction? _tx;

    private StateStore(SqliteConnection db) => _db = db;

    public static StateStore Open(string path)
    {
        var cs = new SqliteConnectionStringBuilder { DataSource = path, Mode = SqliteOpenMode.ReadWriteCreate, Pooling = false }.ToString();
        var db = new SqliteConnection(cs);
        db.Open();
        var s = new StateStore(db);
        s.Exec("PRAGMA journal_mode=WAL;");
        s.Exec("PRAGMA synchronous=FULL;");
        s.Exec("PRAGMA foreign_keys=ON;");
        s.Exec("PRAGMA busy_timeout=5000;");
        s.Migrate();
        return s;
    }

    private void Migrate()
    {
        using var stream = typeof(StateStore).Assembly.GetManifestResourceStream("Own.Core.State.Schema.sql")
            ?? throw new InvalidOperationException("Schema.sql gömülü kaynak bulunamadı");
        using var reader = new StreamReader(stream);
        var sql = reader.ReadToEnd();
        InTransaction(() =>
        {
            Exec(sql);
            var v = Meta("schema");
            if (v is null) SetMeta("schema", SchemaVersion.ToString(CultureInfo.InvariantCulture));
            else if (int.Parse(v, CultureInfo.InvariantCulture) > SchemaVersion)
                throw new InvalidOperationException("Durum veritabanı bu sürümden daha yeni; Own'u güncelleyin.");
        });
    }

    public int Schema => int.Parse(Meta("schema") ?? "0", CultureInfo.InvariantCulture);

    // ------------------------------------------------------------------ meta

    public string? Meta(string key) => Scalar("SELECT value FROM meta WHERE key = $k", ("$k", key)) as string;

    public void SetMeta(string key, string? value)
    {
        if (value is null) Exec("DELETE FROM meta WHERE key = $k", ("$k", key));
        else Exec("INSERT INTO meta (key, value) VALUES ($k, $v) ON CONFLICT(key) DO UPDATE SET value = excluded.value", ("$k", key), ("$v", value));
    }

    /// <summary>Değişiklik akışı imleci (yalnız satırların planı DB'ye işlendikten sonra ilerletilir).</summary>
    public long Cursor
    {
        get => long.Parse(Meta("cursor") ?? "0", CultureInfo.InvariantCulture);
        set => SetMeta("cursor", value.ToString(CultureInfo.InvariantCulture));
    }

    // ------------------------------------------------------------------ öğeler

    public SyncItem? ByNode(string nodeId) => Items("WHERE node_id = $a", ("$a", nodeId)).FirstOrDefault();

    public SyncItem? ByPathKey(string pathKey) => Items("WHERE path_key = $a", ("$a", pathKey)).FirstOrDefault();

    public SyncItem? ByPath(string relPath) => ByPathKey(NameKey.OfPath(relPath));

    public SyncItem? ByFileId(string fileId) => Items("WHERE local_file_id = $a", ("$a", fileId)).FirstOrDefault();

    public IReadOnlyList<SyncItem> Children(string? parentId) =>
        parentId is null ? Items("WHERE parent_id IS NULL") : Items("WHERE parent_id = $a", ("$a", parentId));

    /// <summary><paramref name="relPath"/> altındaki tüm öğeler (kendisi hariç).</summary>
    public IReadOnlyList<SyncItem> Descendants(string relPath)
    {
        var key = NameKey.OfPath(relPath) + "/";
        return Items("WHERE substr(path_key, 1, length($a)) = $a", ("$a", key));
    }

    public IReadOnlyList<SyncItem> All() => Items("");

    public IReadOnlyList<SyncItem> InState(params SyncState[] states) =>
        All().Where(i => states.Contains(i.State)).ToList();

    public int Count => Convert.ToInt32(Scalar("SELECT COUNT(*) FROM items"), CultureInfo.InvariantCulture);

    public void Upsert(SyncItem i)
    {
        Exec("""
            INSERT INTO items (node_id, parent_id, kind, name, rel_path, path_key, remote_version, remote_sha256, remote_size, remote_mtime,
                               local_file_id, local_size, local_mtime, access, owner_id, state, error, retry_at, attempts)
            VALUES ($id, $parent, $kind, $name, $rel, $key, $rv, $rsha, $rsize, $rmtime, $fid, $lsize, $lmtime, $access, $owner, $state, $err, $retry, $att)
            ON CONFLICT(node_id) DO UPDATE SET parent_id = excluded.parent_id, kind = excluded.kind, name = excluded.name,
              rel_path = excluded.rel_path, path_key = excluded.path_key, remote_version = excluded.remote_version,
              remote_sha256 = excluded.remote_sha256, remote_size = excluded.remote_size, remote_mtime = excluded.remote_mtime,
              local_file_id = excluded.local_file_id, local_size = excluded.local_size, local_mtime = excluded.local_mtime,
              access = excluded.access, owner_id = excluded.owner_id, state = excluded.state, error = excluded.error,
              retry_at = excluded.retry_at, attempts = excluded.attempts
            """,
            ("$id", i.NodeId), ("$parent", i.ParentId), ("$kind", i.Kind), ("$name", i.Name), ("$rel", i.RelPath), ("$key", i.PathKey),
            ("$rv", i.RemoteVersion), ("$rsha", i.RemoteSha256), ("$rsize", i.RemoteSize), ("$rmtime", i.RemoteMtime),
            ("$fid", i.LocalFileId), ("$lsize", i.LocalSize), ("$lmtime", i.LocalMtime), ("$access", i.Access), ("$owner", i.OwnerId),
            ("$state", i.State.ToString()), ("$err", i.Error), ("$retry", i.RetryAt?.UtcDateTime.ToString("O", CultureInfo.InvariantCulture)),
            ("$att", i.Attempts));
    }

    public void Delete(string nodeId) => Exec("DELETE FROM items WHERE node_id = $a", ("$a", nodeId));

    // ------------------------------------------------------------------ etkinlik

    public void AddActivity(DateTimeOffset at, string kind, string relPath, string? detail = null)
    {
        Exec("INSERT INTO activity (at, kind, rel_path, detail) VALUES ($at, $k, $p, $d)",
            ("$at", Iso(at)), ("$k", kind), ("$p", relPath), ("$d", detail));
        Exec("DELETE FROM activity WHERE id <= (SELECT MAX(id) FROM activity) - $n", ("$n", ActivityLimit));
    }

    public IReadOnlyList<Activity> RecentActivity(int n = ActivityLimit)
    {
        using var cmd = Cmd("SELECT id, at, kind, rel_path, detail FROM activity ORDER BY id DESC LIMIT $n", ("$n", n));
        using var r = cmd.ExecuteReader();
        var list = new List<Activity>();
        while (r.Read())
            list.Add(new Activity(r.GetInt64(0), DateTimeOffset.Parse(r.GetString(1), CultureInfo.InvariantCulture), r.GetString(2), r.GetString(3),
                r.IsDBNull(4) ? null : r.GetString(4)));
        return list;
    }

    // ------------------------------------------------------------------ işlemler

    /// <summary>Gövdeyi tek veritabanı işleminde çalıştırır; istisnada her şey geri alınır. İç içe çağrılar dıştakine katılır.</summary>
    public void InTransaction(Action body)
    {
        if (_tx is not null)
        {
            body();
            return;
        }
        _tx = _db.BeginTransaction();
        try
        {
            body();
            _tx.Commit();
        }
        catch
        {
            _tx.Rollback();
            throw;
        }
        finally
        {
            _tx.Dispose();
            _tx = null;
        }
    }

    public T InTransaction<T>(Func<T> body)
    {
        T result = default!;
        InTransaction(() => { result = body(); });
        return result;
    }

    public void Dispose()
    {
        _tx?.Dispose();
        _db.Dispose();
    }

    // ------------------------------------------------------------------ altyapı

    internal static string Iso(DateTimeOffset t) => t.UtcDateTime.ToString("yyyy-MM-dd'T'HH:mm:ss.fffffff'Z'", CultureInfo.InvariantCulture);

    internal SqliteCommand Cmd(string sql, params (string Name, object? Value)[] args)
    {
        var cmd = _db.CreateCommand();
        cmd.CommandText = sql;
        cmd.Transaction = _tx;
        foreach (var (n, v) in args) cmd.Parameters.AddWithValue(n, v ?? DBNull.Value);
        return cmd;
    }

    internal int Exec(string sql, params (string Name, object? Value)[] args)
    {
        using var cmd = Cmd(sql, args);
        return cmd.ExecuteNonQuery();
    }

    internal object? Scalar(string sql, params (string Name, object? Value)[] args)
    {
        using var cmd = Cmd(sql, args);
        var v = cmd.ExecuteScalar();
        return v is DBNull ? null : v;
    }

    private List<SyncItem> Items(string where, params (string Name, object? Value)[] args)
    {
        using var cmd = Cmd("""
            SELECT node_id, parent_id, kind, name, rel_path, remote_version, remote_sha256, remote_size, remote_mtime,
                   local_file_id, local_size, local_mtime, access, owner_id, state, error, retry_at, attempts
            FROM items
            """ + " " + where + " ORDER BY path_key", args);
        using var r = cmd.ExecuteReader();
        var list = new List<SyncItem>();
        while (r.Read())
        {
            list.Add(new SyncItem
            {
                NodeId = r.GetString(0),
                ParentId = r.IsDBNull(1) ? null : r.GetString(1),
                Kind = r.GetString(2),
                Name = r.GetString(3),
                RelPath = r.GetString(4),
                RemoteVersion = r.IsDBNull(5) ? null : r.GetInt64(5),
                RemoteSha256 = r.IsDBNull(6) ? null : r.GetString(6),
                RemoteSize = r.IsDBNull(7) ? null : r.GetInt64(7),
                RemoteMtime = r.IsDBNull(8) ? null : r.GetString(8),
                LocalFileId = r.IsDBNull(9) ? null : r.GetString(9),
                LocalSize = r.IsDBNull(10) ? null : r.GetInt64(10),
                LocalMtime = r.IsDBNull(11) ? null : r.GetInt64(11),
                Access = r.GetString(12),
                OwnerId = r.IsDBNull(13) ? null : r.GetInt64(13),
                State = Enum.Parse<SyncState>(r.GetString(14)),
                Error = r.IsDBNull(15) ? null : r.GetString(15),
                RetryAt = r.IsDBNull(16) ? null : DateTimeOffset.Parse(r.GetString(16), CultureInfo.InvariantCulture),
                Attempts = r.GetInt32(17),
            });
        }
        return list;
    }

    private void Exec(string sql) => Exec(sql, []);
}
