<?php
/**
 * OwnFiles — yönetim paneli işlevleri (sayfalardan bağımsız, test edilebilir).
 */
declare(strict_types=1);

function admin_assert(?array $user): void
{
    if ($user === null || !(int) $user['is_admin']) {
        throw new ApiError(403, 'forbidden', t('common.forbidden'));
    }
}

/** Formdan kullanıcı oluşturur. quota_gb boşsa sınırsız. */
function admin_create_user(array $actor, array $f): int
{
    admin_assert($actor);
    $quota = trim((string) ($f['quota_gb'] ?? ''));
    $quotaBytes = $quota === '' ? null : (int) round((float) str_replace(',', '.', $quota) * 1024 ** 3);
    $id = user_create((string) ($f['email'] ?? ''), (string) ($f['password'] ?? ''), (string) ($f['name'] ?? ''), !empty($f['is_admin']), $quotaBytes);
    audit((int) $actor['id'], 'user_create', (string) $f['email']);
    return $id;
}

function admin_update_user(array $actor, int $userId, array $f): void
{
    admin_assert($actor);
    $u = user_find($userId);
    if ($u === null) {
        throw new ValidationError('Kullanıcı yok', 'id');
    }
    if (array_key_exists('quota_gb', $f)) {
        $q = trim((string) $f['quota_gb']);
        db_exec('UPDATE users SET quota_bytes = ? WHERE id = ?', [$q === '' ? null : (int) round((float) str_replace(',', '.', $q) * 1024 ** 3), $userId]);
    }
    if (!empty($f['password'])) {
        user_set_password($userId, (string) $f['password']);
    }
    if (isset($f['status']) && in_array($f['status'], ['active', 'suspended'], true)) {
        if ($userId === (int) $actor['id'] && $f['status'] === 'suspended') {
            throw new ValidationError('Kendi hesabınızı askıya alamazsınız.', 'status');
        }
        db_exec('UPDATE users SET status = ? WHERE id = ?', [$f['status'], $userId]);
        if ($f['status'] === 'suspended') {
            db_exec('DELETE FROM api_tokens WHERE user_id = ?', [$userId]);
        }
    }
    if (isset($f['name']) && trim((string) $f['name']) !== '') {
        db_exec('UPDATE users SET name = ? WHERE id = ?', [mb_substr(trim((string) $f['name']), 0, 120), $userId]);
    }
    audit((int) $actor['id'], 'user_update', $u['email'] . ' ' . implode(',', array_keys(array_filter($f, fn($v) => $v !== '' && $v !== null))));
}

/** Genel bakış verisi: kullanıcılar, depolama, işler, bütünlük, disk, işçi, yedek. */
function admin_overview(): array
{
    $users = db_all("SELECT u.id, u.name, u.email, u.is_admin, u.status, u.quota_bytes, u.used_bytes, u.last_seen_at,
            (SELECT COUNT(*) FROM nodes n WHERE n.user_id = u.id AND n.kind = 'file' AND n.trashed_at IS NULL) AS files
        FROM users u ORDER BY u.id");
    $jobs = [];
    foreach (db_all('SELECT status, COUNT(*) n FROM jobs GROUP BY status') as $r) {
        $jobs[$r['status']] = (int) $r['n'];
    }
    $logical = (int) db_val('SELECT COALESCE(SUM(used_bytes), 0) FROM users');
    $physical = (int) db_val('SELECT COALESCE(SUM(size), 0) FROM blobs WHERE ref_count > 0');
    $root = storage_root();
    $total = @disk_total_space($root) ?: 0;
    $free = @disk_free_space($root) ?: 0;
    $integrity = json_decode((string) site_setting('integrity.last', ''), true) ?: null;
    return [
        'users' => $users,
        'jobs' => $jobs,
        'logical_bytes' => $logical,
        'physical_bytes' => $physical,
        'blobs' => (int) db_val('SELECT COUNT(*) FROM blobs WHERE ref_count > 0'),
        'disk' => ['total' => (int) $total, 'free' => (int) $free, 'used_pct' => $total > 0 ? round(100 * (1 - $free / $total), 1) : null, 'warn' => $total > 0 && (1 - $free / $total) >= 0.85],
        'integrity' => $integrity,
        'worker_last' => (int) site_setting('worker_last_seen', '0'),
        'cron_last' => (int) site_setting('cron_last_run', '0'),
        'office_last' => (int) site_setting('office_worker_last_seen', '0'),
        'video_last' => (int) site_setting('video_worker_last_seen', '0'),
        'backup' => backup_status(),
    ];
}

function admin_retry_failed(): int
{
    return db_exec("UPDATE jobs SET status = 'queued', attempts = 0, run_after = ?, locked_by = NULL, last_error = NULL, updated_at = ? WHERE status = 'failed'", [now_utc(), now_utc()]);
}

/** Önizlemesi olmayan tüm güncel içerikler için önizleme işi, web kopyası gereken videolar için dönüştürme işi koyar. */
function admin_rerender_all(): int
{
    $n = 0;
    foreach (db_all("SELECT DISTINCT v.blob_sha256 AS sha, n.mime, n.name FROM nodes n JOIN file_versions v ON v.id = n.current_version_id WHERE n.trashed_at IS NULL") as $r) {
        if (preview_kind($r['mime'], $r['name']) !== null && derived_find($r['sha'], 'thumb') === null) {
            $before = (int) db_val('SELECT COUNT(*) FROM jobs');
            preview_enqueue($r['sha'], $r['mime'], $r['name']);
            $n += (int) db_val('SELECT COUNT(*) FROM jobs') - $before;
        }
    }
    $n += videos_queue_missing()['queued'];
    return $n + (function_exists('dates_backfill') ? dates_backfill()['queued'] : 0);
}
