<?php
/**
 * OwnFiles — dosyanın KENDİ tarihi (içerik tarihi). Kopyalandığı/yüklendiği gün değil; fotoğrafın çekildiği,
 * videonun kaydedildiği, belgenin oluşturulduğu an. Öncelik sırası (nodes.content_date_source):
 *   exif     fotoğraf EXIF DateTimeOriginal (+OffsetTimeOriginal; HEIC dahil): exiftool → PHP exif → yerleşik TIFF ayrıştırıcı → ffprobe
 *   video    ffprobe com.apple.quicktime.creationdate → format/akış creation_time
 *   pdf      /CreationDate (pdfinfo varsa o, yoksa dosyadan; XMP xmp:CreateDate)
 *   office   docProps/core.xml dcterms:created (OOXML) · meta.xml meta:creation-date (ODF)
 *   filename dosya adındaki tarih (FILE220308-184825, IMG_20220308_184825, 2022-03-08 18.48.25; VID-20220308-WA0001 → yerel öğlen)
 *   client   istemcinin bildirdiği özgün değiştirilme zamanı (uploads.modified_at → file_versions.client_modified_at)
 *   upload   güncel sürümün yüklendiği an
 * İçerikten çıkarılan tarih içeriğe bağlıdır (content_meta, sha256 başına bir kez; kopyalar ve aynı içerikli sürümler paylaşır)
 * ve 'meta' işiyle çıkarılır. Saat dilimi olmayan tarihler yerel saat sayılır (config dates.timezone, varsayılan Europe/Istanbul).
 * Tüm zamanlar UTC 'Y-m-d H:i:s'. Dış araçlar kabuksuz (tool_run) ve yalnız blob yoluyla çalışır.
 */
declare(strict_types=1);

const CDATE_SOURCES = ['exif', 'video', 'pdf', 'office', 'filename', 'client', 'upload'];
const CDATE_MIN_YEAR = 1971; // 1970-01-01 / 1904 (QuickTime sıfırı) gibi boş değerler tarih sayılmaz
const CDATE_READ_BYTES = 2097152; // PDF/HEIC başı ve sonu (2 MB)

function cdate_tz(): DateTimeZone
{
    try {
        return new DateTimeZone((string) (config('dates.timezone') ?: 'Europe/Istanbul'));
    } catch (Throwable $e) {
        return new DateTimeZone('Europe/Istanbul');
    }
}

/** Makul bir an mı (1971 ile yarın arası)? UTC 'Y-m-d H:i:s' ya da null. */
function cdate_sane(?DateTimeImmutable $d): ?string
{
    if ($d === null) {
        return null;
    }
    $utc = $d->setTimezone(new DateTimeZone('UTC'));
    if ((int) $utc->format('Y') < CDATE_MIN_YEAR || $utc->getTimestamp() > time() + 86400) {
        return null;
    }
    return $utc->format('Y-m-d H:i:s');
}

/** Bileşenlerden yerel (ya da verilen ofsetli) an; geçersiz tarih/saat null. */
function cdate_make(int $y, int $mo, int $d, int $h, int $mi, int $s, ?string $offset = null): ?string
{
    if (!checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $s > 60) {
        return null;
    }
    try {
        $tz = $offset !== null ? new DateTimeZone($offset) : cdate_tz();
    } catch (Throwable $e) {
        $tz = cdate_tz();
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, min($s, 59)), $tz);
    return cdate_sane($dt ?: null);
}

/** "+03:00", "+0300", "+03", "Z" → DateTimeZone'un anladığı ofset; değilse null. */
function cdate_offset(?string $o): ?string
{
    $o = trim((string) $o);
    if ($o === 'Z') {
        return '+00:00';
    }
    if (preg_match('/^([+-])(\d{2}):?(\d{2})?$/', $o, $m)) {
        return $m[1] . $m[2] . ':' . ($m[3] ?? '00');
    }
    return null;
}

