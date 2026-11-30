<?php
/**
 * OwnFiles — önizlemeler (iş kuyruğu). Türevler içeriğe bağlıdır (derived/<tür>/aa/<sha256>.<uz>) ve
 * aynı içeriği kullanan tüm dosyalar/sürümler paylaşır. Araç yoksa iş "skipped" olur.
 *   thumb: 360 px (resim: vips → GD; video: ffmpeg karesi; pdf/office: pdftoppm ilk sayfa)
 *   pdf:   Office belgelerinin PDF hali (soffice, zaman aşımlı, mümkünse ağsız)
 *   video: tarayıcıda oynatılamayan videoların H.264 MP4 kopyası (video.php, ayrı 'transcode' işi)
 */
declare(strict_types=1);

const THUMB_EDGE = 360;
const OFFICE_TIMEOUT = 120;
const OFFICE_MIMES = [
    'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'application/vnd.oasis.opendocument.text', 'application/vnd.oasis.opendocument.spreadsheet',
    'application/vnd.oasis.opendocument.presentation', 'application/rtf',
];

/** image | video | pdf | office | text | null */
function preview_kind(string $mime, string $name): ?string
{
    if ($mime === 'image/svg+xml') {
        return null;
    }
    if (str_starts_with($mime, 'image/')) {
        return 'image';
    }
    if (str_starts_with($mime, 'video/')) {
        return 'video';
    }
    if ($mime === 'application/pdf') {
        return 'pdf';
    }
    if (in_array($mime, OFFICE_MIMES, true)) {
        return 'office';
    }
    if (in_array($mime, SERVE_TEXT_TYPES, true) || str_starts_with($mime, 'text/') && $mime !== 'text/html') {
        return 'text';
    }
    return null;
}

/** Türevin diskteki yolu; yoksa null. */
function derived_find(string $sha256, string $variant): ?string
{
    foreach (match ($variant) { 'pdf' => ['pdf'], 'video' => ['mp4'], default => ['webp', 'jpg'] } as $ext) {
        $p = derived_path($sha256, $variant, $ext);
        if (is_file($p) && filesize($p) > 0) {
            return $p;
        }
    }
    return null;
}

function preview_status(string $sha256, string $variant): string
{
    return derived_find($sha256, $variant) !== null ? 'ready' : 'none';
}

function preview_enqueue(string $sha256, string $mime, string $name): void
{
    $kind = preview_kind($mime, $name);
    if ($kind === null || $kind === 'text' || derived_find($sha256, 'thumb') !== null) {
        return;
    }
    $queued = db_val("SELECT 1 FROM jobs WHERE type IN ('preview','office') AND status IN ('queued','running') AND payload LIKE ? LIMIT 1", ['%"' . $sha256 . '"%']);
    if ($queued === null) {
        // Office dönüşümleri ayrı, ağsız işçide (ownfiles-office.service, PrivateNetwork=yes) çalışır.
        job_enqueue($kind === 'office' ? 'office' : 'preview', ['sha256' => $sha256, 'kind' => $kind, 'ext' => strtolower((string) pathinfo($name, PATHINFO_EXTENSION))], 6);
    }
}

function job_preview(array $p): string
{
    $sha = (string) ($p['sha256'] ?? '');
    $src = is_sha256($sha) ? blob_path($sha) : '';
    if ($src === '' || !is_file($src)) {
        return 'skipped';
    }
    $kind = (string) ($p['kind'] ?? '');
    $ok = match ($kind) {
        'image' => preview_image($src, $sha),
        'video' => preview_video($src, $sha),
        'pdf' => preview_pdf_thumb($src, $sha),
        'office' => preview_office($src, $sha, (string) ($p['ext'] ?? 'docx')),
        default => false,
    };
    if ($kind === 'video') {
        video_after_preview($sha); // tarayıcıda oynatılamıyorsa web kopyası işi (video.php)
    }
    return $ok ? 'done' : 'skipped';
}

function preview_dest(string $sha, string $variant, string $ext): string
{
    $dest = derived_path($sha, $variant, $ext);
    @mkdir(dirname($dest), 0750, true);
    return $dest;
}

function preview_image(string $src, string $sha): bool
{
    $t = tools_detect();
    if ($t['vipsthumbnail'] ?? null) {
        $dest = preview_dest($sha, 'thumb', 'webp');
        $r = tool_run([$t['vipsthumbnail'], $src, '--size', THUMB_EDGE . 'x' . THUMB_EDGE, '-o', $dest . '[Q=80]'], 120);
        if ($r['code'] === 0 && is_file($dest) && filesize($dest) > 0) {
            return true;
        }
        @unlink($dest);
    }
    return ($t['gd'] ?? false) ? preview_gd_resize($src, $sha) : false;
}

