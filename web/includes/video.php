<?php
/**
 * OwnFiles — tarayıcı için video. Önizleme işi videoyu ffprobe ile yoklar (sonuç video_probes'ta, içeriğe bağlı);
 * tarayıcıların genelde oynatamadığı kodekler (HEVC/H.265, MPEG-4 Part 2, PCM ses, 10 bit H.264, MKV/AVI…) için
 * 'transcode' işi H.264/AAC MP4 web kopyası üretir: derived/video/aa/<sha256>.mp4 (orijinal korunur, indirme orijinali verir).
 * ffmpeg kabuksuz (tool_run, argv dizisi), yalnız blob yolu üzerinde, düşük öncelikle (nice) çalışır; kullanıcı dosya adı
 * hiçbir komuta girmez.
 *
 * Hızlı oynatma (büyük videolar, ev bağlantısının sınırlı yükleme hızı): her video için düşük öncelikle
 *   'proxy' → derived/video/aa/<sha256>-720.mp4  (H.264 kısa kenar ≤ 720, ~2,5 Mbps, AAC 128k, +faststart; "auto" kalite)
 *   'remux' → derived/video/aa/<sha256>-fs.mp4   (tarayıcıda oynatılabilen ama moov atomu sonda olan MP4/MOV'un kayıpsız
 *             -c copy +faststart kopyası; "original" kalite — tarayıcı dosyanın tamamını indirmeden oynatmaya başlar)
 * Tarayıcının çözemediği videoların tam çözünürlüklü web kopyası ('transcode') yalnız "original" istenince üretilir.
 */
declare(strict_types=1);

/** Dönüştürme süre sınırı (saniye): uzun videolar için. İşçinin bayat iş eşiği bundan türetilir (jobs.php). */
const VIDEO_TRANSCODE_TIMEOUT = 6 * 3600;
const VIDEO_MAX_EDGE = 1920;
const VIDEO_PROBE_TIMEOUT = 60;
/** Akış kopyası: kısa kenar ≤ 720 px, hedef ~2,5 Mbps. */
const VIDEO_PROXY_EDGE = 720;
const VIDEO_PROXY_VBITRATE = '2500k';
const VIDEO_PROXY_MAXRATE = '3000k';
const VIDEO_PROXY_BUFSIZE = '5000k';
/** Bu bit hızının altındaki, kısa kenarı ≤ 720 ve tarayıcıda oynatılabilir videolar için kopya üretilmez (gerekirse yalnız remux). */
const VIDEO_PROXY_SKIP_BPS = 3500000;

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

/** Önizleme işinden: videoyu yoklar; akış kopyası (proxy) ve gerekiyorsa +faststart kopyası (remux) işlerini koyar. */
function video_after_preview(string $sha): void
{
    video_stream_enqueue($sha);
}

/* ----------------------------------------------------------------- akış kopyaları (proxy, remux) */

function video_proxy_path(string $sha): string
{
    return storage_root() . '/derived/video/' . substr($sha, 0, 2) . '/' . $sha . '-720.mp4';
}

function video_faststart_path(string $sha): string
{
    return storage_root() . '/derived/video/' . substr($sha, 0, 2) . '/' . $sha . '-fs.mp4';
}

/** Blob GC'nin sildiği video türevleri (web kopyası derived_path ile ayrıca silinir). */
function video_variant_paths(string $sha): array
{
    return [video_proxy_path($sha), video_faststart_path($sha)];
}

function video_ready(string $path): ?string
{
    return is_file($path) && filesize($path) > 0 ? $path : null;
}

/**
 * ISO-BMFF (MP4/MOV/M4V) üst düzey kutuları: moov, mdat'tan önce mi? true = akışa uygun (faststart),
 * false = moov sonda (tarayıcı oynatmak için dosyanın sonunu ister), null = ISO-BMFF değil / okunamadı.
 */
