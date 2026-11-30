<?php
/**
 * OwnFiles — güvenli dosya sunumu (HTTP Range; satır içi yalnız güvenli türler).
 */
declare(strict_types=1);

/** Range başlığına göre yanıt planı. Çoklu aralık desteklenmez (tamamı gönderilir). */
function serve_plan(int $size, ?string $range): array
{
    $full = ['status' => 200, 'start' => 0, 'end' => max(0, $size - 1), 'length' => $size, 'total' => $size];
    if ($range === null || $range === '' || !preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m)) {
        return $full;
    }
    if ($m[1] === '' && $m[2] === '') {
        return $full;
    }
    if ($m[1] === '') {
        $len = min((int) $m[2], $size);
        $start = $size - $len;
        $end = $size - 1;
    } else {
        $start = (int) $m[1];
        $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
    }
    if ($start >= $size || $start > $end) {
        return ['status' => 416, 'start' => 0, 'end' => 0, 'length' => 0, 'total' => $size];
    }
    return ['status' => 206, 'start' => $start, 'end' => $end, 'length' => $end - $start + 1, 'total' => $size];
}

/** Dosyanın [start, end] aralığını çıktıya akıtır. */
function serve_stream(string $path, int $start, int $end): void
{
    $fh = fopen($path, 'rb');
    if ($fh === false) {
        return;
    }
    fseek($fh, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($fh)) {
        $buf = fread($fh, (int) min(1048576, $left));
        if ($buf === false || $buf === '') {
            break;
        }
        echo $buf;
        $left -= strlen($buf);
        if (!defined('OF_TESTING')) {
            flush();
        }
    }
    fclose($fh);
}


/** Satır içi gösterilebilen türler; diğer her şey ek (attachment) olarak iner. */
const SERVE_INLINE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/heic', 'image/heif', 'image/bmp', 'application/pdf'];
/** Satır içinde düz metin (text/plain) olarak gösterilen türler. */
const SERVE_TEXT_TYPES = ['text/plain', 'text/markdown', 'text/csv', 'text/css', 'application/json'];

/** Bir dosya yanıtının güvenlik ve içerik başlıkları. */
function serve_headers(string $mime, string $name, bool $inlineWanted): array
{
    $isMedia = str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/');
    $isText = in_array($mime, SERVE_TEXT_TYPES, true);
    $inline = $inlineWanted && ($isMedia || $isText || in_array($mime, SERVE_INLINE_TYPES, true));
    if ($isText) {
        $type = 'text/plain; charset=utf-8';
    } elseif ($inline || $isMedia || in_array($mime, SERVE_INLINE_TYPES, true)) {
        $type = $mime;
    } else {
        $type = 'application/octet-stream';
    }
    $tr = class_exists('Transliterator') ? Transliterator::create('Any-Latin; Latin-ASCII') : null;
    $ascii = preg_replace('/[^A-Za-z0-9 ._()-]/', '_', $tr ? (string) $tr->transliterate($name) : $name) ?: 'file';
    return [
        'Content-Type' => $type,
        'Content-Disposition' => ($inline ? 'inline' : 'attachment') . "; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($name),
        'X-Content-Type-Options' => 'nosniff',
        // Tarayıcıların PDF görüntüleyicisi sandbox altında açılmaz; PDF betik çalıştıramayan kendi görüntüleyicisinde açılır.
        'Content-Security-Policy' => ($mime === 'application/pdf' && $inline ? '' : 'sandbox; ') . "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'",
        'Cache-Control' => 'private, max-age=0, must-revalidate',
        'Referrer-Policy' => 'no-referrer',
    ];
}

/** Dosyayı güvenli başlıklarla gönderir (Range, ETag) ve çıkar. */
function serve_file(string $path, string $mime, string $name, bool $inline): never
{
    $size = (int) filesize($path);
    $etag = '"' . dechex($size) . '-' . substr(hash('crc32b', $path . filemtime($path)), 0, 8) . '"';
    $headers = serve_headers($mime, $name, $inline);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header_remove('Content-Security-Policy');
    foreach ($headers as $k => $v) {
        header("$k: $v");
    }
    header('ETag: ' . $etag);
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    $plan = serve_plan($size, $_SERVER['HTTP_RANGE'] ?? null);
    http_response_code($plan['status']);
    header('Accept-Ranges: bytes');
    if ($plan['status'] === 416) {
        header('Content-Range: bytes */' . $size);
        exit;
    }
    header('Content-Length: ' . $plan['length']);
    if ($plan['status'] === 206) {
        header(sprintf('Content-Range: bytes %d-%d/%d', $plan['start'], $plan['end'], $size));
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD' && $plan['length'] > 0) {
        @set_time_limit(0);
        serve_stream($path, $plan['start'], $plan['end']);
    }
    exit;
}
