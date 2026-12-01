<?php
/**
 * OwnFiles — tüm çekirdek kütüphaneleri yükler (yan etkisiz).
 * bootstrap.php, CLI betikleri ve testler bunu kullanır.
 */
declare(strict_types=1);

if (!defined('OF_WEB')) {
    define('OF_WEB', dirname(__DIR__));
}
if (!defined('OF_ROOT')) {
    define('OF_ROOT', dirname(OF_WEB));
}
if (!defined('OF_VERSION')) {
    define('OF_VERSION', '0.1.0');
}

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

foreach (['functions', 'i18n', 'layout', 'migrate', 'tools', 'auth', 'jobs', 'names', 'storage', 'nodes', 'files', 'uploads', 'serve', 'zip', 'previews', 'dates', 'video', 'shares', 'maintenance', 'admin', 'apps', 'pair', 'backup_status', 'drive', 'api'] as $__lib) {
    $__f = __DIR__ . '/' . $__lib . '.php';
    if (is_file($__f)) {
        require_once $__f;
    }
}
unset($__lib, $__f);
