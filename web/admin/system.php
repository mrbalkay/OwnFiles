<?php
declare(strict_types=1);

require __DIR__ . '/_layout.php';
$admin = admin_page_start('system');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = (string) ($_POST['action'] ?? '');
    if ($a === 'integrity') {
        @set_time_limit(0);
        $r = integrity_check(240);
        audit((int) $admin['id'], 'integrity_run', json_encode(['checked' => $r['checked'], 'ok' => $r['ok']]));
        flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? t('admin.integrity_done', ['checked' => $r['checked'], 'hashed' => $r['hashed']]) : t('admin.integrity_bad', ['missing' => count($r['missing']), 'size' => count($r['size_mismatch']), 'hash' => count($r['hash_mismatch'])]));
    } elseif ($a === 'tools') {
        tools_detect(true);
        flash('ok', t('admin.saved'));
    }
    redirect('/admin/system.php');
}
$tools = tools_detect();
$ig = json_decode((string) site_setting('integrity.last', ''), true) ?: null;
admin_head(t('admin.system'));
$rows = [
    ['vipsthumbnail', $tools['vipsthumbnail'] ?? null, ''], ['ffmpeg', $tools['ffmpeg'] ?? null, ''], ['ffprobe', $tools['ffprobe'] ?? null, ''], ['pdftoppm', $tools['pdftoppm'] ?? null, ''], ['pdfinfo', $tools['pdfinfo'] ?? null, ''], ['exiftool', $tools['exiftool'] ?? null, ''],
    ['soffice', $tools['soffice'] ?? null, t('admin.office') . ' (' . t('admin.tool_optional') . ')'], ['unshare', $tools['unshare'] ?? null, ''],
];
?>
<table class="tbl">
  <thead><tr><th><?= e(t('admin.tools')) ?></th><th></th><th></th></tr></thead>
  <tbody>
  <?php foreach ($rows as [$name, $path, $note]): ?><tr><td><?= e($name) ?></td><td><?= $path ? '<span class="pill pill-done">' . e(t('admin.found')) . '</span> <span class="muted">' . e((string) $path) . '</span>' : '<span class="pill pill-failed">' . e(t('admin.missing')) . '</span>' ?></td><td class="muted"><?= e($note) ?></td></tr><?php endforeach; ?>
  <tr><td>PHP</td><td><?= e(PHP_VERSION) ?></td><td class="muted">upload_max_filesize <?= e((string) ini_get('upload_max_filesize')) ?> · memory_limit <?= e((string) ini_get('memory_limit')) ?></td></tr>
  <tr><td>OwnFiles</td><td><?= e(OF_VERSION) ?> · schema <?= e((string) SCHEMA_VERSION) ?></td><td class="muted"><?= e(storage_root()) ?></td></tr>
  </tbody>
</table>
<form method="post" class="actions"><?= csrf_field() ?>
  <button class="btn" name="action" value="tools"><?= e(t('admin.refresh_tools')) ?></button>
  <button class="btn" name="action" value="integrity"><?= e(t('admin.integrity_run')) ?></button>
</form>
<?php if ($ig !== null && !$ig['ok']): ?>
<h2><?= e(t('admin.integrity_blob')) ?></h2>
<table class="tbl small"><tbody>
<?php foreach (['missing', 'size_mismatch', 'hash_mismatch'] as $k): foreach ($ig[$k] as $sha): ?>
  <tr><td><?= e($k) ?></td><td><code><?= e($sha) ?></code></td><td class="muted"><?= e(implode(', ', array_column(db_all('SELECT n.name FROM file_versions v JOIN nodes n ON n.id = v.node_id WHERE v.blob_sha256 = ? LIMIT 5', [$sha]), 'name'))) ?></td></tr>
<?php endforeach; endforeach; ?>
</tbody></table>
<?php endif; ?>
<?php admin_foot();