function mp4_moov_first(string $path): ?bool
{
    $size = (int) @filesize($path);
    $h = @fopen($path, 'rb');
    if ($h === false || $size < 16) {
        return null;
    }
    try {
        $off = 0;
        for ($i = 0; $i < 256 && $off + 8 <= $size; $i++) {
            fseek($h, $off);
            $hdr = (string) fread($h, 16);
            if (strlen($hdr) < 8) {
                return null;
            }
            $len = unpack('N', substr($hdr, 0, 4))[1];
            $type = substr($hdr, 4, 4);
            if (!preg_match('/^[a-zA-Z0-9 ]{4}$/', $type)) {
                return null;
            }
            if ($type === 'moov') {
                return true;
            }
            if ($type === 'mdat') {
                return false;
            }
            if ($len === 1) {
                if (strlen($hdr) < 16) {
                    return null;
                }
                $len = unpack('J', substr($hdr, 8, 8))[1];
            } elseif ($len === 0) {
                return null; // dosya sonuna kadar süren kutu; moov yok
            }
            if ($len < 8) {
                return null;
            }
            $off += $len;
        }
        return null;
    } finally {
        fclose($h);
    }
}

/** Oynatılabilir ama moov atomu sonda olan MP4/MOV: kayıpsız +faststart kopyası gerekir mi? */
function video_remux_wanted(string $sha, array $probe): bool
{
    return $probe['playable'] && ($probe['container'] ?? '') === 'mp4' && mp4_moov_first(blob_path($sha)) === false;
}

/** 720p akış kopyası gerekir mi? Oynatılabilir, kısa kenarı ≤ 720 ve düşük bit hızlı videolar hariç her video. */
function video_proxy_wanted(string $sha, array $probe): bool
{
    if (($probe['vcodec'] ?? '') === '') {
        return false;
    }
    $w = (int) ($probe['width'] ?? 0);
    $h = (int) ($probe['height'] ?? 0);
    $dur = (float) ($probe['duration'] ?? 0);
    if (!$probe['playable'] || $w <= 0 || $h <= 0 || $dur <= 0) {
        return true;
    }
    $bps = (int) @filesize(blob_path($sha)) * 8 / $dur;
    // moov'u sonda olan küçük video için kayıpsız remux yeterli (video_remux_wanted)
    return !(min($w, $h) <= VIDEO_PROXY_EDGE && $bps <= VIDEO_PROXY_SKIP_BPS);
}

/** Bu içerik için $type işi kuyrukta / çalışıyor mu? */
function video_job_pending(string $type, string $sha): bool
{
    return db_val("SELECT 1 FROM jobs WHERE type = ? AND status IN ('queued','running') AND payload LIKE ? LIMIT 1", [$type, '%"' . $sha . '"%']) !== null;
}

/** Bu içerik için en son $type işinin durumu (yoksa null). */
function video_job_last(string $type, string $sha): ?string
{
    $s = db_val('SELECT status FROM jobs WHERE type = ? AND payload LIKE ? ORDER BY id DESC LIMIT 1', [$type, '%"' . $sha . '"%']);
    return $s === null ? null : (string) $s;
}

/**
 * Akış işlerini koyar (gerekiyorsa, türev yoksa, kuyrukta değilse, ffmpeg varsa).
 * @return array{needs:string[],queued:string[],pending:string[]} needs: türevi eksik olan işler
 */
function video_stream_enqueue(string $sha, bool $dryRun = false): array
{
    $out = ['needs' => [], 'queued' => [], 'pending' => []];
    $p = video_probe_get($sha);
    if ($p === null || $p['vcodec'] === '' || !(tools_detect()['ffmpeg'] ?? null)) {
        return $out;
    }
    if (video_remux_wanted($sha, $p) && video_ready(video_faststart_path($sha)) === null) {
        $out['needs'][] = 'remux';
    }
    if (video_proxy_wanted($sha, $p) && video_ready(video_proxy_path($sha)) === null) {
        $out['needs'][] = 'proxy';
    }
    foreach ($out['needs'] as $type) {
        if (video_job_pending($type, $sha)) {
            $out['pending'][] = $type;
        } else {
            $out['queued'][] = $type;
            if (!$dryRun) {
                job_enqueue($type, ['sha256' => $sha], $type === 'remux' ? 7 : 8); // remux hızlı; önizlemelerden (6) sonra
            }
        }
    }
    return $out;
}

