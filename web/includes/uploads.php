<?php
/**
 * OwnFiles — parçalı, kaldığı yerden sürdürülebilir yükleme (50 MB parçalar).
 * Akış: upload_start → upload_chunk (offset) … → upload_complete → file_put.
 */
declare(strict_types=1);

const UPLOAD_CHUNK_SIZE = 52428800; // 50 MB
const UPLOAD_TTL = 172800;          // 48 saat
const UPLOAD_MAX_SIZE = 107374182400; // 100 GB

function upload_file(string $id): string
{
    return storage_path('uploads') . '/' . $id . '.part';
}

function upload_row(string $id, int $userId): array
{
    $row = is_uuid($id) ? db_row('SELECT * FROM uploads WHERE id = ? AND user_id = ?', [$id, $userId]) : null;
    if ($row === null) {
        throw new ApiError(404, 'not_found', t('common.not_found'));
    }
    return $row;
}

/** Göreli klasör yolunu doğrular ve sadeleştirir ("a/b"); boşsa null. */
function upload_clean_relpath(?string $rel): ?string
{
    if ($rel === null || trim($rel, "/\\ ") === '') {
        return null;
    }
    $parts = array_values(array_filter(explode('/', str_replace('\\', '/', $rel)), fn($p) => $p !== ''));
    if (count($parts) > 64) {
        throw new ValidationError('invalid_name', 'relative_path');
    }
    try {
        return implode('/', array_map('name_clean', $parts));
    } catch (ValidationError $e) {
        throw new ValidationError('invalid_name', 'relative_path');
    }
}

/**
 * İstemcinin bildirdiği özgün değiştirilme zamanı (dosyanın tarihi için; dates.php "client"). ISO-8601 (web:
 * File.lastModified, iOS: dosyanın/PHAsset'in tarihi) ya da milisaniye cinsinden Unix zamanı. Boş → null;
 * ofsetsiz ISO yerel saat sayılır; çözülemeyen değer 422 field=modified_at; makul aralık dışı (1971 öncesi, gelecek) yok sayılır.
 */
function upload_clean_modified($v): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^\d{10,14}$/', $v))) {
        $d = (new DateTimeImmutable('@' . intdiv((int) $v, 1000)));
    } elseif (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $v)) {
        try {
            $d = new DateTimeImmutable($v, cdate_tz()); // ofsetsiz değer yerel saat (dates.timezone)
        } catch (Throwable $e) {
            throw new ValidationError('invalid_date', 'modified_at');
        }
    } else {
        throw new ValidationError('invalid_date', 'modified_at');
    }
    return cdate_sane($d);
}

/**
 * Yükleme oturumu açar. Kullanıcının kendi dosyalarında aynı içerik zaten varsa içerik tekrar
 * gönderilmez: {id:null, complete:{status,node}} döner.
 */
function upload_start(int $userId, array $b, string $source): array
{
    $filename = name_clean((string) ($b['filename'] ?? ''));
    $size = (int) ($b['size'] ?? -1);
    if ($size < 0 || $size > UPLOAD_MAX_SIZE) {
        throw new ValidationError('invalid_size', 'size');
    }
    $sha = isset($b['sha256']) && $b['sha256'] !== '' ? strtolower((string) $b['sha256']) : null;
    if ($sha !== null && !is_sha256($sha)) {
        throw new ValidationError('invalid_sha256', 'sha256');
    }
    $rel = upload_clean_relpath(isset($b['relative_path']) ? (string) $b['relative_path'] : null);
    $parentId = isset($b['parent_id']) && $b['parent_id'] !== '' && $b['parent_id'] !== 'root' ? (string) $b['parent_id'] : null;
    $owner = folder_owner($userId, node_folder($userId, $parentId, 'editor'));
    $onConflict = (string) ($b['on_conflict'] ?? 'version');
    if (!in_array($onConflict, ['version', 'keep_both', 'fail'], true)) {
        throw new ValidationError('invalid_on_conflict', 'on_conflict');
    }
    $target = isset($b['target_node_id']) && $b['target_node_id'] !== '' ? (string) $b['target_node_id'] : null;
    if ($target !== null) {
        $owner = (int) node_access($userId, $target, 'editor')['user_id'];
    }
    $ifVersion = isset($b['if_version']) && $b['if_version'] !== null ? (int) $b['if_version'] : null;
    $modified = upload_clean_modified($b['modified_at'] ?? null);
    quota_check($owner, $size); // paylaşılan klasörde sahibin kotası

    // Anında yükleme: yalnız kullanıcının KENDİ sürümlerinde bu içerik varsa (başkasının içeriğine özetle erişilemez).
    if ($sha !== null && db_val('SELECT 1 FROM file_versions v JOIN nodes n ON n.id = v.node_id WHERE n.user_id = ? AND v.blob_sha256 = ? AND v.size = ? LIMIT 1', [$userId, $sha, $size]) && is_file(blob_path($sha))) {
        $parent = $rel !== null ? folder_ensure_path($userId, $parentId, $rel) : $parentId;
        blob_ref($sha);
        return ['id' => null, 'complete' => file_put($userId, $parent, $filename, $sha, $size, $source, $onConflict, $target, $ifVersion, $modified)];
    }

    $id = uuid4();
    db_exec('INSERT INTO uploads (id, user_id, parent_id, filename, relative_path, size, sha256, received, on_conflict, target_node_id, if_version, source, modified_at, created_at, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?)', [
        $id, $userId, $parentId, $filename, $rel, $size, $sha, $onConflict, $target, $ifVersion, $source, $modified, now_utc(), gmdate('Y-m-d H:i:s', time() + UPLOAD_TTL),
    ]);
    touch(upload_file($id));
    return ['id' => $id, 'chunk_size' => UPLOAD_CHUNK_SIZE, 'received' => 0];
}

