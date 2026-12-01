<?php
/**
 * OwnFiles — günlük bakım (jobs.php maintenance_daily → maintenance_run): süresi dolan çöp, sürüm budama,
 * yarım yüklemeler, eski zip'ler, blob GC ve bütünlük denetimi. Ayrıca klasör yapısıyla dışa aktarma.
 */
declare(strict_types=1);

const TRASH_DAYS = 30;
const GC_GRACE_SECONDS = 86400;
const INTEGRITY_LIST_MAX = 100;

function maintenance_run(): void
{
    $t = trash_expire();
    $v = 0;
    foreach (db_all('SELECT id FROM users') as $u) {
        $v += versions_prune((int) $u['id']);
    }
    uploads_cleanup();
    zips_cleanup();
    pair_codes_cleanup();
    $g = blobs_gc();
    $i = integrity_check((int) site_setting('integrity.budget_sec', '900'));
    app_log('cron', "bakım: çöp $t, sürüm $v, gc $g, bütünlük " . ($i['ok'] ? 'tamam' : 'SORUN') . " ({$i['checked']} blob, {$i['hashed']} özet)");
}

/** Çöpte TRASH_DAYS günü dolan kökleri kalıcı siler. */
function trash_expire(): int
{
    $cut = gmdate('Y-m-d H:i:s', time() - TRASH_DAYS * 86400);
    $n = 0;
    foreach (db_all('SELECT id, user_id FROM nodes WHERE trashed_root = 1 AND trashed_at IS NOT NULL AND trashed_at < ?', [$cut]) as $r) {
        try {
            node_purge((int) $r['user_id'], $r['id']);
            $n++;
        } catch (Throwable $e) {
            app_log('cron', 'çöp silinemedi ' . $r['id'] . ': ' . $e->getMessage());
        }
    }
    return $n;
}

/** Sayacı sıfır ve GC_GRACE_SECONDS'tan uzun süredir kullanılmayan blobları (ve türevlerini) siler. */
function blobs_gc(): int
{
    $cut = gmdate('Y-m-d H:i:s', time() - GC_GRACE_SECONDS);
    $n = 0;
    foreach (db_all('SELECT sha256 FROM blobs WHERE ref_count <= 0 AND released_at IS NOT NULL AND released_at < ?', [$cut]) as $r) {
        $sha = $r['sha256'];
        // Aynı içerik o anda yeniden yükleniyorsa (blob kilidi tutuluyor) dokunma; bir sonraki gece denenir.
        if ((int) db_val('SELECT GET_LOCK(?, 0)', [blob_lock_name($sha)]) !== 1) {
            continue;
        }
        try {
            if (db_exec('DELETE FROM blobs WHERE sha256 = ? AND ref_count <= 0', [$sha]) === 1) {
                @unlink(blob_path($sha));
                foreach ([['thumb', 'webp'], ['thumb', 'jpg'], ['pdf', 'pdf'], ['video', 'mp4']] as [$v, $ext]) {
                    @unlink(derived_path($sha, $v, $ext));
                }
                if (function_exists('video_variant_paths')) {
                    foreach (video_variant_paths($sha) as $p) {
                        @unlink($p); // 720p akış kopyası, +faststart kopyası
                    }
                }
                db_exec('DELETE FROM video_probes WHERE sha256 = ?', [$sha]);
                db_exec('DELETE FROM content_meta WHERE sha256 = ?', [$sha]);
                $n++;
            }
        } finally {
            db_val('SELECT RELEASE_LOCK(?)', [blob_lock_name($sha)]);
        }
    }
    return $n;
}

/**
 * Bütünlük: kullanılan her blob diskte mi ve boyutu doğru mu (hepsi, her gece); ardından süre bütçesi içinde
 * en uzun süredir doğrulanmamış blobların SHA-256'sı yeniden hesaplanır. Sonuç site_settings integrity.last.
 */
