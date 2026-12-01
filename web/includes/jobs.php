<?php
/**
 * OwnFiles — MySQL tabanlı iş kuyruğu (MySQL 5.7 uyumlu; SKIP LOCKED kullanılmaz).
 *
 * Tüketiciler: Ubuntu'da bin/worker.php (systemd), hostingde bin/cron.php veya web/cron.php (dakikalık).
 */
declare(strict_types=1);

const JOB_MAX_ATTEMPTS = 3;
const JOB_STALE_SECONDS = 1800;

function job_enqueue(string $type, array $payload, int $priority = 5, int $delaySec = 0): int
{
    $now = now_utc();
    db_exec('INSERT INTO jobs (type, payload, status, priority, run_after, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [
        $type, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'queued', $priority, gmdate('Y-m-d H:i:s', time() + $delaySec), $now, $now,
    ]);
    return (int) db()->lastInsertId();
}

/** Bir iş alır ve kilitler; yoksa null. Payload dizi olarak döner. */
function job_claim(string $workerId, ?array $types = null): ?array
{
    $now = now_utc();
    // Çöken işçilerin (ör. PHP bellek hatası) işleri: deneme hakkı varsa kuyruğa döner, yoksa başarısız olur.
    // Video dönüştürme (transcode/proxy/remux) saatler sürebilir: eşiği kendi süre sınırından türetilir.
    $long = defined('VIDEO_TRANSCODE_TIMEOUT') ? VIDEO_TRANSCODE_TIMEOUT + 600 : JOB_STALE_SECONDS;
    $longTypes = "'transcode','proxy','remux'";
    $staleSql = "SELECT * FROM jobs WHERE status = 'running' AND ((type NOT IN ($longTypes) AND locked_at < ?) OR (type IN ($longTypes) AND locked_at < ?)) LIMIT 50";
    foreach (db_all($staleSql, [gmdate('Y-m-d H:i:s', time() - JOB_STALE_SECONDS), gmdate('Y-m-d H:i:s', time() - $long)]) as $stale) {
        job_fail($stale, 'İşçi yanıt vermeden durdu (zaman aşımı veya bellek hatası)', 0);
    }
    $token = mb_substr($workerId, 0, 40) . ':' . bin2hex(random_bytes(6));
    $typeSql = $types !== null && $types !== [] ? ' AND type IN (' . db_in($types) . ')' : '';
    $n = db_exec("UPDATE jobs SET status = 'running', locked_by = ?, locked_at = ?, attempts = attempts + 1, updated_at = ?
                  WHERE status = 'queued' AND run_after <= ?$typeSql ORDER BY priority, id LIMIT 1", array_merge([$token, $now, $now, $now], $types ?? []));
    if ($n === 0) {
        return null;
    }
    $job = db_row("SELECT * FROM jobs WHERE locked_by = ? AND status = 'running' ORDER BY id DESC LIMIT 1", [$token]);
    if ($job === null) {
        return null;
    }
    db_exec('UPDATE jobs SET locked_by = ? WHERE id = ?', [mb_substr($workerId, 0, 64), $job['id']]);
    $job['locked_by'] = $workerId;
    $job['payload'] = json_decode((string) $job['payload'], true) ?: [];
    return $job;
}

function job_complete(int $id, string $status = 'done', ?string $err = null): void
{
    db_exec('UPDATE jobs SET status = ?, last_error = ?, locked_by = NULL, locked_at = NULL, updated_at = ? WHERE id = ?', [$status, $err, now_utc(), $id]);
}

/** Hata: deneme hakkı varsa ertelenerek kuyruğa döner, yoksa 'failed'. */
function job_fail(array $job, string $err, ?int $delaySec = null): void
{
    $attempts = (int) $job['attempts'];
    $delaySec ??= $attempts * 300;
    if ($attempts < JOB_MAX_ATTEMPTS) {
        db_exec("UPDATE jobs SET status = 'queued', last_error = ?, locked_by = NULL, locked_at = NULL, run_after = ?, updated_at = ? WHERE id = ?", [
            mb_substr($err, 0, 4000), gmdate('Y-m-d H:i:s', time() + $delaySec), now_utc(), $job['id'],
        ]);
    } else {
        job_complete((int) $job['id'], 'failed', mb_substr($err, 0, 4000));
        $payload = is_array($job['payload']) ? $job['payload'] : (json_decode((string) $job['payload'], true) ?: []);
    }
}

/**
 * İş türü → işleyici. İşleyici 'done' | 'skipped' | 'requeued' döner (requeued: kendini yeniden kuyruğa koydu).
 * @return array<string, callable(array):string>
 */
function job_handlers(): array
{
    $h = ['noop' => fn(array $p): string => 'done'];
    if (function_exists('job_preview')) {
        $h['preview'] = 'job_preview';
        $h['office'] = 'job_office';
    }
    if (function_exists('job_transcode')) {
        $h['transcode'] = 'job_transcode'; // tarayıcı için video kopyası (video.php)
        $h['proxy'] = 'job_video_proxy';   // 720p akış kopyası
        $h['remux'] = 'job_video_remux';   // kayıpsız +faststart kopyası
    }
    if (function_exists('job_meta')) {
        $h['meta'] = 'job_meta'; // dosyanın kendi tarihi (dates.php)
    }
    return array_merge($h, $GLOBALS['__of_job_handlers_extra'] ?? []);
}

/**
 * Uzun video işleri (yeniden kodlama; saatler sürebilir): ayrı video işçisi (ownfiles-video.service, --types=video) varsa
 * onundur. Kayıpsız +faststart kopyası (remux) saniyeler sürer ve genel işçide kalır: "Orijinal" uzun bir kodlamayı beklemez.
 */
function job_types_video(): array
{
    return ['proxy', 'transcode'];
}

/** Video işçisi çalışıyor mu: son 3 dakikada görüldü ya da şu an bir iş işliyor (kimliği "video-" ile başlar). */
function job_video_worker_alive(): bool
{
    // Doğrudan okunur: uzun süren işçide site_setting önbelleği bayat olabilir.
    if (time() - (int) db_val("SELECT value FROM site_settings WHERE `key` = 'video_worker_last_seen'") < 180) {
        return true;
    }
    return db_val("SELECT 1 FROM jobs WHERE status = 'running' AND locked_by LIKE 'video-%' LIMIT 1") !== null;
}

/**
 * Genel işçinin (ve cron'un) aldığı iş türleri: Office dönüşümleri hariç her şey. Video işçisi çalışıyorsa uzun
 * video işleri de hariç: dakikalar süren bir 720p kodlaması yeni yüklemelerin önizlemelerini ve tarihlerini bekletmez.
 */
function job_types_general(): array
{
    $skip = ['office'];
    if (job_video_worker_alive()) {
        $skip = array_merge($skip, job_types_video());
    }
    return array_values(array_diff(array_keys(job_handlers()), $skip));
}

/** $budgetSec süresince iş işler; işlenen iş sayısını döner. */
function jobs_run_for(int $budgetSec, string $workerId, ?array $types = null): int
{
    $deadline = microtime(true) + $budgetSec;
    $handlers = job_handlers();
    $n = 0;
    while (microtime(true) < $deadline) {
        $job = job_claim($workerId, $types ?? job_types_general());
        if ($job === null) {
            break;
        }
        $n++;
        $fn = $handlers[$job['type']] ?? null;
        if ($fn === null) {
            job_complete((int) $job['id'], 'failed', 'Bilinmeyen iş türü: ' . $job['type']);
            continue;
        }
        try {
            $GLOBALS['__of_job_deadline'] = $deadline;
            $res = $fn($job['payload']);
            job_complete((int) $job['id'], in_array($res, ['done', 'skipped'], true) ? $res : 'done');
        } catch (Throwable $e) {
            app_log('jobs', "#{$job['id']} {$job['type']}: " . $e->getMessage());
            job_fail($job, get_class($e) . ': ' . $e->getMessage());
        }
    }
    return $n;
}

/** İşleyicilerin kalan süreyi bilmesi için (saniye). */
function job_time_left(): float
{
    return max(0.0, (float) ($GLOBALS['__of_job_deadline'] ?? (microtime(true) + 60)) - microtime(true));
}

/**
 * Şema 5'e geçişten sonra bir kez (işçi/cron): var olan dosyaların kendi tarihi (dates_backfill) ve videoların hızlı
 * oynatma kopyaları (videos_queue_missing) için işler. İşler düşük öncelikli; önizlemeleri bekletmez.
 */
function media_backfill_once(): void
{
    if ((int) site_setting('media_backfill_version', '0') >= 5) {
        return;
    }
    site_setting_set('media_backfill_version', '5');
    try {
        if (function_exists('dates_backfill')) {
            dates_backfill();
        }
        if (function_exists('videos_queue_missing')) {
            videos_queue_missing();
        }
    } catch (Throwable $e) {
        app_log('jobs', 'Geri doldurma: ' . $e->getMessage());
    }
}

/** Bakım: günde bir çöp temizliği ve süresi geçmiş yüklemeler. */
function maintenance_daily(): void
{
    media_backfill_once();
    $last = (int) site_setting('maintenance_last', '0');
    if (time() - $last < 86400) {
        return;
    }
    site_setting_set('maintenance_last', (string) time());
    if (function_exists('maintenance_run')) {
        maintenance_run();
    }
    db_exec("DELETE FROM jobs WHERE status IN ('done','skipped') AND updated_at < ?", [gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
    db_exec('DELETE FROM rate_limits WHERE window_start < ?', [time() - 86400]);
}

/** Cron girişi (CLI veya web): kilitli, süre sınırlı. İşlenen iş sayısı veya kilit doluysa -1. */
function cron_tick(int $budgetSec = 50): int
{
    $locked = (int) db()->query("SELECT GET_LOCK('of_cron', 0)")->fetchColumn() === 1;
    if (!$locked) {
        return -1;
    }
    try {
        site_setting_set('cron_last_run', (string) time());
        maintenance_daily();
        return jobs_run_for($budgetSec, 'cron-' . getmypid());
    } finally {
        db()->query("SELECT RELEASE_LOCK('of_cron')");
    }
}
