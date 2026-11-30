<?php
/**
 * OwnFiles — var olan videolar için tarayıcı kopyası işlerini kuyruğa koyar (HEVC/H.265 vb.; docs/ARCHITECTURE.md "Video").
 *   sudo -u www-data php bin/transcode-videos.php [--dry-run]
 * Her güncel video ffprobe ile yoklanır (sonuç saklanır); web kopyası olmayan ve tarayıcıda oynatılamayanlar için
 * 'transcode' işi konur. Dönüştürmeyi işçi (bin/worker.php) ya da cron yapar. --dry-run: yalnız sayar, iş koymaz.
 */
declare(strict_types=1);

define('OF_CLI', true);
require dirname(__DIR__) . '/web/includes/bootstrap.php';

$dry = in_array('--dry-run', $argv, true);
foreach (array_slice($argv, 1) as $a) {
    if ($a !== '--dry-run') {
        fwrite(STDERR, "Kullanım: php bin/transcode-videos.php [--dry-run]\n");
        exit(2);
    }
}
$t = tools_detect(true);
if (!$t['ffprobe'] || !$t['ffmpeg']) {
    fwrite(STDERR, "UYARI: ffmpeg/ffprobe bulunamadı; videolar yoklanamaz ya da dönüştürülemez (sudo apt install ffmpeg).\n");
}
$r = videos_queue_missing($dry);
printf("Video: %d · %s: %d · zaten kuyrukta: %d · tarayıcıda oynatılabilir: %d · web kopyası hazır: %d · desteklenmiyor: %d\n",
    $r['videos'], $dry ? 'Kuyruğa konacak' : 'Kuyruğa kondu', $r['queued'], $r['pending'], $r['playable'], $r['ready'], $r['unsupported']);
exit(0);
