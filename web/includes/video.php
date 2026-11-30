<?php
/**
 * OwnFiles — tarayıcı için video. Önizleme işi videoyu ffprobe ile yoklar (sonuç video_probes'ta, içeriğe bağlı);
 * tarayıcıların genelde oynatamadığı kodekler (HEVC/H.265, MPEG-4 Part 2, PCM ses, 10 bit H.264, MKV/AVI…) için
 * 'transcode' işi H.264/AAC MP4 web kopyası üretir: derived/video/aa/<sha256>.mp4 (orijinal korunur, indirme orijinali verir).
 * ffmpeg kabuksuz (tool_run, argv dizisi), yalnız blob yolu üzerinde, düşük öncelikle (nice) çalışır; kullanıcı dosya adı
 * hiçbir komuta girmez.
 */
declare(strict_types=1);

/** Dönüştürme süre sınırı (saniye): uzun videolar için. İşçinin bayat iş eşiği bundan türetilir (jobs.php). */
const VIDEO_TRANSCODE_TIMEOUT = 6 * 3600;
const VIDEO_MAX_EDGE = 1920;
const VIDEO_PROBE_TIMEOUT = 60;

/** Tarayıcıların genelde çözebildiği ses kodekleri (ses yoksa da oynatılabilir). */
const VIDEO_WEB_AUDIO = ['aac', 'mp3', 'opus', 'vorbis'];

/**
 * ffprobe ile yoklar. @return array{container:string,vcodec:string,acodec:?string,pix_fmt:?string,width:?int,height:?int,duration:?float}|null
 * Araç yoksa null; okunamayan / video akışı olmayan dosyada vcodec ''.
 */
function video_probe(string $path): ?array
{
    $bin = tools_detect()['ffprobe'] ?? null;
    if (!$bin || !is_file($path)) {
        return null;
    }
    $r = tool_run([$bin, '-v', 'error', '-show_entries', 'stream=codec_type,codec_name,pix_fmt,width,height:format=format_name,duration', '-of', 'json', $path], VIDEO_PROBE_TIMEOUT);
    $j = $r['code'] === 0 ? json_decode($r['out'], true) : null;
    $v = $a = null;
    foreach ((array) ($j['streams'] ?? []) as $s) {
        if (($s['codec_type'] ?? '') === 'video' && $v === null && !in_array($s['codec_name'] ?? '', ['mjpeg', 'png'], true)) {
            $v = $s; // kapak resmi (mjpeg/png) video akışı sayılmaz
        } elseif (($s['codec_type'] ?? '') === 'audio' && $a === null) {
            $a = $s;
        }
    }
    $fmt = (string) ($j['format']['format_name'] ?? '');
    $container = match (true) {
        str_contains($fmt, 'mp4') || str_contains($fmt, 'mov') => 'mp4',   // MP4, MOV, M4V (ISO BMFF)
        str_contains($fmt, 'webm') || str_contains($fmt, 'matroska') => 'webm', // WebM / MKV
        default => mb_substr((string) strtok($fmt, ','), 0, 16) ?: 'unknown',
    };
    return [
        'container' => $container,
        'vcodec' => mb_substr((string) ($v['codec_name'] ?? ''), 0, 32),
        'acodec' => isset($a['codec_name']) ? mb_substr((string) $a['codec_name'], 0, 32) : null,
        'pix_fmt' => isset($v['pix_fmt']) ? mb_substr((string) $v['pix_fmt'], 0, 32) : null,
        'width' => isset($v['width']) ? (int) $v['width'] : null,
        'height' => isset($v['height']) ? (int) $v['height'] : null,
        'duration' => isset($j['format']['duration']) ? (float) $j['format']['duration'] : null,
    ];
}

/**
 * Tarayıcılar (Firefox, Chrome, Safari, Edge) bu dosyayı olduğu gibi oynatabilir mi?
 * MP4/MOV içinde 8 bit H.264; WebM/Matroska içinde VP8/VP9/AV1; ses yok ya da AAC/MP3/Opus/Vorbis.
 */
function video_playable(array $p): bool
{
    $v = (string) ($p['vcodec'] ?? '');
    $a = $p['acodec'] ?? null;
    $audioOk = $a === null || in_array($a, VIDEO_WEB_AUDIO, true);
    return $audioOk && match ((string) ($p['container'] ?? '')) {
        'mp4' => $v === 'h264' && in_array($p['pix_fmt'] ?? 'yuv420p', ['yuv420p', 'yuvj420p'], true),
        'webm' => in_array($v, ['vp8', 'vp9', 'av1'], true),
        default => false,
    };
}