/** EXIF biçimi "2022:03:08 18:48:25" (+ isteğe bağlı ofset). Ofset yoksa yerel saat. */
function cdate_from_exif_string(?string $s, ?string $offset = null): ?string
{
    if ($s === null || !preg_match('/^(\d{4})[:\-](\d{2})[:\-](\d{2})[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d+)?\s*(Z|[+-]\d{2}:?\d{2})?/', trim($s), $m)) {
        return null;
    }
    $off = cdate_offset($m[7] ?? null) ?? cdate_offset($offset);
    return cdate_make((int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6], $off);
}

/** ISO-8601 (ofsetli ya da ofsetsiz → yerel). */
function cdate_from_iso(?string $s): ?string
{
    $s = trim((string) $s);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?(?:[.,]\d+)?)?\s*(Z|[+-]\d{2}(?::?\d{2})?)?$/', $s, $m)) {
        return null;
    }
    $g = fn(int $i, int $def) => ($m[$i] ?? '') === '' ? $def : (int) $m[$i];
    $timeless = ($m[4] ?? '') === '';
    return cdate_make((int) $m[1], (int) $m[2], (int) $m[3], $g(4, 12), $g(5, 0), $g(6, 0), $timeless ? null : cdate_offset($m[7] ?? null));
}

/**
 * Dosya adındaki tarih. Saatli kalıplar yerel saat; yalnız tarih içerenler (VID-20220308-WA0001) yerel öğlen.
 */
function cdate_from_filename(string $name): ?string
{
    $base = (string) pathinfo($name, PATHINFO_FILENAME);
    $maxY = (int) gmdate('Y') + 1;
    $okY = fn(int $y) => $y >= 1990 && $y <= $maxY;
    // 20220308_184825 · IMG_20220308_184825 · PXL_20220308_184825123 · 2022-03-08 18.48.25 · 2022-03-08_18-48-25 · Screenshot_2022-03-08-18-48-25
    if (preg_match('/(?<!\d)(\d{4})([-_.]?)(\d{2})\2(\d{2})[ _T-]{1,3}(\d{2})([-_.:h]?)(\d{2})\6(\d{2})/', $base, $m) && $okY((int) $m[1])) {
        $r = cdate_make((int) $m[1], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[7], (int) $m[8]);
        if ($r !== null) {
            return $r;
        }
    }
    // Araç kamerası: FILE220308-184825-024315 (yyMMdd-HHmmss)
    if (preg_match('/(?<!\d)(\d{2})(\d{2})(\d{2})[-_](\d{2})(\d{2})(\d{2})(?!\d)/', $base, $m)) {
        $r = cdate_make(2000 + (int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6]);
        if ($r !== null) {
            return $r;
        }
    }
    // Yalnız tarih: VID-20220308-WA0001 · 2022-03-08 · 2022_03_08 → yerel öğlen
    if (preg_match('/(?<!\d)(\d{4})([-_.]?)(\d{2})\2(\d{2})(?!\d)/', $base, $m) && $okY((int) $m[1])) {
        return cdate_make((int) $m[1], (int) $m[3], (int) $m[4], 12, 0, 0);
    }
    return null;
}

/* ------------------------------------------------------------------ EXIF (TIFF) ayrıştırıcı */

/**
 * TIFF/EXIF baytlarından tarih: Exif IFD'deki DateTimeOriginal (0x9003) + OffsetTimeOriginal (0x9011),
 * yoksa DateTimeDigitized (0x9004) + OffsetTimeDigitized (0x9012). @return string|null UTC
 */
