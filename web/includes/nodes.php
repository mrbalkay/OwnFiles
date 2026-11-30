<?php
/**
 * OwnFiles — klasör ağacı: oluşturma, listeleme, yeniden adlandırma, taşıma, kopyalama, yıldız,
 * çöp/geri yükleme/kalıcı silme, değişiklik akışı ve kota. Tüm işlevler kullanıcı kimliğiyle başlar;
 * başkasının düğümü 404 sayılır. Her yazma tek veritabanı işleminde yapılır.
 */
declare(strict_types=1);

const NODE_SELECT = 'SELECT n.*, v.blob_sha256 FROM nodes n LEFT JOIN file_versions v ON v.id = n.current_version_id';
const NODE_MAX_DEPTH = 256;

/** İç içe çağrılabilen işlem sarmalayıcı. */
function of_tx(callable $fn)
{
    static $depth = 0;
    $pdo = db();
    if ($depth === 0) {
        $pdo->beginTransaction();
    }
    $depth++;
    try {
        $r = $fn();
        $depth--;
        if ($depth === 0) {
            $pdo->commit();
        }
        return $r;
    } catch (Throwable $e) {
        $depth--;
        if ($depth === 0 && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Kullanıcının ağacındaki yapısal değişiklikleri sıraya sokar (eşzamanlı taşımalarda döngü, aynı klasörü iki kez
 * oluşturma, geri yükleme/kalıcı silme yarışı). İşlemin İLK ifadesi olmalı ki sonraki okumalar güncel veriyi görsün.
 */
function tree_lock(int $u): void
{
    db_row('SELECT id FROM users WHERE id = ? FOR UPDATE', [$u]);
}

function node_not_found(): never
{
    throw new ApiError(404, 'not_found', t('common.not_found'));
}

function node_get(int $u, string $id, bool $allowTrashed = false): array
{
    if (!is_uuid($id)) {
        node_not_found();
    }
    $row = db_row(NODE_SELECT . ' WHERE n.id = ? AND n.user_id = ?', [$id, $u]);
    if ($row === null || (!$allowTrashed && $row['trashed_at'] !== null)) {
        node_not_found();
    }
    return $row;
}

/** Hedef klasör (null = kök). Çöpteki ya da dosya olan hedef 404. */
function node_folder(int $u, ?string $id): ?array
{
    if ($id === null || $id === '' || $id === 'root') {
        return null;
    }
    $f = node_get($u, $id);
    if ($f['kind'] !== 'folder') {
        node_not_found();
    }
    return $f;
}

function iso(?string $dt): ?string
{
    return $dt === null ? null : str_replace(' ', 'T', $dt) . 'Z';
}

function node_json(array $r): array
{
    $sha = $r['blob_sha256'] ?? null;
    return [
        'id' => $r['id'],
        'parent_id' => $r['parent_id'],
        'kind' => $r['kind'],
        'name' => $r['name'],
        'size' => (int) $r['size'],
        'mime' => $r['mime'],
        'is_starred' => (bool) $r['is_starred'],
        'trashed_at' => iso($r['trashed_at']),
        'created_at' => iso($r['created_at']),
        'updated_at' => iso($r['updated_at']),
        'version' => (int) $r['version'],
        'has_preview' => $sha !== null && function_exists('preview_status') && preview_status($sha, 'thumb') === 'ready',
    ];
}

function node_children(int $u, ?string $parentId, string $sort = 'name', string $dir = 'asc'): array
{
    $parent = node_folder($u, $parentId);
    $col = ['name' => 'n.name', 'size' => 'n.size', 'updated' => 'n.updated_at'][$sort] ?? 'n.name';
    $dir = strtolower($dir) === 'desc' ? 'DESC' : 'ASC';
    return db_all(NODE_SELECT . " WHERE n.user_id = ? AND n.parent_id <=> ? AND n.trashed_at IS NULL
        ORDER BY n.kind = 'folder' DESC, $col $dir, n.name ASC", [$u, $parent['id'] ?? null]);
}

/** Kökten düğüme: [{id,name}]. */
function node_path(int $u, string $id): array
{
    $out = [];
    $cur = node_get($u, $id, true);
    for ($i = 0; $i < NODE_MAX_DEPTH; $i++) {
        array_unshift($out, ['id' => $cur['id'], 'name' => $cur['name']]);
        if ($cur['parent_id'] === null) {
            break;
        }
        $cur = db_row('SELECT id, name, parent_id FROM nodes WHERE id = ? AND user_id = ?', [$cur['parent_id'], $u]);
        if ($cur === null) {
            break;
        }
    }
    return $out;
}

function change_record(int $u, string $nodeId, string $op): void
{
    db_exec('INSERT INTO changes (user_id, node_id, op, at) VALUES (?, ?, ?, ?)', [$u, $nodeId, $op, now_utc()]);
}

function changes_since(int $u, int $cursor, int $limit = 1000): array
{
    $limit = max(1, min(5000, $limit));
    $rows = db_all('SELECT seq, node_id, op, at FROM changes WHERE user_id = ? AND seq > ? ORDER BY seq LIMIT ' . ($limit + 1), [$u, $cursor]);
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    $out = [];
    foreach ($rows as $r) {
        $n = db_row(NODE_SELECT . ' WHERE n.id = ? AND n.user_id = ?', [$r['node_id'], $u]);
        $out[] = ['seq' => (int) $r['seq'], 'node_id' => $r['node_id'], 'op' => $r['op'], 'at' => iso($r['at']), 'node' => $n ? node_json($n) : null];
    }
    $last = $rows ? (int) end($rows)['seq'] : $cursor;
    return ['changes' => $out, 'cursor' => $last, 'more' => $more];
}

function quota_check(int $u, int $addBytes): void
{
    $r = db_row('SELECT quota_bytes, used_bytes FROM users WHERE id = ?', [$u]);
    if ($r !== null && $r['quota_bytes'] !== null && (int) $r['used_bytes'] + $addBytes > (int) $r['quota_bytes']) {
        throw new ValidationError('quota_exceeded', 'size');
    }
}

function quota_add(int $u, int $bytes): void
{
    db_exec('UPDATE users SET used_bytes = IF(CAST(used_bytes AS SIGNED) + ? < 0, 0, used_bytes + ?) WHERE id = ?', [$bytes, $bytes, $u]);
}

function is_duplicate_key(PDOException $e): bool
{
    return $e->getCode() === '23000' && str_contains($e->getMessage(), '1062');
}

function name_exists_error(int $u, ?string $parentId, string $name): never
{
    $id = db_val('SELECT id FROM nodes WHERE user_id = ? AND live_key = ?', [$u, ($parentId ?? 'root') . '/' . name_key($name)]);
    throw new ApiError(409, 'name_exists', t('files.name_exists'), ['node_id' => $id ?: null]);
}

/** Bu klasörde çöpte olmayan aynı adlı düğüm var mı? */
function name_taken(int $u, ?string $parentId, string $name): bool
{
    return db_val('SELECT 1 FROM nodes WHERE user_id = ? AND live_key = ?', [$u, ($parentId ?? 'root') . '/' . name_key($name)]) !== null;
}

/** "ad (ek).uz", "ad (ek 2).uz"… içinden boş olan ilk ad. */
function name_free_variant(int $u, ?string $parentId, string $name, string $suffix): string
{
    for ($i = 1; $i < 1000; $i++) {
        $cand = name_conflict_variant($name, $i === 1 ? $suffix : "$suffix $i");
        if (!name_taken($u, $parentId, $cand)) {
            return $cand;
        }
    }
    throw new ApiError(409, 'name_exists', t('files.name_exists'));
}

/** Yeni düğüm ekler; ad çakışırsa 409 name_exists. */
function node_insert(int $u, ?string $parentId, string $kind, string $name, int $size = 0, string $mime = ''): string
{
    $id = uuid4();
    $now = now_utc();
    try {
        db_exec('INSERT INTO nodes (id, user_id, parent_id, kind, name, name_key, size, mime, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $u, $parentId, $kind, $name, name_key($name), $size, $mime, $now, $now]);
    } catch (PDOException $e) {
        if (is_duplicate_key($e)) {
            name_exists_error($u, $parentId, $name);
        }
        throw $e;
    }
    return $id;
}

function node_check_version(array $node, ?int $ifVersion): void
{
    if ($ifVersion !== null && $ifVersion !== (int) $node['version']) {
        throw new ApiError(409, 'version_conflict', t('files.version_conflict'), ['node' => node_json($node)]);
    }
}

/** Düğümü günceller (sürüm +1, updated_at) ve değişikliği yazar; ad çakışmasında 409. */
function node_update(int $u, array $node, array $set, string $op): array
{
    $set['version'] = (int) $node['version'] + 1;
    $set['updated_at'] = now_utc();
    $cols = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($set)));
    try {
        db_exec("UPDATE nodes SET $cols WHERE id = ? AND user_id = ?", array_merge(array_values($set), [$node['id'], $u]));
    } catch (PDOException $e) {
        if (is_duplicate_key($e)) {
            name_exists_error($u, array_key_exists('parent_id', $set) ? $set['parent_id'] : $node['parent_id'], $set['name'] ?? $node['name']);
        }
        throw $e;
    }
    change_record($u, $node['id'], $op);
    return node_get($u, $node['id'], true);
}

function folder_create(int $u, ?string $parentId, string $name): array
{
    $name = name_clean($name);
    return of_tx(function () use ($u, $parentId, $name) {
        tree_lock($u);
        $parent = node_folder($u, $parentId);
        $id = node_insert($u, $parent['id'] ?? null, 'folder', $name);
        change_record($u, $id, 'create');
        return node_get($u, $id);
    });
}

/** "a/b/c" yolundaki klasörleri (yoksa) oluşturur; son klasörün kimliğini döner. */
function folder_ensure_path(int $u, ?string $parentId, string $relPath): ?string
{
    return of_tx(function () use ($u, $parentId, $relPath) {
        tree_lock($u);
        return folder_ensure_path_locked($u, $parentId, $relPath);
    });
}

function folder_ensure_path_locked(int $u, ?string $parentId, string $relPath): ?string
{
    $cur = node_folder($u, $parentId)['id'] ?? null;
    foreach (array_filter(explode('/', str_replace('\\', '/', $relPath)), fn($p) => $p !== '') as $part) {
        $part = name_clean($part);
        $row = db_row('SELECT id, kind FROM nodes WHERE user_id = ? AND live_key = ?', [$u, ($cur ?? 'root') . '/' . name_key($part)]);
        if ($row !== null && $row['kind'] === 'folder') {
            $cur = $row['id'];
            continue;
        }
        if ($row !== null) {
            name_exists_error($u, $cur, $part);
        }
        $cur = folder_create($u, $cur, $part)['id'];
    }
    return $cur;
}

function node_rename(int $u, string $id, string $name, ?int $ifVersion): array
{
    $name = name_clean($name);
    return of_tx(function () use ($u, $id, $name, $ifVersion) {
        tree_lock($u);
        $node = node_get($u, $id);
        node_check_version($node, $ifVersion);
        if ($node['name'] === $name) {
            return $node;
        }
        return node_update($u, $node, ['name' => $name, 'name_key' => name_key($name)], 'rename');
    });
}

/** $folderId, $nodeId'nin kendisi veya alt klasörü mü? */
function node_is_within(int $u, ?string $folderId, string $nodeId): bool
{
    $cur = $folderId;
    $seen = [];
    while ($cur !== null && !isset($seen[$cur])) {
        if ($cur === $nodeId) {
            return true;
        }
        $seen[$cur] = true;
        $cur = db_val('SELECT parent_id FROM nodes WHERE id = ? AND user_id = ?', [$cur, $u]) ?: null;
    }
    return $cur !== null; // döngü (olmamalı): güvenli tarafta kal, reddet
}

function node_move(int $u, string $id, ?string $newParentId, ?int $ifVersion): array
{
    return of_tx(function () use ($u, $id, $newParentId, $ifVersion) {
        tree_lock($u);
        $node = node_get($u, $id);
        node_check_version($node, $ifVersion);
        $target = node_folder($u, $newParentId)['id'] ?? null;
        if ($target === $node['parent_id']) {
            return $node;
        }
        if ($node['kind'] === 'folder' && node_is_within($u, $target, $node['id'])) {
            throw new ValidationError('invalid_parent', 'parent_id');
        }
        return node_update($u, $node, ['parent_id' => $target], 'move');
    });
}

/** Düğümün (klasörse tüm alt ağacın) güncel sürümlerinin toplam boyutu. */
function node_tree_size(int $u, array $node): int
{
    if ($node['kind'] === 'file') {
        return (int) $node['size'];
    }
    $sum = 0;
    foreach (db_all("SELECT * FROM nodes WHERE user_id = ? AND parent_id = ? AND trashed_at IS NULL", [$u, $node['id']]) as $c) {
        $sum += node_tree_size($u, $c);
    }
    return $sum;
}

function node_copy(int $u, string $id, ?string $newParentId): array
{
    return of_tx(function () use ($u, $id, $newParentId) {
        tree_lock($u);
        $node = node_get($u, $id);
        $target = node_folder($u, $newParentId)['id'] ?? null;
        if ($node['kind'] === 'folder' && node_is_within($u, $target, $node['id'])) {
            throw new ValidationError('invalid_parent', 'parent_id');
        }
        quota_check($u, node_tree_size($u, $node));
        $name = name_taken($u, $target, $node['name']) ? name_free_variant($u, $target, $node['name'], t('files.copy_suffix')) : $node['name'];
        return node_get($u, node_copy_into($u, $node, $target, $name));
    });
}

function node_copy_into(int $u, array $node, ?string $parentId, string $name): string
{
    $newId = node_insert($u, $parentId, $node['kind'], $name, (int) $node['size'], (string) $node['mime']);
    if ($node['kind'] === 'file' && $node['current_version_id'] !== null) {
        $v = db_row('SELECT * FROM file_versions WHERE id = ?', [$node['current_version_id']]);
        blob_ref($v['blob_sha256']);
        db_exec('INSERT INTO file_versions (node_id, blob_sha256, size, created_at, created_by, source) VALUES (?, ?, ?, ?, ?, ?)',
            [$newId, $v['blob_sha256'], $v['size'], now_utc(), $u, $v['source']]);
        db_exec('UPDATE nodes SET current_version_id = ? WHERE id = ?', [(int) db()->lastInsertId(), $newId]);
        quota_add($u, (int) $v['size']);
    }
    change_record($u, $newId, 'create');
    if ($node['kind'] === 'folder') {
        foreach (db_all('SELECT * FROM nodes WHERE user_id = ? AND parent_id = ? AND trashed_at IS NULL', [$u, $node['id']]) as $c) {
            node_copy_into($u, $c, $newId, $c['name']);
        }
    }
    return $newId;
}

function node_set_starred(int $u, string $id, bool $on): array
{
    return of_tx(function () use ($u, $id, $on) {
        $node = node_get($u, $id);
        if ((bool) $node['is_starred'] === $on) {
            return $node;
        }
        return node_update($u, $node, ['is_starred' => $on ? 1 : 0], 'update');
    });
}

/** Alt ağaçtaki tüm düğüm kimlikleri (düğümün kendisi hariç); $sameTrash verilirse yalnız o çöp zamanıyla gidenler. */
function node_descendants(int $u, string $id, ?string $sameTrash = null): array
{
    $out = [];
    $queue = [$id];
    while ($queue) {
        $batch = array_splice($queue, 0, 500);
        $sql = 'SELECT id FROM nodes WHERE user_id = ? AND parent_id IN (' . db_in($batch) . ')';
        $args = array_merge([$u], $batch);
        if ($sameTrash !== null) {
            $sql .= ' AND trashed_at = ? AND trashed_root = 0';
            $args[] = $sameTrash;
        }
        foreach (db_all($sql, $args) as $r) {
            $out[] = $r['id'];
            $queue[] = $r['id'];
        }
    }
    return $out;
}

function node_trash(int $u, string $id): void
{
    of_tx(function () use ($u, $id) {
        tree_lock($u);
        $node = node_get($u, $id);
        $now = now_utc();
        $kids = array_values(array_filter(node_descendants($u, $id), fn($k) => db_val('SELECT trashed_at FROM nodes WHERE id = ?', [$k]) === null));
        foreach (array_chunk($kids, 500) as $chunk) {
            db_exec('UPDATE nodes SET trashed_at = ?, trashed_root = 0 WHERE user_id = ? AND id IN (' . db_in($chunk) . ')', array_merge([$now, $u], $chunk));
        }
        node_update($u, $node, ['trashed_at' => $now, 'trashed_root' => 1], 'trash');
    });
}

function trash_root(int $u, string $id): array
{
    $node = node_get($u, $id, true);
    if ($node['trashed_at'] === null || !(int) $node['trashed_root']) {
        throw new ApiError(409, 'not_in_trash', t('common.not_found'));
    }
    return $node;
}

function node_restore(int $u, string $id): array
{
    return of_tx(function () use ($u, $id) {
        tree_lock($u);
        $node = trash_root($u, $id);
        $parent = $node['parent_id'] !== null ? db_row('SELECT id, trashed_at FROM nodes WHERE id = ? AND user_id = ?', [$node['parent_id'], $u]) : null;
        $target = ($parent !== null && $parent['trashed_at'] === null) ? $parent['id'] : null;
        $name = name_taken($u, $target, $node['name']) ? name_free_variant($u, $target, $node['name'], t('files.restored_suffix')) : $node['name'];
        $kids = node_descendants($u, $id, $node['trashed_at']);
        foreach (array_chunk($kids, 500) as $chunk) {
            db_exec('UPDATE nodes SET trashed_at = NULL WHERE user_id = ? AND id IN (' . db_in($chunk) . ')', array_merge([$u], $chunk));
        }
        return node_update($u, $node, ['trashed_at' => null, 'trashed_root' => 0, 'parent_id' => $target, 'name' => $name, 'name_key' => name_key($name)], 'restore');
    });
}

/** Tek düğümü (alt öğeleri olmadan) kalıcı siler: sürümler, blob sayaçları, kota, paylaşımlar. */
function node_delete_one(int $u, string $id): void
{
    $bytes = 0;
    foreach (db_all('SELECT blob_sha256, size FROM file_versions WHERE node_id = ?', [$id]) as $v) {
        blob_release($v['blob_sha256']);
        $bytes += (int) $v['size'];
    }
    db_exec('DELETE FROM file_versions WHERE node_id = ?', [$id]);
    db_exec('DELETE FROM shares WHERE node_id = ? AND user_id = ?', [$id, $u]);
    db_exec('DELETE FROM nodes WHERE id = ? AND user_id = ?', [$id, $u]);
    if ($bytes > 0) {
        quota_add($u, -$bytes);
    }
    change_record($u, $id, 'delete');
}

function node_purge(int $u, string $id): void
{
    of_tx(function () use ($u, $id) {
        tree_lock($u);
        trash_root($u, $id);
        foreach (array_reverse(node_descendants($u, $id)) as $k) {
            node_delete_one($u, $k);
        }
        node_delete_one($u, $id);
    });
}

function trash_list(int $u): array
{
    return db_all(NODE_SELECT . ' WHERE n.user_id = ? AND n.trashed_root = 1 AND n.trashed_at IS NOT NULL ORDER BY n.trashed_at DESC', [$u]);
}

function trash_empty(int $u): int
{
    $n = 0;
    foreach (trash_list($u) as $r) {
        node_purge($u, $r['id']);
        $n++;
    }
    return $n;
}
