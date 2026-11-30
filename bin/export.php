<?php
/**
 * OwnFiles — dosyaları klasör yapısıyla düz kopya olarak dışa aktarır (yedekten bağımsız kurtarma).
 *   sudo -u www-data php bin/export.php --user=ad@ornek.com --to=/mnt/disk/ownfiles-kopya [--node=<klasör id>]
 * Yeniden çalıştırıldığında yalnız değişenleri kopyalar. Çöpteki öğeler ve eski sürümler aktarılmaz.
 */
declare(strict_types=1);

define('OF_CLI', true);
require dirname(__DIR__) . '/web/includes/bootstrap.php';

$o = getopt('', ['user:', 'to:', 'node::']);
if (empty($o['user']) || empty($o['to'])) {
    fwrite(STDERR, "Kullanım: php bin/export.php --user=<e-posta> --to=<klasör> [--node=<id>]\n");
    exit(2);
}
$u = user_find_by_email((string) $o['user']);
if ($u === null) {
    fwrite(STDERR, "Kullanıcı bulunamadı: {$o['user']}\n");
    exit(1);
}
$t0 = microtime(true);
$r = export_tree((int) $u['id'], isset($o['node']) && $o['node'] !== '' ? (string) $o['node'] : null, (string) $o['to']);
printf("Kopyalanan: %d · Atlanan (değişmemiş): %d · Hatalı: %d · %.1f sn\n", $r['copied'], $r['skipped'], $r['failed'], microtime(true) - $t0);
exit($r['failed'] > 0 ? 1 : 0);