function cdate_from_tiff(string $t): ?string
{
    $len = strlen($t);
    if ($len < 8) {
        return null;
    }
    $bo = substr($t, 0, 2);
    if ($bo !== 'II' && $bo !== 'MM') {
        return null;
    }
    $le = $bo === 'II';
    $u16 = function (int $o) use ($t, $le, $len): ?int {
        return $o + 2 <= $len ? unpack($le ? 'v' : 'n', substr($t, $o, 2))[1] : null;
    };
    $u32 = function (int $o) use ($t, $le, $len): ?int {
        return $o + 4 <= $len ? unpack($le ? 'V' : 'N', substr($t, $o, 4))[1] : null;
    };
    $ifd = function (int $off) use ($t, $u16, $u32, $len): array {
        $out = [];
        $n = $u16($off);
        if ($n === null || $n > 500) {
            return [];
        }
        for ($i = 0; $i < $n; $i++) {
            $e = $off + 2 + $i * 12;
            $tag = $u16($e);
            $type = $u16($e + 2);
            $count = $u32($e + 4);
            if ($tag === null || $type === null || $count === null) {
                break;
            }
            if ($type === 2) { // ASCII
                $vo = $count <= 4 ? $e + 8 : (int) $u32($e + 8);
                $out[$tag] = $vo + $count <= $len ? rtrim(substr($t, $vo, $count), "\0 ") : null;
            } elseif ($type === 4 || $type === 13) { // LONG / IFD
                $out[$tag] = $u32($e + 8);
            }
        }
        return $out;
    };
    $ifd0 = $ifd((int) $u32(4));
    $exifOff = $ifd0[0x8769] ?? null;
    $exif = is_int($exifOff) && $exifOff > 0 && $exifOff < $len ? $ifd($exifOff) : [];
    foreach ([[0x9003, 0x9011], [0x9004, 0x9012]] as [$dt, $of]) {
        $r = cdate_from_exif_string($exif[$dt] ?? null, $exif[$of] ?? null);
        if ($r !== null) {
            return $r;
        }
    }
    return null;
}

/** Dosyanın başında/sonunda "Exif\0\0" + TIFF başlığını arar (JPEG APP1, HEIC/AVIF Exif öğesi, PNG eXIf). */
function cdate_scan_exif(string $path): ?string
{
    $size = (int) @filesize($path);
    $h = @fopen($path, 'rb');
    if ($h === false) {
        return null;
    }
    $chunks = [(string) fread($h, CDATE_READ_BYTES)];
    if ($size > CDATE_READ_BYTES) {
        fseek($h, max(CDATE_READ_BYTES, $size - CDATE_READ_BYTES));
        $chunks[] = (string) fread($h, CDATE_READ_BYTES);
    }
    fclose($h);
    foreach ($chunks as $buf) {
        $pos = 0;
        while (($p = strpos($buf, "Exif\0\0", $pos)) !== false) {
            $tiff = substr($buf, $p + 6, 262144);
            if (str_starts_with($tiff, "II*\0") || str_starts_with($tiff, "MM\0*")) {
                $r = cdate_from_tiff($tiff);
                if ($r !== null) {
                    return $r;
                }
            }
            $pos = $p + 6;
        }
    }
    return null;
}

/* ------------------------------------------------------------------ türe göre çıkarma */

/** ffprobe etiketleri (format + akışlar), küçük harf anahtarlarla. */
function cdate_ffprobe_tags(string $path): array
{
    $bin = tools_detect()['ffprobe'] ?? null;
    if (!$bin) {
        return [];
    }
    $r = tool_run([$bin, '-v', 'error', '-show_entries', 'format_tags:stream_tags', '-of', 'json', $path], 60);
    $j = $r['code'] === 0 ? json_decode($r['out'], true) : null;
    $tags = [];
    foreach (array_merge([(array) ($j['format']['tags'] ?? [])], array_map(fn($s) => (array) ($s['tags'] ?? []), (array) ($j['streams'] ?? []))) as $set) {
        foreach ($set as $k => $v) {
            $k = strtolower((string) $k);
            if (!isset($tags[$k]) && is_scalar($v)) {
                $tags[$k] = (string) $v;
            }
        }
    }
    return $tags;
}

