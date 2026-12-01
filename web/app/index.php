<?php
/**
 * OwnFiles web uygulaması kabuğu. Arayüz assets/app/*.js (ES modülleri) ile çizilir.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

$user = require_login();
$boot = [
    'user' => user_public($user),
    'csrf' => csrf_token(),
    'locale' => locale(),
    't' => t_group('app'),
    'version' => OF_VERSION,
    'chunk' => UPLOAD_CHUNK_SIZE,
    'apps' => apps_list(),
];
$nonce = csp_nonce();
$initial = mb_strtoupper(mb_substr((string) $user['name'], 0, 1));
?><!doctype html>
<html lang="<?= e(locale()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title>OwnFiles</title>
<link rel="icon" href="<?= e(asset('img/icon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(asset('app/app.css')) ?>">
<meta name="theme-color" content="#f3f4f6" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#111315" media="(prefers-color-scheme: dark)">
</head>
<body>
<div id="app" class="app">
  <aside class="sidebar" id="sidebar">
    <a class="logo" href="#/files"><img src="<?= e(asset('img/icon.svg')) ?>" alt="" width="30" height="30"><span>OwnFiles</span></a>
    <button class="btn btn-primary new-btn" id="newBtn" type="button"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg><span><?= e(t('app.new')) ?></span></button>
    <nav class="nav" id="nav"></nav>
    <div class="me">
      <div class="me-name"><span class="me-avatar" aria-hidden="true"><?= e($initial) ?></span><span><?= e($user['name']) ?></span></div>
      <div class="me-bar" id="usageBar" aria-hidden="true"><i></i></div>
      <a class="me-usage" id="usage" href="#/storage"></a>
      <button type="button" class="linklike me-pair" id="pairBtn"><?= e(t('app.pair_link')) ?></button>
      <div class="me-links">
        <?php if ((int) $user['is_admin']): ?><a href="/admin/"><?= e(t('app.admin')) ?></a><?php endif; ?>
        <form method="post" action="/logout.php"><?= csrf_field() ?><button type="submit" class="linklike"><?= e(t('auth.logout')) ?></button></form>
      </div>
    </div>
  </aside>
  <div class="scrim" id="scrim" hidden></div>
  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn" id="menuBtn" type="button" aria-label="<?= e(t('app.menu')) ?>"><svg viewBox="0 0 24 24"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
      <form class="search" id="searchForm" role="search">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4"/></svg>
        <input type="search" id="searchInput" placeholder="<?= e(t('app.search_placeholder')) ?>" aria-label="<?= e(t('app.search')) ?>" autocomplete="off" role="combobox" aria-controls="suggest" aria-expanded="false" enterkeyhint="search">
        <button class="icon-btn filter-btn" id="filterBtn" type="button" aria-label="<?= e(t('app.filters')) ?>" title="<?= e(t('app.filters')) ?>"></button>
        <div class="suggest" id="suggest" role="listbox" hidden></div>
      </form>
      <button class="icon-btn" id="viewToggle" type="button" aria-label="<?= e(t('app.toggle_view')) ?>" title="<?= e(t('app.toggle_view')) ?>"></button>
      <button class="icon-btn" id="infoBtn" type="button" aria-label="<?= e(t('app.details_show')) ?>" title="<?= e(t('app.details_show')) ?>" aria-pressed="false"></button>
      <button class="icon-btn" id="appsBtn" type="button" aria-label="<?= e(t('app.apps')) ?>" title="<?= e(t('app.apps')) ?>" aria-haspopup="menu"></button>
      <button class="icon-btn help-btn" id="helpBtn" type="button" aria-label="<?= e(t('app.kb_title')) ?>" title="<?= e(t('app.kb_title')) ?> (?)"></button>
    </header>
    <div class="selbar" id="selbar" hidden></div>
    <div class="content">
      <main class="view" id="view" tabindex="-1"></main>
      <aside class="details" id="details" aria-label="<?= e(t('app.tab_details')) ?>" hidden></aside>
    </div>
  </div>
</div>
<input type="file" id="fileInput" multiple hidden>
<input type="file" id="folderInput" webkitdirectory multiple hidden>
<div class="uploads" id="uploads" hidden></div>
<div class="toast" id="toast" role="status" aria-live="polite" hidden></div>
<div class="drop-hint" id="dropHint" hidden><?= e(t('app.drop_here')) ?></div>
<script nonce="<?= e($nonce) ?>">window.OF = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<?php
$importMap = ['imports' => []];
foreach (glob(OF_WEB . '/assets/app/*.js') ?: [] as $f) {
    $rel = 'app/' . basename($f);
    $importMap['imports']['/assets/' . $rel] = asset($rel);
}
?>
<script type="importmap" nonce="<?= e($nonce) ?>"><?= json_encode($importMap, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script type="module" src="<?= e(asset('app/main.js')) ?>"></script>
</body>
</html>
