<?php
/**
 * OwnFiles — yedek durumu (salt okunur). Yedeği OwnMemories'in yedek sistemi alır (server/backup.sh, restic);
 * sonuç /var/lib/ownmemories/backup-status.json'a yazılır. OwnFiles bu dosyayı okur, sağlığı hesaplar ve
 * OwnFiles'ın yedeğe dahil olup olmadığını (apps) gösterir. Yönetim ve "Şimdi yedekle" OwnMemories panelindedir.
 */
declare(strict_types=1);

const BACKUP_STATUS_DEFAULT = '/var/lib/ownmemories/backup-status.json';

/**
 * @return array{level:string, reason:string, last_success_at:?string, included:bool, targets:array, panel_url:?string}
 *   level: ok (≤ 30 sa) | warn (30–48 sa, son deneme hatalı ya da OwnFiles dahil değil) | error (> 48 sa / hiç) | unconfigured
 */
function backup_status(?int $now = null): array
{
    $now ??= time();
    $file = (string) config('backup.status_file', BACKUP_STATUS_DEFAULT);
    $raw = is_file($file) && is_readable($file) ? @file_get_contents($file) : false;
    $data = is_string($raw) ? json_decode($raw, true) : null;
    $out = ['level' => 'unconfigured', 'reason' => 'no_status', 'last_success_at' => null, 'included' => false, 'targets' => [], 'panel_url' => config('backup.panel_url')];
    if (!is_array($data)) {
        return $out;
    }
    $apps = $data['apps'] ?? null;
    $out['included'] = is_array($apps) && in_array('ownfiles', $apps, true);
    $best = null;
    $anyFailed = false;
    foreach ((array) ($data['targets'] ?? []) as $t) {
        if (!is_array($t) || (isset($t['enabled']) && !$t['enabled'])) {
            continue;
        }
        $ts = isset($t['last_success_at']) && is_string($t['last_success_at']) ? strtotime($t['last_success_at']) : false;
        if ($ts !== false && ($best === null || $ts > $best)) {
            $best = $ts;
        }
        $anyFailed = $anyFailed || ($t['last_status'] ?? '') === 'failed';
        $out['targets'][] = ['label' => (string) ($t['label'] ?? $t['id'] ?? '?'), 'last_status' => (string) ($t['last_status'] ?? 'never'), 'last_success_at' => is_string($t['last_success_at'] ?? null) ? $t['last_success_at'] : null];
    }
    if ($out['targets'] === []) {
        $out['reason'] = 'no_targets';
        return $out;
    }
    $out['last_success_at'] = $best !== null ? gmdate('c', $best) : null;
    $age = $best !== null ? $now - $best : PHP_INT_MAX;
    if ($age > 48 * 3600) {
        [$out['level'], $out['reason']] = ['error', $best === null ? 'never' : 'too_old'];
    } elseif ($age > 30 * 3600) {
        [$out['level'], $out['reason']] = ['warn', 'late'];
    } elseif ($anyFailed) {
        [$out['level'], $out['reason']] = ['warn', 'target_failed'];
    } else {
        [$out['level'], $out['reason']] = ['ok', 'ok'];
    }
    if (!$out['included'] && $out['level'] === 'ok') {
        [$out['level'], $out['reason']] = ['warn', 'not_included'];
    } elseif (!$out['included']) {
        $out['reason'] .= '+not_included';
    }
    return $out;
}