function cdate_extract_image(string $path): ?string
{
    $t = tools_detect();
    if ($t['exiftool'] ?? null) {
        $r = tool_run([$t['exiftool'], '-j', '-DateTimeOriginal', '-OffsetTimeOriginal', '-CreateDate', '-OffsetTimeDigitized', $path], 60);
        $j = $r['code'] === 0 ? (json_decode($r['out'], true)[0] ?? null) : null;
        if (is_array($j)) {
            $d = cdate_from_exif_string(isset($j['DateTimeOriginal']) ? (string) $j['DateTimeOriginal'] : null, isset($j['OffsetTimeOriginal']) ? (string) $j['OffsetTimeOriginal'] : null)
                ?? cdate_from_exif_string(isset($j['CreateDate']) ? (string) $j['CreateDate'] : null, isset($j['OffsetTimeDigitized']) ? (string) $j['OffsetTimeDigitized'] : null);
            if ($d !== null) {
                return $d;
            }
        }
    }
    if (function_exists('exif_read_data')) {
        $type = @exif_imagetype($path);
        if (in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM], true)) {
            $e = @exif_read_data($path, 'EXIF');
            if (is_array($e)) {
                $d = cdate_from_exif_string($e['DateTimeOriginal'] ?? null, $e['OffsetTimeOriginal'] ?? ($e['UndefinedTag:0x9011'] ?? null))
                    ?? cdate_from_exif_string($e['DateTimeDigitized'] ?? null, $e['OffsetTimeDigitized'] ?? ($e['UndefinedTag:0x9012'] ?? null));
                if ($d !== null) {
                    return $d;
                }
            }
        }
    }
    $d = cdate_scan_exif($path);
    if ($d !== null) {
        return $d;
    }
    $tags = cdate_ffprobe_tags($path);
    return cdate_from_exif_string($tags['datetimeoriginal'] ?? null) ?? cdate_from_iso($tags['creation_time'] ?? null);
}

function cdate_extract_video(string $path): ?string
{
    $tags = cdate_ffprobe_tags($path);
    foreach (['com.apple.quicktime.creationdate', 'creation_time', 'date'] as $k) {
        $d = cdate_from_iso($tags[$k] ?? null);
        if ($d !== null) {
            return $d;
        }
    }
    return null;
}

/** PDF tarih dizesi: D:YYYYMMDDHHmmSSOHH'mm' (parçalar isteğe bağlı). */
function cdate_from_pdf_string(string $s): ?string
{
    if (!preg_match("/^(?:D:)?(\d{4})(\d{2})?(\d{2})?(\d{2})?(\d{2})?(\d{2})?\s*(Z|[+-]\d{2}'?(?:\d{2}'?)?)?/", trim($s), $m)) {
        return null;
    }
    $off = null;
    if (!empty($m[7])) {
        $o = str_replace("'", '', $m[7]);
        $off = cdate_offset($o === 'Z' ? 'Z' : (strlen($o) === 3 ? $o . '00' : $o));
    }
    $g = fn(int $i, int $def) => ($m[$i] ?? '') === '' ? $def : (int) $m[$i];
    return cdate_make((int) $m[1], $g(2, 1), $g(3, 1), $g(4, 0), $g(5, 0), $g(6, 0), $off);
}

function cdate_extract_pdf(string $path): ?string
{
    $t = tools_detect();
    if ($t['pdfinfo'] ?? null) {
        $r = tool_run([$t['pdfinfo'], '-isodates', $path], 60);
        if ($r['code'] === 0 && preg_match('/^CreationDate:\s*(\S+)/m', $r['out'], $m)) {
            $d = cdate_from_iso($m[1]);
            if ($d !== null) {
                return $d;
            }
        }
    }
    $size = (int) @filesize($path);
    $h = @fopen($path, 'rb');
    if ($h === false) {
        return null;
    }
    $buf = (string) fread($h, CDATE_READ_BYTES);
    if ($size > CDATE_READ_BYTES) {
        fseek($h, max(CDATE_READ_BYTES, $size - CDATE_READ_BYTES));
        $buf .= (string) fread($h, CDATE_READ_BYTES);
    }
    fclose($h);
    if (preg_match('/\/CreationDate\s*\(\s*([^)]{4,40})\)/', $buf, $m)) {
        $d = cdate_from_pdf_string($m[1]);
        if ($d !== null) {
            return $d;
        }
    }
    if (preg_match('/<xmp:CreateDate>\s*([^<]+)<|xmp:CreateDate="([^"]+)"/', $buf, $m)) {
        return cdate_from_iso(($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? ''));
    }
    return null;
}

