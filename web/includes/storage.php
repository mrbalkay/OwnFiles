<?php
/**
 * OwnFiles — SHA-256 adresli içerik deposu (blobs/aa/bb/<sha256>) ve türev yolları.
 * Bloblar asla değiştirilmez; dosya yalnız ref_count 0 olup GC (maintenance.php) silerse gider.
 */
declare(strict_types=1);

function is_sha256(string $s): bool
{
    return preg_match('/^[0-9a-f]{64}$/', $s) === 1;
}

function blob_path(string $sha256): string
{
    return storage_root() . '/blobs/' . substr($sha256, 0, 2) . '/' . substr($sha256, 2, 2) . '/' . $sha256;
}

/** Dosyayı tmp/'ye kopyalar/taşır, fsync eder ve hedefe atomik olarak koyar. */
function file_place_atomic(string $src, string $dest, bool $move): void
{
    @mkdir(dirname($dest), 0750, true);
    $tmp = storage_path('tmp') . '/blob-' . bin2hex(random_bytes(8));
    if (!($move && @rename($src, $tmp))) {
        $in = fopen($src, 'rb');
        $out = fopen($tmp, 'wb');
        if ($in === false || $out === false) {
            throw new RuntimeException('Dosya kopyalanamadı: ' . basename($src));
        }
        $copied = stream_copy_to_stream($in, $out);
        fflush($out);
        fsync($out);
        fclose($in);
        fclose($out);
        if ($copied === false || $copied !== filesize($src)) {
            @unlink($tmp);
            throw new RuntimeException('Dosya eksik kopyalandı: ' . basename($src));
        }
        if ($move) {
            @unlink($src);
        }
    } else {
        $h = fopen($tmp, 'rb');
        if ($h !== false) {
            fsync($h);
            fclose($h);
        }
    }
    if (!rename($tmp, $dest)) {
        @unlink($tmp);
        throw new RuntimeException('Dosya yerine konamadı.');
    }
}

/**
 * İçeriği depoya koyar (veya mevcut blobun sayacını artırır). Kaynağın gerçek özeti her durumda
 * doğrulanır: tutmazsa ValidationError('checksum_mismatch', 'sha256').
 */
function blob_put(string $srcPath, string $sha256, bool $move = false): void
{
    if (!is_sha256($sha256) || hash_file('sha256', $srcPath) !== $sha256) {
        if ($move) {
            @unlink($srcPath);
        }
        throw new ValidationError('checksum_mismatch', 'sha256');
    }
    $dest = blob_path($sha256);
    if (is_file($dest) && filesize($dest) === filesize($srcPath)) {
        if ($move) {
            @unlink($srcPath);
        }
    } else {
        file_place_atomic($srcPath, $dest, $move);
    }
    db_exec('INSERT INTO blobs (sha256, size, ref_count, created_at) VALUES (?, ?, 1, ?)
             ON DUPLICATE KEY UPDATE ref_count = ref_count + 1, released_at = NULL', [$sha256, (int) filesize($dest), now_utc()]);
}

/** Var olan blobun sayacını artırır (kopyalama, sürüm geri yükleme). */
function blob_ref(string $sha256): void
{
    db_exec('UPDATE blobs SET ref_count = ref_count + 1, released_at = NULL WHERE sha256 = ?', [$sha256]);
}

/** Sayacı azaltır; sıfıra inerse released_at yazılır (dosyayı GC siler). */
function blob_release(string $sha256): void
{
    db_exec('UPDATE blobs SET ref_count = GREATEST(ref_count, 1) - 1,
             released_at = IF(ref_count = 0, ?, released_at) WHERE sha256 = ?', [now_utc(), $sha256]);
}

function derived_path(string $sha256, string $variant, string $ext): string
{
    return storage_root() . '/derived/' . $variant . '/' . substr($sha256, 0, 2) . '/' . $sha256 . '.' . $ext;
}