function integrity_check(int $budgetSec = 900): array
{
    $deadline = microtime(true) + max(1, $budgetSec);
    $res = ['at' => iso(now_utc()), 'checked' => 0, 'hashed' => 0, 'missing' => [], 'size_mismatch' => [], 'hash_mismatch' => []];
    $after = '';
    do {
        $rows = db_all('SELECT sha256, size FROM blobs WHERE ref_count > 0 AND sha256 > ? ORDER BY sha256 LIMIT 1000', [$after]);
        foreach ($rows as $r) {
            $res['checked']++;
            $p = blob_path($r['sha256']);
            clearstatcache(false, $p);
            if (!is_file($p)) {
                $res['missing'][] = $r['sha256'];
            } elseif (filesize($p) !== (int) $r['size']) {
                $res['size_mismatch'][] = $r['sha256'];
            }
            $after = $r['sha256'];
        }
    } while (count($rows) === 1000);
    $bad = array_flip(array_merge($res['missing'], $res['size_mismatch']));
    $recent = gmdate('Y-m-d H:i:s', time() - 86400);
    $queue = db_all('SELECT sha256 FROM blobs WHERE ref_count > 0 AND (verified_at IS NULL OR verified_at < ?) ORDER BY verified_at IS NOT NULL, verified_at LIMIT 100000', [$recent]);
    foreach ($queue as $r) {
        if (microtime(true) > $deadline) {
            break;
        }
        if (isset($bad[$r['sha256']])) {
            continue;
        }
        $res['hashed']++;
        if (hash_file('sha256', blob_path($r['sha256'])) !== $r['sha256']) {
            $res['hash_mismatch'][] = $r['sha256'];
        } else {
            db_exec('UPDATE blobs SET verified_at = ? WHERE sha256 = ?', [now_utc(), $r['sha256']]);
        }
    }
    $res['ok'] = !$res['missing'] && !$res['size_mismatch'] && !$res['hash_mismatch'];
    $stored = $res;
    foreach (['missing', 'size_mismatch', 'hash_mismatch'] as $k) {
        $stored[$k . '_count'] = count($res[$k]);
        $stored[$k] = array_slice($res[$k], 0, INTEGRITY_LIST_MAX);
    }
    site_setting_set('integrity.last', json_encode($stored));
    if (!$res['ok']) {
        audit(null, 'integrity_problem', json_encode(['missing' => count($res['missing']), 'size' => count($res['size_mismatch']), 'hash' => count($res['hash_mismatch'])]));
    }
    return $res;
}

/**
 * Kullanıcının dosyalarını (ya da bir klasörü) güncel sürümleriyle klasör yapısında $dest'e kopyalar.
 * Aynı boyut ve değişiklik zamanındaki dosyalar atlanır. @return array{copied:int,skipped:int,failed:int}
 */
function export_tree(int $u, ?string $nodeId, string $dest): array
{
    $stats = ['copied' => 0, 'skipped' => 0, 'failed' => 0];
    if ($nodeId !== null) {
        $n = node_get($u, $nodeId);
        export_node($u, $n, rtrim($dest, '/'), $stats);
    } else {
        @mkdir($dest, 0750, true);
        foreach (node_children($u, null) as $c) {
            export_node($u, $c, rtrim($dest, '/'), $stats);
        }
    }
    return $stats;
}

function export_node(int $u, array $n, string $dir, array &$stats): void
{
    $target = $dir . '/' . $n['name'];
    if ($n['kind'] === 'folder') {
        @mkdir($target, 0750, true);
        foreach (node_children($u, $n['id']) as $c) {
            export_node($u, $c, $target, $stats);
        }
        return;
    }
    $src = !empty($n['blob_sha256']) ? blob_path($n['blob_sha256']) : '';
    $mtime = strtotime($n['updated_at'] . ' UTC');
    if (is_file($target) && filesize($target) === (int) $n['size'] && filemtime($target) === $mtime) {
        $stats['skipped']++;
        return;
    }
    if ($src === '' || !is_file($src) || !@copy($src, $target)) {
        $stats['failed']++;
        fwrite(STDERR, "HATA: kopyalanamadı: $target\n");
        return;
    }
    @touch($target, $mtime);
    $stats['copied']++;
}