/** 720p akış kopyası argümanları (kabuksuz). Kısa kenar ≤ 720 (büyütmez), çift boyut, ~2,5 Mbps, 2 sn anahtar kare. */
function video_proxy_argv(string $ffmpeg, string $src, string $dest): array
{
    $nice = tools_detect()['nice'] ?? null;
    $e = VIDEO_PROXY_EDGE;
    $cmd = [$ffmpeg, '-nostdin', '-v', 'error', '-y', '-i', $src,
        '-map', '0:v:0', '-map', '0:a:0?', '-sn', '-dn', '-map_metadata', '-1',
        '-c:v', 'libx264', '-preset', 'veryfast', '-profile:v', 'high', '-pix_fmt', 'yuv420p',
        '-b:v', VIDEO_PROXY_VBITRATE, '-maxrate', VIDEO_PROXY_MAXRATE, '-bufsize', VIDEO_PROXY_BUFSIZE,
        '-force_key_frames', 'expr:gte(t,n_forced*2)',
        '-vf', "scale='if(gte(iw,ih),-2,min($e,iw))':'if(gte(iw,ih),min($e,ih),-2)'",
        '-c:a', 'aac', '-b:a', '128k', '-ac', '2', '-movflags', '+faststart', '-f', 'mp4', $dest];
    return $nice ? array_merge([$nice, '-n', '19'], $cmd) : $cmd;
}

/** Kayıpsız +faststart kopyası argümanları (yeniden kodlama yok). */
function video_remux_argv(string $ffmpeg, string $src, string $dest): array
{
    $nice = tools_detect()['nice'] ?? null;
    $cmd = [$ffmpeg, '-nostdin', '-v', 'error', '-y', '-i', $src,
        '-map', '0:v:0', '-map', '0:a:0?', '-sn', '-dn', '-c', 'copy', '-movflags', '+faststart', '-f', 'mp4', $dest];
    return $nice ? array_merge([$nice, '-n', '10'], $cmd) : $cmd;
}

/** ffmpeg'i geçici dosyaya çalıştırır, sonra yerine taşır. */
function video_render(array $argv, string $tmp, string $dest, string $what): void
{
    @mkdir(dirname($dest), 0750, true);
    @set_time_limit(0);
    $r = tool_run($argv, VIDEO_TRANSCODE_TIMEOUT);
    if ($r['code'] !== 0 || !is_file($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);
        throw new RuntimeException("$what üretilemedi (" . $r['code'] . '): ' . mb_substr(trim($r['err']), -500));
    }
    if (!rename($tmp, $dest)) {
        @unlink($tmp);
        throw new RuntimeException("$what yerine taşınamadı");
    }
}

/** İş: 720p akış kopyası. */
function job_video_proxy(array $p): string
{
    $sha = (string) ($p['sha256'] ?? '');
    $ff = tools_detect()['ffmpeg'] ?? null;
    if (!is_sha256($sha) || !is_file(blob_path($sha)) || !$ff || video_ready(video_proxy_path($sha)) !== null) {
        return 'skipped';
    }
    $probe = video_probe_get($sha);
    if ($probe === null || !video_proxy_wanted($sha, $probe)) {
        return 'skipped';
    }
    $dest = video_proxy_path($sha);
    $tmp = $dest . '.tmp-' . bin2hex(random_bytes(4));
    video_render(video_proxy_argv($ff, blob_path($sha), $tmp), $tmp, $dest, 'Akış kopyası');
    return 'done';
}

