<?php
declare(strict_types=1);

require __DIR__ . '/_layout.php';
$admin = admin_page_start('index');
$o = admin_overview();
admin_head(t('admin.overview'));
$bk = $o['backup'];
$bkClass = ['ok' => 'ok', 'warn' => 'warn', 'error' => 'error', 'unconfigured' => 'warn'][$bk['level']];
$ig = $o['integrity'];
?>
<div class="cards">
  <div class="card">
    <h2><?= e(t('admin.backup')) ?></h2>
    <div class="alert alert-<?= e($bkClass === 'ok' ? 'ok' : 'error') ?>"><?= e(t('admin.bk_' . $bk['level'])) ?></div>
    <?php if (!$bk['included'] && $bk['level'] !== 'unconfigured'): ?><p class="muted"><?= e(t('admin.bk_not_included')) ?></p><?php endif; ?>
    <p><?= e(t('admin.bk_last_success')) ?>: <strong><?= $bk['last_success_at'] ? admin_time(gmdate('Y-m-d H:i:s', (int) strtotime($bk['last_success_at']))) : e(t('admin.never')) ?></strong></p>
    <?php foreach ($bk['targets'] as $tg): ?><div class="muted"><?= e($tg['label']) ?> · <?= e($tg['last_status']) ?></div><?php endforeach; ?>
    <p class="muted"><?= e(t('admin.bk_manage')) ?><?php if ($bk['panel_url']): ?> <a href="<?= e((string) $bk['panel_url']) ?>">→</a><?php endif; ?></p>
  </div>
  <div class="card">
    <h2><?= e(t('admin.integrity')) ?></h2>
    <?php if ($ig === null): ?>
      <p class="muted"><?= e(t('admin.integrity_never')) ?></p>
    <?php elseif ($ig['ok']): ?>
      <div class="alert alert-ok"><?= e(t('admin.integrity_ok')) ?></div>
    <?php else: ?>
      <div class="alert alert-error"><?= e(t('admin.integrity_bad', ['missing' => $ig['missing_count'], 'size' => $ig['size_mismatch_count'], 'hash' => $ig['hash_mismatch_count']])) ?></div>
    <?php endif; ?>
    <?php if ($ig !== null): ?><p class="muted"><?= e(t('admin.integrity_done', ['checked' => $ig['checked'], 'hashed' => $ig['hashed']])) ?> · <?= e(str_replace(['T', 'Z'], [' ', ' UTC'], (string) $ig['at'])) ?></p><?php endif; ?>
  </div>
  <div class="card">
    <h2><?= e(t('admin.storage')) ?></h2>
    <p><?= e(t('admin.logical')) ?>: <strong><?= e(format_bytes($o['logical_bytes'])) ?></strong></p>
    <p><?= e(t('admin.physical')) ?>: <strong><?= e(format_bytes($o['physical_bytes'])) ?></strong> (<?= number_format($o['blobs'], 0, ',', '.') ?>)</p>
    <p><?= e(t('admin.dedupe')) ?>: <strong><?= e(format_bytes(max(0, $o['logical_bytes'] - $o['physical_bytes']))) ?></strong></p>
    <?php if ($o['disk']['used_pct'] !== null): ?>
      <p><?= e(t('admin.disk')) ?>: <?= e(format_bytes($o['disk']['free'])) ?> <?= e(t('admin.disk_free')) ?> / <?= e(format_bytes($o['disk']['total'])) ?> (%<?= e((string) $o['disk']['used_pct']) ?>)</p>
      <?php if ($o['disk']['warn']): ?><div class="alert alert-error"><?= e(t('admin.disk_warn', ['pct' => $o['disk']['used_pct']])) ?></div><?php endif; ?>
    <?php endif; ?>
  </div>
  <div class="card">
    <h2><?= e(t('admin.queue')) ?></h2>
    <p><?= e(t('admin.queued')) ?>: <?= (int) ($o['jobs']['queued'] ?? 0) ?> · <?= e(t('admin.running')) ?>: <?= (int) ($o['jobs']['running'] ?? 0) ?> · <?= e(t('admin.failed')) ?>: <?= (int) ($o['jobs']['failed'] ?? 0) ?></p>
    <p class="muted"><?= e(t('admin.worker_last')) ?>: <?= admin_ago($o['worker_last']) ?> · <?= e(t('admin.cron_last')) ?>: <?= admin_ago($o['cron_last']) ?><?php if (tools_detect()['soffice'] ?? null): ?> · <?= e(t('admin.office')) ?>: <?= admin_ago($o['office_last']) ?><?php endif; ?><?php if ($o['video_last'] > 0): ?> · <?= e(t('admin.video_worker')) ?>: <?= admin_ago($o['video_last']) ?><?php endif; ?></p>
    <?php if ($o['worker_last'] === 0 && $o['cron_last'] === 0): ?><div class="alert alert-error"><?= e(t('admin.no_cron')) ?></div><?php endif; ?>
  </div>
</div>
<h2><?= e(t('admin.users')) ?></h2>
<table class="tbl">
  <thead><tr><th><?= e(t('admin.name')) ?></th><th class="num"><?= e(t('admin.files')) ?></th><th class="num"><?= e(t('admin.used')) ?></th><th class="num"><?= e(t('admin.quota')) ?></th><th><?= e(t('admin.last_seen')) ?></th></tr></thead>
  <tbody><?php foreach ($o['users'] as $u): ?><tr>
    <td><?= e($u['name']) ?> <span class="muted"><?= e($u['email']) ?></span></td>
    <td class="num"><?= number_format((int) $u['files'], 0, ',', '.') ?></td>
    <td class="num"><?= e(format_bytes((int) $u['used_bytes'])) ?></td>
    <td class="num"><?= $u['quota_bytes'] !== null ? e(format_bytes((int) $u['quota_bytes'])) : e(t('admin.unlimited')) ?></td>
    <td><?= admin_time($u['last_seen_at']) ?></td>
  </tr><?php endforeach; ?></tbody>
</table>
<?php admin_foot();
