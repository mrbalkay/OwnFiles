<?php
/**
 * OwnFiles — dosya yazma (yeni dosya / yeni sürüm / ikisini de tut / çakışan kopya), sürümler, budama, MIME.
 *
 * Referans sözleşmesi: file_put() çağrılmadan önce çağıran içerik için BİR blob referansı almış olmalı
 * (blob_put/blob_ref). file_put bu referansı yeni sürüme verir; sürüm oluşmazsa (unchanged/hata) bırakır.
 */
declare(strict_types=1);

const MIME_BY_EXT = [
    'pdf' => 'application/pdf', 'txt' => 'text/plain', 'md' => 'text/markdown', 'csv' => 'text/csv', 'json' => 'application/json',
    'xml' => 'application/xml', 'html' => 'text/html', 'htm' => 'text/html', 'svg' => 'image/svg+xml', 'js' => 'application/javascript',
    'css' => 'text/css', 'log' => 'text/plain', 'ini' => 'text/plain', 'yml' => 'text/plain', 'yaml' => 'text/plain', 'php' => 'text/plain',
    'py' => 'text/plain', 'sh' => 'text/plain', 'sql' => 'text/plain',
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif',
    'heic' => 'image/heic', 'heif' => 'image/heif', 'bmp' => 'image/bmp', 'tif' => 'image/tiff', 'tiff' => 'image/tiff',
    'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'mkv' => 'video/x-matroska', 'avi' => 'video/x-msvideo',
    'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'flac' => 'audio/flac', 'opus' => 'audio/opus',
    'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'ppt' => 'application/vnd.ms-powerpoint', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'odt' => 'application/vnd.oasis.opendocument.text', 'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
    'odp' => 'application/vnd.oasis.opendocument.presentation', 'rtf' => 'application/rtf',
    'zip' => 'application/zip', '7z' => 'application/x-7z-compressed', 'rar' => 'application/vnd.rar', 'gz' => 'application/gzip', 'tar' => 'application/x-tar',
    'epub' => 'application/epub+zip', 'apk' => 'application/vnd.android.package-archive', 'exe' => 'application/octet-stream',
];

function mime_for(string $name, ?string $sniffed = null): string
{
    $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    return MIME_BY_EXT[$ext] ?? ($sniffed ?: 'application/octet-stream');
}