function cdate_extract_office(string $path): ?string
{
    if (!class_exists('ZipArchive')) {
        return null;
    }
    $z = new ZipArchive();
    if ($z->open($path, ZipArchive::RDONLY) !== true) {
        return null;
    }
    try {
        foreach (['docProps/core.xml' => '/<dcterms:created[^>]*>\s*([^<]+)</', 'meta.xml' => '/<meta:creation-date>\s*([^<]+)</'] as $entry => $re) {
            $st = $z->statName($entry);
            if ($st === false || $st['size'] > 1048576) {
                continue;
            }
            $xml = (string) $z->getFromName($entry);
            if (preg_match($re, $xml, $m)) {
                $d = cdate_from_iso($m[1]);
                if ($d !== null) {
                    return $d;
                }
            }
        }
    } finally {
        $z->close();
    }
    return null;
}

/** İçerikten çıkarılabilecek tür: exif | video | pdf | office | null. */
function cdate_kind(string $mime, string $name): ?string
{
    $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    if (str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml') {
        return 'exif';
    }
    if (str_starts_with($mime, 'video/')) {
        return 'video';
    }
    if ($mime === 'application/pdf') {
        return 'pdf';
    }
    if (in_array($ext, ['docx', 'xlsx', 'pptx', 'docm', 'xlsm', 'pptm', 'odt', 'ods', 'odp'], true)) {
        return 'office';
    }
    return null;
}

/** @return array{date:?string, source:?string} */
function cdate_extract(string $path, string $kind): array
{
    if (!is_file($path)) {
        return ['date' => null, 'source' => null];
    }
    $d = match ($kind) {
        'exif' => cdate_extract_image($path),
        'video' => cdate_extract_video($path),
        'pdf' => cdate_extract_pdf($path),
        'office' => cdate_extract_office($path),
        default => null,
    };
    return ['date' => $d, 'source' => $d !== null ? $kind : null];
}

/* ------------------------------------------------------------------ düğüm tarihi */

/** İçerik üst verisi satırı ya da null (henüz çıkarılmadı). */
function content_meta_get(string $sha): ?array
{
    return db_row('SELECT * FROM content_meta WHERE sha256 = ?', [$sha]);
}

/**
 * Düğümün tarihini öncelik sırasına göre yeniden hesaplar ve yazar (sürüm/updated_at değişmez).
 * Klasör ve kısayolda bir şey yapmaz. @return array{date:?string,source:?string}
 */