/** Oynatılabilir orijinalin sunulacağı tür: MOV da video/mp4 (Firefox video/quicktime türünü oynatmaz). */
function video_serve_mime(array $p): string
{
    return ($p['container'] ?? '') === 'webm' ? 'video/webm' : 'video/mp4';
}

/** Saklanan yoklama; yoksa (ve $probe ise) yoklayıp saklar. ffprobe yoksa null. */
function video_probe_get(string $sha, bool $probe = true): ?array
{
    $row = db_row('SELECT * FROM video_probes WHERE sha256 = ?', [$sha]);
    if ($row !== null) {
        $row['playable'] = (bool) (int) $row['playable'];
        return $row;
    }
    if (!$probe || !is_sha256($sha)) {
        return null;
    }
    $p = video_probe(blob_path($sha));
    if ($p === null) {
        return null;
    }
    $p['playable'] = video_playable($p);
    db_exec('INSERT INTO video_probes (sha256, container, vcodec, acodec, pix_fmt, width, height, duration, playable, probed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE probed_at = probed_at', [
        $sha, $p['container'], $p['vcodec'], $p['acodec'], $p['pix_fmt'], $p['width'], $p['height'], $p['duration'], $p['playable'] ? 1 : 0, now_utc(),
    ]);
    return $p;
}

/** Web kopyası (derived/video/aa/<sha>.mp4) veya null. */
function video_web_find(string $sha): ?string
{
    return derived_find($sha, 'video');
}

/** Bu içerik için dönüştürme işi kuyrukta / çalışıyor mu? */
function video_transcode_pending(string $sha): bool
{
    return db_val("SELECT 1 FROM jobs WHERE type = 'transcode' AND status IN ('queued','running') AND payload LIKE ? LIMIT 1", ['%"' . $sha . '"%']) !== null;
}

/** Gerekirse dönüştürme işi koyar (web kopyası yoksa, kuyrukta değilse, ffmpeg varsa). Kondu mu? */
function video_transcode_enqueue(string $sha): bool
{
    if (!(tools_detect()['ffmpeg'] ?? null) || video_web_find($sha) !== null || video_transcode_pending($sha)) {
        return false;
    }
    job_enqueue('transcode', ['sha256' => $sha], 9);
    return true;
}

/** Önizleme işinden: videoyu yoklar; oynatılamıyorsa dönüştürme işi koyar. */
function video_after_preview(string $sha): void
{
    $p = video_probe_get($sha);
    if ($p !== null && !$p['playable'] && $p['vcodec'] !== '') {
        video_transcode_enqueue($sha);
    }
}

/** ffmpeg argümanları (kabuksuz). H.264 + AAC, en uzun kenar ≤ 1920 (büyütmez, oran korunur, çift boyut). */
function video_transcode_argv(string $ffmpeg, string $src, string $dest): array
{
    $nice = tools_detect()['nice'] ?? null;
    $edge = VIDEO_MAX_EDGE;
    $cmd = [$ffmpeg, '-nostdin', '-v', 'error', '-y', '-i', $src,
        '-map', '0:v:0', '-map', '0:a:0?', '-sn', '-dn', '-map_metadata', '-1',
        '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-pix_fmt', 'yuv420p',
        '-vf', "scale='min($edge,iw)':'min($edge,ih)':force_original_aspect_ratio=decrease:force_divisible_by=2",
        '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', '-f', 'mp4', $dest];
    return $nice ? array_merge([$nice, '-n', '19'], $cmd) : $cmd;
}

/** İş: tarayıcıda oynatılamayan video için H.264 MP4 web kopyası (geçici dosyaya yazılır, sonra yerine taşınır). */
function job_transcode(array $p): string
{
    $sha = (string) ($p['sha256'] ?? '');
    $t = tools_detect();
    if (!is_sha256($sha) || !is_file(blob_path($sha)) || !($t['ffmpeg'] ?? null) || video_web_find($sha) !== null) {
        return 'skipped';
    }
    $probe = video_probe_get($sha);
    if ($probe === null || $probe['playable'] || $probe['vcodec'] === '') {
        return 'skipped'; // oynatılabilir, yoklanamadı ya da video akışı yok
    }
    $dest = derived_path($sha, 'video', 'mp4');
    @mkdir(dirname($dest), 0750, true);
    $tmp = $dest . '.tmp-' . bin2hex(random_bytes(4));
    @set_time_limit(0);
    $r = tool_run(video_transcode_argv($t['ffmpeg'], blob_path($sha), $tmp), VIDEO_TRANSCODE_TIMEOUT);
    if ($r['code'] !== 0 || !is_file($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);
        throw new RuntimeException('Video dönüştürülemedi (' . $r['code'] . '): ' . mb_substr(trim($r['err']), -500));
    }
    if (!rename($tmp, $dest)) {
        @unlink($tmp);
        throw new RuntimeException('Web kopyası yerine taşınamadı');
    }
    return 'done';
}

