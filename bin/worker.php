<?php
/**
 * OwnFiles iş kuyruğu işçisi (sürekli çalışır). systemd: server/ownfiles-worker.service
 *   php bin/worker.php [--once] [--types=office|video]
 * --types=office: yalnız Office dönüşümleri (ownfiles-office.service, ağsız).
 * --types=video: yalnız uzun video işleri (720p akış kopyası, +faststart, web kopyası; ownfiles-video.service). Bu işçi
 *   çalışırken genel işçi video işlerini almaz, önizlemeler uzun kodlamaların arkasında beklemez.
 * Varsayılan: Office hariç her iş (video işçisi çalışıyorsa video işleri de hariç).
 */
declare(strict_types=1);

define('OF_CLI', true);
require dirname(__DIR__) . '/web/includes/bootstrap.php';

$once = in_array('--once', $argv, true);
$types = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--types=')) {
        $types = array_values(array_filter(explode(',', substr($a, 8))));
    }
}
$office = $types === ['office'];
$video = $types === ['video'];
if ($video) {
    $types = job_types_video();
}
$seenKey = $office ? 'office_worker_last_seen' : ($video ? 'video_worker_last_seen' : 'worker_last_seen');
$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$stop) { $stop = true; });
    pcntl_signal(SIGINT, function () use (&$stop) { $stop = true; });
}
$id = ($video ? 'video-' : '') . gethostname() . '-' . getmypid(); // "video-": genel işçi bu işçinin çalıştığını anlar
fwrite(STDOUT, "[worker $id] başladı\n");
$idle = 0;
while (!$stop) {
    try {
        site_setting_set($seenKey, (string) time()); // video işçisi: uzun iş başlamadan önce de görünür olsun
        $n = jobs_run_for(30, $id, $types);
        site_setting_set($seenKey, (string) time());
        if ($n === 0) {
            if ($once) {
                break;
            }
            sleep(min(10, 2 + $idle++));
        } else {
            $idle = 0;
        }
        if (!$office && !$video) {
            maintenance_daily();
        }
    } catch (Throwable $e) {
        // Veritabanı kopmuş olabilir: biraz bekle, bağlantıyı yenile.
        fwrite(STDERR, '[worker] ' . $e->getMessage() . "\n");
        app_log('worker', $e->getMessage());
        sleep(10);
        db(db_connect(['host' => config('db.host'), 'port' => (int) config('db.port', 3306), 'name' => config('db.name'), 'user' => config('db.user'), 'pass' => config('db.pass')]));
    }
}
fwrite(STDOUT, "[worker $id] durdu\n");