/** GD ile küçültme (JPEG/PNG/GIF/WebP). */
function preview_gd_resize(string $src, string $sha): bool
{
    $info = @getimagesize($src);
    if ($info === false || $info[0] < 1 || $info[1] < 1) {
        return false;
    }
    $im = match ($info[2]) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($src),
        IMAGETYPE_PNG => @imagecreatefrompng($src),
        IMAGETYPE_GIF => @imagecreatefromgif($src),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false,
        default => false,
    };
    if ($im === false) {
        return false;
    }
    $scale = min(1, THUMB_EDGE / max($info[0], $info[1]));
    $w = max(1, (int) round($info[0] * $scale));
    $h = max(1, (int) round($info[1] * $scale));
    $out = imagecreatetruecolor($w, $h);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagecopyresampled($out, $im, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
    $webp = function_exists('imagewebp');
    $dest = preview_dest($sha, 'thumb', $webp ? 'webp' : 'jpg');
    $ok = $webp ? imagewebp($out, $dest, 80) : imagejpeg($out, $dest, 82);
    return $ok && filesize($dest) > 0;
}

function preview_video(string $src, string $sha): bool
{
    $ff = tools_detect()['ffmpeg'] ?? null;
    if (!$ff) {
        return false;
    }
    $dest = preview_dest($sha, 'thumb', 'jpg');
    foreach (['1', '0'] as $ss) {
        $r = tool_run([$ff, '-v', 'error', '-y', '-ss', $ss, '-i', $src, '-frames:v', '1', '-vf', 'scale=' . THUMB_EDGE . ':' . THUMB_EDGE . ':force_original_aspect_ratio=decrease', $dest], 120);
        if ($r['code'] === 0 && is_file($dest) && filesize($dest) > 0) {
            return true;
        }
    }
    @unlink($dest);
    return false;
}

function preview_pdf_thumb(string $pdf, string $sha): bool
{
    $bin = tools_detect()['pdftoppm'] ?? null;
    if (!$bin) {
        return false;
    }
    $dest = preview_dest($sha, 'thumb', 'jpg');
    $prefix = substr($dest, 0, -4);
    $r = tool_run([$bin, '-f', '1', '-l', '1', '-scale-to', (string) THUMB_EDGE, '-jpeg', '-singlefile', $pdf, $prefix], 120);
    return $r['code'] === 0 && is_file($dest) && filesize($dest) > 0;
}

/** Office → PDF (soffice). Ayrı HOME ve geçici klasör; mümkünse ağ ad alanı olmadan (unshare -rn). */
function preview_office(string $src, string $sha, string $ext): bool
{
    $t = tools_detect();
    if (!($t['soffice'] ?? null)) {
        return false;
    }
    $ext = preg_match('/^[a-z0-9]{1,5}$/', $ext) ? $ext : 'docx';
    $work = storage_path('tmp') . '/lo-' . bin2hex(random_bytes(6));
    @mkdir("$work/home", 0700, true);
    @mkdir("$work/out", 0700, true);
    $in = "$work/input.$ext";
    copy($src, $in);
    // Ağ yalıtımı işçi biriminden gelir (ownfiles-office.service: PrivateNetwork=yes). Ağsız değilse çalışmaz.
    if (!office_sandboxed()) {
        app_log('preview', 'Office dönüşümü atlandı: ağsız işçi değil (ownfiles-office.service)');
        preview_rrmdir($work);
        return false;
    }
    $cmd = [$t['soffice'], '-env:UserInstallation=file://' . "$work/home", '--headless', '--norestore', '--nolockcheck', '--convert-to', 'pdf', '--outdir', "$work/out", $in];
    $r = tool_run($cmd, OFFICE_TIMEOUT);
    $ok = $r['code'] === 0 && is_file("$work/out/input.pdf") && filesize("$work/out/input.pdf") > 0;
    if (!$ok) {
        app_log('preview', 'soffice başarısız (' . $r['code'] . '): ' . mb_substr($r['err'], 0, 300));
    }
    if ($ok) {
        $pdf = preview_dest($sha, 'pdf', 'pdf');
        rename("$work/out/input.pdf", $pdf);
        preview_pdf_thumb($pdf, $sha);
    }
    preview_rrmdir($work);
    return $ok;
}

/** Bu süreç ağsız mı? (yalnız loopback arayüzü; testlerde OF_OFFICE_SANDBOX_OK=1) */
function office_sandboxed(): bool
{
    if (getenv('OF_OFFICE_SANDBOX_OK') === '1') {
        return true;
    }
    $ifs = @scandir('/sys/class/net') ?: [];
    $ifs = array_values(array_diff($ifs, ['.', '..', 'lo']));
    return getenv('OF_OFFICE_WORKER') === '1' && $ifs === [];
}

function job_office(array $p): string
{
    return job_preview($p);
}

function preview_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}