/**
 * Var olan videolar: web kopyası olmayan ve oynatılamayan (ya da henüz yoklanmamış) güncel videolar için dönüştürme
 * işi koyar. $dryRun: yalnız sayar. @return array{videos:int,queued:int,pending:int,playable:int,ready:int,unsupported:int}
 */
function videos_queue_missing(bool $dryRun = false): array
{
    $out = ['videos' => 0, 'queued' => 0, 'pending' => 0, 'playable' => 0, 'ready' => 0, 'unsupported' => 0];
    $hasFf = (bool) (tools_detect()['ffmpeg'] ?? null);
    $rows = db_all("SELECT DISTINCT v.blob_sha256 AS sha FROM nodes n JOIN file_versions v ON v.id = n.current_version_id
                    WHERE n.kind = 'file' AND n.trashed_at IS NULL AND n.mime LIKE 'video/%'");
    foreach ($rows as $r) {
        $sha = (string) $r['sha'];
        if (!is_sha256($sha) || !is_file(blob_path($sha))) {
            continue;
        }
        $out['videos']++;
        if (video_web_find($sha) !== null) {
            $out['ready']++;
            continue;
        }
        $probe = video_probe_get($sha);
        if ($probe !== null && $probe['playable']) {
            $out['playable']++;
        } elseif (!$hasFf || ($probe !== null && $probe['vcodec'] === '')) {
            $out['unsupported']++;
        } elseif (video_transcode_pending($sha)) {
            $out['pending']++;
        } else {
            $out['queued']++;
            if (!$dryRun) {
                job_enqueue('transcode', ['sha256' => $sha], 9);
            }
        }
    }
    return $out;
}

/**
 * GET nodes/{id}/video — web kopyası; yoksa oynatılabilir orijinal; yoksa 202 {status:transcoding}
 * (ffmpeg yoksa ya da dosya okunamıyorsa 409 {status:unsupported}). Erişim içerikle aynı (node_access viewer).
 */
function api_node_video(array $user, string $id): array
{
    $u = (int) $user['id'];
    $n = node_get($u, $id);
    if ($n['kind'] !== 'file' || preview_kind((string) $n['mime'], $n['name']) !== 'video') {
        node_not_found();
    }
    $sha = $n['blob_sha256'] ?? null;
    if ($sha === null || !is_file(blob_path($sha))) {
        throw new ApiError(410, 'content_missing', 'Dosyanın içeriği diskte bulunamadı; yöneticiye bildirin.');
    }
    if (function_exists('activity_open')) {
        activity_open($u, $n['id']); // görüntüleyicide açılış (10 dk içinde tekrarlar yazılmaz)
    }
    $name = pathinfo($n['name'], PATHINFO_FILENAME) . '.mp4';
    $web = video_web_find($sha);
    if ($web !== null) {
        return ['status' => 200, 'file' => ['path' => $web, 'mime' => 'video/mp4', 'name' => $name, 'inline' => true]];
    }
    $probe = video_probe_get($sha);
    if ($probe === null || $probe['playable']) {
        // Oynatılabilir ya da yoklanamıyor (ffprobe yok): orijinal; tarayıcı çözemezse istemci hata gösterir.
        $mime = $probe !== null ? video_serve_mime($probe) : (string) $n['mime'];
        return ['status' => 200, 'file' => ['path' => blob_path($sha), 'mime' => $mime, 'name' => $n['name'], 'inline' => true]];
    }
    if ($probe['vcodec'] === '' || !(tools_detect()['ffmpeg'] ?? null)) {
        return api_ok(['status' => 'unsupported'], 409);
    }
    if (db_val("SELECT status FROM jobs WHERE type = 'transcode' AND payload LIKE ? ORDER BY id DESC LIMIT 1", ['%"' . $sha . '"%']) === 'failed') {
        return api_ok(['status' => 'failed'], 409);
    }
    video_transcode_enqueue($sha);
    return api_ok(['status' => 'transcoding'], 202);
}