function node_date_resolve(string $nodeId): array
{
    $n = db_row("SELECT n.id, n.kind, n.name, v.blob_sha256, v.client_modified_at, v.created_at AS v_created
                 FROM nodes n LEFT JOIN file_versions v ON v.id = n.current_version_id WHERE n.id = ?", [$nodeId]);
    if ($n === null || $n['kind'] !== 'file') {
        return ['date' => null, 'source' => null];
    }
    $meta = $n['blob_sha256'] !== null ? content_meta_get((string) $n['blob_sha256']) : null;
    [$date, $src] = match (true) {
        $meta !== null && $meta['taken_at'] !== null => [$meta['taken_at'], (string) $meta['source']],
        ($f = cdate_from_filename((string) $n['name'])) !== null => [$f, 'filename'],
        $n['client_modified_at'] !== null => [$n['client_modified_at'], 'client'],
        default => [$n['v_created'], $n['v_created'] !== null ? 'upload' : null],
    };
    db_exec('UPDATE nodes SET content_date = ?, content_date_source = ? WHERE id = ?', [$date, $src, $nodeId]);
    return ['date' => $date, 'source' => $src];
}

/** İçerik için üst veri işi koyar (çıkarılabilir türse, henüz çıkarılmadıysa ve kuyrukta değilse). Kondu mu? */
function meta_enqueue(string $sha, string $mime, string $name): bool
{
    $kind = cdate_kind($mime, $name);
    if ($kind === null || !is_sha256($sha) || content_meta_get($sha) !== null) {
        return false;
    }
    if (db_val("SELECT 1 FROM jobs WHERE type = 'meta' AND status IN ('queued','running') AND payload LIKE ? LIMIT 1", ['%"' . $sha . '"%']) !== null) {
        return false;
    }
    job_enqueue('meta', ['sha256' => $sha, 'kind' => $kind], 4);
    return true;
}

/** Bir dosya yazıldıktan sonra (yeni dosya / yeni sürüm / geri yükleme / kopya): tarihi hesapla, gerekirse iş koy. */
function node_date_after_write(string $nodeId): void
{
    node_date_resolve($nodeId);
    $n = db_row('SELECT n.name, n.mime, v.blob_sha256 FROM nodes n JOIN file_versions v ON v.id = n.current_version_id WHERE n.id = ?', [$nodeId]);
    if ($n !== null) {
        meta_enqueue((string) $n['blob_sha256'], (string) $n['mime'], (string) $n['name']);
    }
}

/** İş: içerikten tarihi çıkarır, content_meta'ya yazar ve bu içeriği kullanan tüm düğümlerin tarihini günceller. */
function job_meta(array $p): string
{
    $sha = (string) ($p['sha256'] ?? '');
    $kind = (string) ($p['kind'] ?? '');
    if (!is_sha256($sha) || !in_array($kind, ['exif', 'video', 'pdf', 'office'], true) || !is_file(blob_path($sha))) {
        return 'skipped';
    }
    if (content_meta_get($sha) === null) {
        $r = cdate_extract(blob_path($sha), $kind);
        db_exec('INSERT INTO content_meta (sha256, taken_at, source, extracted_at) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE taken_at = VALUES(taken_at), source = VALUES(source), extracted_at = VALUES(extracted_at)',
            [$sha, $r['date'], $r['source'], now_utc()]);
    }
    foreach (db_all('SELECT n.id FROM nodes n JOIN file_versions v ON v.id = n.current_version_id WHERE v.blob_sha256 = ?', [$sha]) as $n) {
        node_date_resolve((string) $n['id']);
    }
    return 'done';
}

/**
 * Var olan dosyalar: tarihi hiç hesaplanmamışları hesaplar ve içerikten çıkarılmamış içerikler için 'meta' işi koyar.
 * $dryRun: yalnız sayar. @return array{files:int,resolved:int,queued:int,pending:int}
 */
function dates_backfill(bool $dryRun = false): array
{
    $out = ['files' => 0, 'resolved' => 0, 'queued' => 0, 'pending' => 0];
    $after = '';
    do {
        $rows = db_all("SELECT n.id, n.name, n.mime, n.content_date_source, v.blob_sha256 AS sha FROM nodes n
                        JOIN file_versions v ON v.id = n.current_version_id
                        WHERE n.kind = 'file' AND n.id > ? ORDER BY n.id LIMIT 1000", [$after]);
        foreach ($rows as $r) {
            $after = (string) $r['id'];
            $out['files']++;
            if ($r['content_date_source'] === null) {
                $out['resolved']++;
                if (!$dryRun) {
                    node_date_resolve((string) $r['id']);
                }
            }
            $sha = (string) $r['sha'];
            if (cdate_kind((string) $r['mime'], (string) $r['name']) === null || content_meta_get($sha) !== null) {
                continue;
            }
            if ($dryRun) {
                $out['queued']++;
            } elseif (meta_enqueue($sha, (string) $r['mime'], (string) $r['name'])) {
                $out['queued']++;
            } else {
                $out['pending']++;
            }
        }
    } while (count($rows) === 1000);
    return $out;
}