/** İş: oynatılabilir videonun kayıpsız +faststart kopyası. */
function job_video_remux(array $p): string
{
    $sha = (string) ($p['sha256'] ?? '');
    $ff = tools_detect()['ffmpeg'] ?? null;
    if (!is_sha256($sha) || !is_file(blob_path($sha)) || !$ff || video_ready(video_faststart_path($sha)) !== null) {
        return 'skipped';
    }
    $probe = video_probe_get($sha);
    if ($probe === null || !video_remux_wanted($sha, $probe)) {
        return 'skipped';
    }
    $dest = video_faststart_path($sha);
    $tmp = $dest . '.tmp-' . bin2hex(random_bytes(4));
    video_render(video_remux_argv($ff, blob_path($sha), $tmp), $tmp, $dest, 'Faststart kopyası');
    return 'done';
}

/**
 * Oynatılacak dosyayı seçer. auto: 720p kopya → web kopyası → +faststart kopya → oynatılabilir orijinal;
 * original: +faststart kopya → oynatılabilir orijinal → (oynatılamıyorsa) tam çözünürlüklü web kopyası.
 * @return array{path:string,mime:string,variant:string}|null null = hazır değil
 */
function video_pick(string $sha, ?array $probe, string $quality, string $origMime): ?array
{
    $mp4 = fn(string $path, string $variant) => ['path' => $path, 'mime' => 'video/mp4', 'variant' => $variant];
    $playable = $probe === null || $probe['playable']; // ffprobe yoksa orijinal denenir
    if ($quality === 'auto') {
        if (($p = video_ready(video_proxy_path($sha))) !== null) {
            return $mp4($p, 'proxy');
        }
        if (($p = video_web_find($sha)) !== null) {
            return $mp4($p, 'web');
        }
    }
    if ($playable) {
        if (($p = video_ready(video_faststart_path($sha))) !== null) {
            return $mp4($p, 'faststart');
        }
        return ['path' => blob_path($sha), 'mime' => $probe !== null ? video_serve_mime($probe) : $origMime, 'variant' => 'original'];
    }
    if ($quality === 'original' && ($p = video_web_find($sha)) !== null) {
        return $mp4($p, 'web');
    }
    return null;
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
 * Var olan videolar: her güncel video yoklanır; eksik akış kopyaları (720p proxy, +faststart remux) için iş konur.
 * $dryRun: yalnız sayar. @return array{videos:int,queued:int,pending:int,playable:int,ready:int,unsupported:int}
 * queued/pending iş sayısıdır; ready: türevi eksik olmayan video sayısı.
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
        $probe = video_probe_get($sha);
        if ($probe !== null && $probe['playable']) {
            $out['playable']++;
        }
        if (!$hasFf || $probe === null || $probe['vcodec'] === '') {
            $out['unsupported']++;
            continue;
        }
        $q = video_stream_enqueue($sha, $dryRun);
        if ($q['needs'] === []) {
            $out['ready']++;
        }
        $out['queued'] += count($q['queued']);
        $out['pending'] += count($q['pending']);
    }
    return $out;
}

/** nodes/{id}/video* için: erişim, video türü ve içerik denetimi. @return array{0:array,1:string} [düğüm, sha] */
function video_node(array $user, string $id): array
{
    $n = node_get((int) $user['id'], $id);
    if ($n['kind'] !== 'file' || preview_kind((string) $n['mime'], $n['name']) !== 'video') {
        node_not_found();
    }
    $sha = $n['blob_sha256'] ?? null;
    if ($sha === null || !is_file(blob_path($sha))) {
        throw new ApiError(410, 'content_missing', 'Dosyanın içeriği diskte bulunamadı; yöneticiye bildirin.');
    }
    return [$n, (string) $sha];
}

