using System.Globalization;

namespace Own.Core.State;

/// <summary>Günlüğe yazılan işlem türleri.</summary>
public enum OpKind
{
    Upload,
    Download,
    CreateFolder,
    Patch,
    Trash,
    MoveLocal,
    RemoveLocal,
    ConflictRename,
}

public enum OpState
{
    Planned,
    Running,
    Done,
    Failed,
}

public sealed record JournalOp(long Id, OpKind Kind, string? NodeId, string RelPath, string Payload, DateTimeOffset CreatedAt, OpState State, string? Error);

/// <summary>
/// İşlem günlüğü (çökme güvenliği, tasarım §5.8): her işlem önce <c>planned</c> yazılır, başlayınca <c>running</c>,
/// bitince <c>done</c>. Açılışta bitmemiş (<c>planned</c>/<c>running</c>) işlemler sürdürülür. Yük (payload) JSON metnidir.
/// </summary>
public sealed class Journal(StateStore store, Func<DateTimeOffset>? now = null)
{
    private readonly Func<DateTimeOffset> _now = now ?? (() => DateTimeOffset.UtcNow);

    public long Plan(OpKind kind, string? nodeId, string relPath, string payloadJson = "{}")
    {
        store.Exec("INSERT INTO ops (kind, node_id, rel_path, payload, created_at, state) VALUES ($k, $n, $p, $j, $t, $s)",
            ("$k", kind.ToString()), ("$n", nodeId), ("$p", relPath), ("$j", payloadJson), ("$t", StateStore.Iso(_now())), ("$s", nameof(OpState.Planned)));
        return Convert.ToInt64(store.Scalar("SELECT last_insert_rowid()"), CultureInfo.InvariantCulture);
    }

    public void Running(long id) => SetState(id, OpState.Running, null);

    public void Update(long id, string payloadJson) => store.Exec("UPDATE ops SET payload = $j WHERE id = $id", ("$j", payloadJson), ("$id", id));

    /// <summary>Bitti: satır silinir (günlük yalnız bitmemiş işleri tutar).</summary>
    public void Done(long id) => store.Exec("DELETE FROM ops WHERE id = $id", ("$id", id));

    public void Fail(long id, string error) => SetState(id, OpState.Failed, error);

    public JournalOp? Get(long id) => Query("WHERE id = $id", ("$id", id)).FirstOrDefault();

    public IReadOnlyList<JournalOp> Unfinished() => Query("WHERE state IN ('Planned','Running')");

    public IReadOnlyList<JournalOp> Failed() => Query("WHERE state = 'Failed'");

    /// <summary>Eski başarısız kayıtları temizler.</summary>
    public int PurgeFailedBefore(DateTimeOffset before) =>
        store.Exec("DELETE FROM ops WHERE state = 'Failed' AND created_at < $t", ("$t", StateStore.Iso(before)));

    private void SetState(long id, OpState s, string? err) =>
        store.Exec("UPDATE ops SET state = $s, error = $e WHERE id = $id", ("$s", s.ToString()), ("$e", err), ("$id", id));

    private List<JournalOp> Query(string where, params (string, object?)[] args)
    {
        using var cmd = store.Cmd("SELECT id, kind, node_id, rel_path, payload, created_at, state, error FROM ops " + where + " ORDER BY id", args);
        using var r = cmd.ExecuteReader();
        var list = new List<JournalOp>();
        while (r.Read())
            list.Add(new JournalOp(r.GetInt64(0), Enum.Parse<OpKind>(r.GetString(1)), r.IsDBNull(2) ? null : r.GetString(2), r.GetString(3),
                r.GetString(4), DateTimeOffset.Parse(r.GetString(5), CultureInfo.InvariantCulture), Enum.Parse<OpState>(r.GetString(6)),
                r.IsDBNull(7) ? null : r.GetString(7)));
        return list;
    }
}