function upload_received(string $id, int $userId): int
{
    return (int) upload_row($id, $userId)['received'];
}

/** Bir parçayı ekler; toplam alınan baytı döner. */
function upload_chunk(string $id, int $userId, int $offset, $stream): int
{
    $row = upload_row($id, $userId);
    $received = (int) $row['received'];
    if ($offset !== $received) {
        throw new ApiError(409, 'offset_mismatch', 'Beklenen konum: ' . $received, ['received' => $received]);
    }
    $out = fopen(upload_file($id), 'c+b');
    if ($out === false || !flock($out, LOCK_EX)) {
        throw new RuntimeException('Yükleme dosyası açılamadı');
    }
    $written = 0;
    try {
        ftruncate($out, $received);
        fseek($out, $received);
        $limit = min(UPLOAD_CHUNK_SIZE, (int) $row['size'] - $received);
        while (!feof($stream)) {
            $buf = fread($stream, 1048576);
            if ($buf === false || $buf === '') {
                break;
            }
            $written += strlen($buf);
            if ($written > $limit) {
                ftruncate($out, $received);
                throw new ValidationError('chunk_too_large', 'body');
            }
            if (fwrite($out, $buf) !== strlen($buf)) {
                ftruncate($out, $received);
                throw new RuntimeException('Yükleme diske yazılamadı (disk dolu olabilir)');
            }
        }
        if (!fflush($out)) {
            ftruncate($out, $received);
            throw new RuntimeException('Yükleme diske yazılamadı (disk dolu olabilir)');
        }
    } finally {
        flock($out, LOCK_UN);
        fclose($out);
    }
    $new = $received + $written;
    db_exec('UPDATE uploads SET received = ?, expires_at = ? WHERE id = ?', [$new, gmdate('Y-m-d H:i:s', time() + UPLOAD_TTL), $id]);
    return $new;
}

/** Yüklemeyi doğrular, depoya koyar ve dosyayı yazar: {status, node}. */
function upload_complete(string $id, int $userId): array
{
    $row = upload_row($id, $userId);
    if ((int) $row['received'] !== (int) $row['size']) {
        throw new ApiError(409, 'incomplete', 'Yükleme tamamlanmadı.', ['received' => (int) $row['received']]);
    }
    // Büyük dosyalar: özet ve taşıma süre sınırına takılmasın, istemci koparsa da tamamlansın.
    @set_time_limit(0);
    ignore_user_abort(true);
    $file = upload_file($id);
    $sha = is_file($file) ? hash_file('sha256', $file) : false;
    if ($sha === false) {
        throw new ApiError(409, 'incomplete', 'Yükleme zaten tamamlanıyor ya da dosya kayboldu.', ['received' => 0]);
    }
    if ($row['sha256'] !== null && $row['sha256'] !== $sha) {
        upload_discard($id);
        throw new ApiError(422, 'checksum_mismatch', 'Dosya özeti tutmuyor; yükleme baştan yapılmalı.');
    }
    try {
        $owner = $row['target_node_id'] !== null ? (int) node_access($userId, $row['target_node_id'], 'editor')['user_id']
            : folder_owner($userId, node_folder($userId, $row['parent_id'], 'editor'));
        quota_check($owner, (int) $row['size']);
        $parent = $row['relative_path'] !== null ? folder_ensure_path($userId, $row['parent_id'], $row['relative_path']) : $row['parent_id'];
        blob_put($file, $sha, true, true);
        return file_put($userId, $parent, $row['filename'], $sha, (int) $row['size'], $row['source'], $row['on_conflict'],
            $row['target_node_id'], $row['if_version'] !== null ? (int) $row['if_version'] : null, $row['modified_at'] ?? null);
    } finally {
        upload_discard($id);
    }
}

function upload_discard(string $id): void
{
    @unlink(upload_file($id));
    db_exec('DELETE FROM uploads WHERE id = ?', [$id]);
}

function uploads_cleanup(): int
{
    $n = 0;
    foreach (db_all('SELECT id FROM uploads WHERE expires_at < ?', [now_utc()]) as $r) {
        upload_discard($r['id']);
        $n++;
    }
    return $n;
}
