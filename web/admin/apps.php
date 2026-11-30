<?php
/**
 * Yönetim — Uygulamalar: kardeş uygulamaların (OwnFiles, OwnMemories, OwnCalendar) web adresleri.
 * Geçiş menüsü ve uygulamalar arası bağlantılar bunları kullanır (docs/INTEGRATION.md).
 */
declare(strict_types=1);

require __DIR__ . '/_layout.php';
$admin = admin_page_start('apps');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $f = [];
        foreach (array_keys(APPS) as $id) {
            $f[$id . '_url'] = (string) ($_POST[$id . '_url'] ?? '');
        }
        apps_save($admin, $f);
        flash('ok', t('admin.saved'));
    } catch (ValidationError $e) {
        flash('error', $e->getMessage());
    }
    redirect('/admin/apps.php');
}
admin_head(t('admin.apps'));
?>
<p class="muted"><?= e(t('admin.apps_help')) ?></p>
<form method="post" class="card form-grid">
  <?= csrf_field() ?>
  <?php foreach (APPS as $id => $a): ?>
  <label><?= e($a['name']) ?> · <?= e(t('admin.apps_url')) ?>
    <input name="<?= e($id) ?>_url" type="url" inputmode="url" value="<?= e((string) site_setting('apps.' . $id . '_url', '')) ?>" placeholder="<?= e($a['default']) ?>">
    <span class="muted small"><?= e(t('admin.apps_default', ['url' => $a['default']])) ?></span>
  </label>
  <?php endforeach; ?>
  <div><button class="btn btn-primary"><?= e(t('admin.save')) ?></button></div>
</form>
<?php admin_foot();
