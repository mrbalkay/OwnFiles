<?php
/**
 * OwnFiles — var olan videolar için hızlı oynatma kopyalarının işlerini kuyruğa koyar (docs/ARCHITECTURE.md §6 "Video").
 *   sudo -u www-data php bin/transcode-videos.php [--dry-run]
 * Her güncel video ffprobe ile yoklanır (sonuç saklanır); eksikse 'proxy' (720p H.264 akış kopyası; büyük ya da tarayıcıda
 * oynatılamayan videolar) ve 'remux' (moov atomu sonda olan oynatılabilir MP4/MOV'un kayıpsız +faststart kopyası) işleri
 * konur. Kodlamayı işçi (bin/worker.php) ya da cron yapar. --dry-run: yalnız sayar, iş koymaz.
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
printf("Video: %d · iş %s: %d · zaten kuyrukta: %d · tarayıcıda oynatılabilir: %d · kopyaları hazır: %d · desteklenmiyor: %d\n",
    $r['videos'], $dry ? 'kuyruğa konacak' : 'kuyruğa kondu', $r['queued'], $r['pending'], $r['playable'], $r['ready'], $r['unsupported']);
exit(0);