/** Yeni dosya düğümü + ilk sürüm. $o = sahip (kota), $actor = yükleyen (varsayılan sahip). */
function file_create_node(int $o, ?string $parentId, string $name, string $sha, int $size, string $source, ?int $actor = null, ?string $clientModified = null): string
{
    $actor ??= $o;
    $id = node_insert($o, $parentId, 'file', $name, $size, mime_for($name), $actor);
    db_exec('INSERT INTO file_versions (node_id, blob_sha256, size, created_at, created_by, source, client_modified_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$id, $sha, $size, now_utc(), $actor, $source, $clientModified]);
    db_exec('UPDATE nodes SET current_version_id = ? WHERE id = ?', [(int) db()->lastInsertId(), $id]);
    quota_add($o, $size);
    change_record($o, $id, 'create');
    activity_log($id, $actor, 'create');
    if (function_exists('node_date_after_write')) {
        node_date_after_write($id); // dosyanın kendi tarihi (dates.php)
    }
    return $id;
}

/** Var olan dosyaya yeni sürüm ekler. $o = sahip (kota), $actor = yazan. */
function file_add_version(int $o, array $node, string $sha, int $size, string $source, ?int $actor = null, string $activity = 'upload', ?string $clientModified = null): array
{
    $actor ??= $o;
    db_exec('INSERT INTO file_versions (node_id, blob_sha256, size, created_at, created_by, source, client_modified_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$node['id'], $sha, $size, now_utc(), $actor, $source, $clientModified]);
    $vid = (int) db()->lastInsertId();
    quota_add($o, $size);
    $r = node_update($o, $node, ['current_version_id' => $vid, 'size' => $size, 'mime' => mime_for($node['name'])], 'update');
    activity_log($node['id'], $actor, $activity, $source === 'restore' ? 'restore' : null);
    if (function_exists('node_date_after_write')) {
        node_date_after_write($node['id']);
        $r = node_refetch($r);
    }
    return $r;
}

/** "ad (2).uz", "ad (3).uz"… içinden boş olan ilk ad. */
function name_free_numbered(int $u, ?string $parentId, string $name): string
{
    for ($i = 2; $i < 10000; $i++) {
        $cand = name_conflict_variant($name, (string) $i);
        if (!name_taken($u, $parentId, $cand)) {
            return $cand;
        }
    }
    throw new ApiError(409, 'name_exists', t('files.name_exists'));
}

/**
 * Dosya yazar. onConflict: version | keep_both | fail. targetNodeId+ifVersion: o düğüme sürüm; sürüm
 * tutmazsa çakışan kopya. $clientModified: istemcinin bildirdiği özgün değiştirilme zamanı (UTC; dates.php). Dönüş: {status: created|versioned|unchanged|renamed|conflict_copy, node}.
 */
function file_put(int $u, ?string $parentId, string $name, string $sha256, int $size, string $source, string $onConflict = 'version', ?string $targetNodeId = null, ?int $ifVersion = null, ?string $clientModified = null): array
{
    $cm = $clientModified;
    try {
        $name = name_clean($name);
        if (!in_array($onConflict, ['version', 'keep_both', 'fail'], true)) {
            throw new ValidationError('invalid_on_conflict', 'on_conflict');
        }
        $res = of_tx(function () use ($u, $parentId, $name, $sha256, $size, $source, $onConflict, $targetNodeId, $ifVersion, $cm) {
            tree_lock_node($u, $targetNodeId ?? $parentId);
            if ($targetNodeId !== null) {
                $node = node_access($u, $targetNodeId, 'editor');
                if ($node['kind'] !== 'file') {
                    node_not_found();
                }
                $o = (int) $node['user_id'];
                if ($ifVersion !== null && $ifVersion !== (int) $node['version']) {
                    $label = t('files.conflict_suffix', ['date' => gmdate('Y-m-d H.i')]);
                    $cname = name_free_variant($o, $node['parent_id'], $node['name'], $label);
                    quota_check($o, $size);
                    return ['conflict_copy', file_create_node($o, $node['parent_id'], $cname, $sha256, $size, $source, $u, $cm)];
                }
                return file_version_or_same($o, $node, $sha256, $size, $source, $u, $cm);
            }
            $folder = node_folder($u, $parentId, 'editor');
            $o = folder_owner($u, $folder);
            $parent = $folder['id'] ?? null;
            $existing = db_row(NODE_SELECT . ' WHERE n.user_id = ? AND n.live_key = ?', [$o, ($parent ?? 'root') . '/' . name_key($name)]);
            if ($existing === null) {
                quota_check($o, $size);
                return ['created', file_create_node($o, $parent, $name, $sha256, $size, $source, $u, $cm)];
            }
            if ($onConflict === 'keep_both') {
                quota_check($o, $size);
                return ['renamed', file_create_node($o, $parent, name_free_numbered($o, $parent, $name), $sha256, $size, $source, $u, $cm)];
            }
            if ($onConflict === 'fail' || $existing['kind'] !== 'file') {
                name_exists_error($o, $parent, $name);
            }
            return file_version_or_same($o, node_annotate($u, $existing), $sha256, $size, $source, $u, $cm);
        });
    } catch (Throwable $e) {
        blob_release($sha256);
        throw $e;
    }
    [$status, $id] = $res;
    if ($status === 'unchanged') {
        blob_release($sha256);
    } elseif (function_exists('preview_enqueue')) {
        preview_enqueue($sha256, mime_for($name), $name);
    }
    return ['status' => $status, 'node' => node_json(node_get($u, $id))];
}

function file_version_or_same(int $o, array $node, string $sha, int $size, string $source, ?int $actor = null, ?string $clientModified = null): array
{
    if (($node['blob_sha256'] ?? null) === $sha) {
        return ['unchanged', $node['id']];
    }
    quota_check($o, $size);
    file_add_version($o, $node, $sha, $size, $source, $actor, 'upload', $clientModified);
    return ['versioned', $node['id']];
}

function file_versions(int $u, string $nodeId): array
{
    $node = node_get($u, $nodeId, true);
    $out = [];
    foreach (db_all('SELECT id, size, created_at, source FROM file_versions WHERE node_id = ? ORDER BY created_at DESC, id DESC', [$node['id']]) as $v) {
        $out[] = ['id' => (int) $v['id'], 'size' => (int) $v['size'], 'created_at' => iso($v['created_at']), 'source' => $v['source'], 'is_current' => (int) $v['id'] === (int) $node['current_version_id']];
    }
    return $out;
}

/** Sürümün satırı (kullanıcının dosyasına aitse). */
function file_version_row(int $u, string $nodeId, int $versionId): array
{
    $node = node_get($u, $nodeId, true);
    $v = db_row('SELECT * FROM file_versions WHERE id = ? AND node_id = ?', [$versionId, $node['id']]);
    if ($v === null) {
        node_not_found();
    }
    return $v;
}

function version_restore(int $u, string $nodeId, int $versionId): array
{
    $v = file_version_row($u, $nodeId, $versionId);
    return of_tx(function () use ($u, $nodeId, $v) {
        tree_lock_node($u, $nodeId);
        $node = node_access($u, $nodeId, 'editor');
        $o = (int) $node['user_id'];
        if ((int) $node['current_version_id'] === (int) $v['id']) {
            return node_json($node);
        }
        quota_check($o, (int) $v['size']);
        blob_ref($v['blob_sha256']);
        return node_json(file_add_version($o, $node, $v['blob_sha256'], (int) $v['size'], 'restore', $u, 'upload', $v['client_modified_at'] ?? null));
    });
}

/** Saklama kuralı dışındaki eski sürümleri siler: son keep_days günün tümü + her zaman en yeni keep_min. */
function versions_prune(int $u, ?string $nodeId = null): int
{
    $days = max(0, (int) site_setting('versions.keep_days', '30'));
    $min = max(1, (int) site_setting('versions.keep_min', '10'));
    $cut = gmdate('Y-m-d H:i:s', time() - $days * 86400);
    $sql = "SELECT n.id, n.current_version_id FROM nodes n WHERE n.user_id = ? AND n.kind = 'file'
            AND (SELECT COUNT(*) FROM file_versions v WHERE v.node_id = n.id) > ?";
    $args = [$u, $min];
    if ($nodeId !== null) {
        $sql .= ' AND n.id = ?';
        $args[] = $nodeId;
    }
    $removed = 0;
    foreach (db_all($sql, $args) as $n) {
        of_tx(function () use ($u, $n, $min, $cut, &$removed) {
            $vers = db_all('SELECT id, blob_sha256, size, created_at FROM file_versions WHERE node_id = ? ORDER BY created_at DESC, id DESC', [$n['id']]);
            $bytes = 0;
            foreach ($vers as $i => $v) {
                if ($i < $min || $v['created_at'] >= $cut || (int) $v['id'] === (int) $n['current_version_id']) {
                    continue;
                }
                db_exec('DELETE FROM file_versions WHERE id = ?', [$v['id']]);
                blob_release($v['blob_sha256']);
                $bytes += (int) $v['size'];
                $removed++;
            }
            if ($bytes > 0) {
                quota_add($u, -$bytes);
            }
        });
    }
    return $removed;
}
