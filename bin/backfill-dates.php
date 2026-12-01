<?php
/**
 * OwnFiles — var olan dosyaların KENDİ tarihini (içerik tarihi; docs/ARCHITECTURE.md §6 "meta") doldurur.
 *   sudo -u www-data php bin/backfill-dates.php [--dry-run]
 * Tarihi hiç hesaplanmamış dosyalar için ad/istemci/yükleme tarihi hemen yazılır; içeriğinden tarih okunabilecek
 * (fotoğraf, video, PDF, Office) ve henüz okunmamış içerikler için 'meta' işi konur (işçi ya da cron işler).
 * --dry-run: yalnız sayar, hiçbir şeyi değiştirmez.
 */
declare(strict_types=1);

define('OF_CLI', true);
require dirname(__DIR__) . '/web/includes/bootstrap.php';

$dry = in_array('--dry-run', $argv, true);
foreach (array_slice($argv, 1) as $a) {
    if ($a !== '--dry-run') {
        fwrite(STDERR, "Kullanım: php bin/backfill-dates.php [--dry-run]\n");
        exit(2);
    }
}
$t = tools_detect(true);
if (!$t['exiftool']) {
    fwrite(STDERR, "Bilgi: exiftool yok; fotoğraf tarihleri PHP exif ve yerleşik okuyucuyla okunur (isteğe bağlı: sudo apt install libimage-exiftool-perl).\n");
}
$r = dates_backfill($dry);
printf("Dosya: %d · tarihi %s: %d · içerik tarihi işi %s: %d · zaten kuyrukta: %d\n",
    $r['files'], $dry ? 'hesaplanacak' : 'hesaplandı', $r['resolved'], $dry ? 'konacak' : 'kondu', $r['queued'], $r['pending']);
exit(0);