function video_quality(array $q): string
{
    $quality = (string) ($q['quality'] ?? 'auto');
    if (!in_array($quality, ['auto', 'original'], true)) {
        throw new ValidationError('invalid_quality', 'quality');
    }
    return $quality;
}

/**
 * GET nodes/{id}/video?quality=auto|original — oynatmak için video (Range). auto (varsayılan): 720p akış kopyası;
 * yoksa web kopyası; yoksa +faststart kopya ya da oynatılabilir orijinal; hiçbiri yoksa 202 {status:transcoding}
 * (akış kopyası işi konur). original: +faststart kopya ya da oynatılabilir orijinal; oynatılamıyorsa tam çözünürlüklü
 * web kopyası (yoksa 'transcode' işi + 202). ffmpeg yoksa / video akışı yoksa 409 {status:unsupported}; iş kalıcı
 * başarısızsa 409 {status:failed}. Yanıtta X-Video-Variant: proxy|web|faststart|original. Erişim içerikle aynı.
 */
function api_node_video(array $user, string $id, array $q = []): array
{
    $quality = video_quality($q);
    [$n, $sha] = video_node($user, $id);
    if (function_exists('activity_open')) {
        activity_open((int) $user['id'], $n['id']); // görüntüleyicide açılış (10 dk içinde tekrarlar yazılmaz)
    }
    $probe = video_probe_get($sha);
    $pick = video_pick($sha, $probe, $quality, (string) $n['mime']);
    if ($pick !== null) {
        $name = $pick['variant'] === 'original' ? $n['name'] : pathinfo($n['name'], PATHINFO_FILENAME) . '.mp4';
        return ['status' => 200, 'file' => ['path' => $pick['path'], 'mime' => $pick['mime'], 'name' => $name, 'inline' => true,
            'headers' => ['X-Video-Variant' => $pick['variant']]]];
    }
    if ($probe === null || $probe['vcodec'] === '' || !(tools_detect()['ffmpeg'] ?? null)) {
        return api_ok(['status' => 'unsupported'], 409);
    }
    $type = $quality === 'original' ? 'transcode' : 'proxy';
    if (!video_job_pending($type, $sha) && video_job_last($type, $sha) === 'failed') {
        return api_ok(['status' => 'failed'], 409);
    }
    if ($type === 'transcode') {
        video_transcode_enqueue($sha);
    } else {
        video_stream_enqueue($sha);
    }
    return api_ok(['status' => 'transcoding'], 202);
}

/**
 * GET nodes/{id}/video/info — oynatıcı için durum (dosya göndermez):
 * {auto, original: proxy|web|faststart|original|null (hazır değilse null), proxy: ready|pending|failed|not_needed|none,
 *  playable, width, height, duration, vcodec}
 */
function api_node_video_info(array $user, string $id): array
{
    [$n, $sha] = video_node($user, $id);
    $probe = video_probe_get($sha);
    $auto = video_pick($sha, $probe, 'auto', (string) $n['mime']);
    $orig = video_pick($sha, $probe, 'original', (string) $n['mime']);
    $proxy = match (true) {
        video_ready(video_proxy_path($sha)) !== null => 'ready',
        $probe === null || !video_proxy_wanted($sha, $probe) => 'not_needed',
        video_job_pending('proxy', $sha) => 'pending',
        video_job_last('proxy', $sha) === 'failed' => 'failed',
        default => 'none',
    };
    return api_ok([
        'auto' => $auto['variant'] ?? null,
        'original' => $orig['variant'] ?? null,
        'proxy' => $proxy,
        'playable' => $probe !== null ? (bool) $probe['playable'] : null,
        'width' => isset($probe['width']) ? (int) $probe['width'] : null,
        'height' => isset($probe['height']) ? (int) $probe['height'] : null,
        'duration' => isset($probe['duration']) ? (float) $probe['duration'] : null,
        'vcodec' => $probe['vcodec'] ?? null,
    ]);
}
