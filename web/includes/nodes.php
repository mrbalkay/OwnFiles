<?php
/**
 * OwnFiles — klasör ağacı: oluşturma, listeleme, yeniden adlandırma, taşıma, kopyalama, yıldız,
 * çöp/geri yükleme/kalıcı silme, değişiklik akışı ve kota. Tüm işlevler işlemi yapan kullanıcının kimliğiyle
 * ($u) başlar ve düğüme tek bir erişim denetiminden (node_access) geçerek ulaşır: erişim = sahiplik ya da düğüme
 * veya bir üst klasörüne üyelik (en yüksek rol). Erişimi olmayana 404, rolü yetmeyene 403.
 * Paylaşılan ağaçta yapılan değişiklikler sahibin ağacında, sahibin kotasıyla ve sahibin ağaç kilidiyle yapılır
 * ($o = sahip). Her yazma tek veritabanı işleminde yapılır.
 */
declare(strict_types=1);

const NODE_SELECT = 'SELECT n.*, v.blob_sha256, ou.name AS owner_name,
    (SELECT COUNT(*) FROM node_comments nc WHERE nc.node_id = n.id) AS comment_count,
    EXISTS (SELECT 1 FROM node_members nm WHERE nm.node_id = n.id) AS is_shared
    FROM nodes n LEFT JOIN file_versions v ON v.id = n.current_version_id LEFT JOIN users ou ON ou.id = n.user_id';
/** Düğümün tarihi (dosya: kendi tarihi, yoksa oluşturulma; klasör: son değişiklik): sıralama ve tarih filtreleri. node_json 'date' ile aynı. */
const NODE_DATE_SQL = "IF(n.kind = 'folder', n.updated_at, COALESCE(n.content_date, n.created_at))";
const ROLE_RANK = ['viewer' => 1, 'commenter' => 2, 'editor' => 3, 'owner' => 4];
const MEMBER_ROLES = ['viewer', 'commenter', 'editor'];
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

/** Düğümün sahibini kilitler (yoksa $u'yu) ve sahibin kimliğini döner. İşlemin ilk ifadesi olmalı. */
function tree_lock_node(int $u, ?string $nodeId): int
{
    $o = ($nodeId !== null && is_uuid($nodeId)) ? db_val('SELECT user_id FROM nodes WHERE id = ?', [$nodeId]) : null;
    $o = $o !== null ? (int) $o : $u;
    tree_lock($o);
    return $o;
}

function node_forbidden(): never
{
    throw new ApiError(403, 'forbidden', t('common.forbidden'));
}

function role_rank(?string $role): int
{
    return ROLE_RANK[$role] ?? 0;
}

/** Düğümden köke kimlik zinciri (düğüm dahil). */
function node_chain(int $owner, string $id): array
{
    $out = [];
    $cur = $id;
    while ($cur !== null && count($out) < NODE_MAX_DEPTH && !in_array($cur, $out, true)) {
        $out[] = $cur;
        $cur = db_val('SELECT parent_id FROM nodes WHERE id = ? AND user_id = ?', [$cur, $owner]) ?: null;
    }
    return $out;
}

/** Verilen düğümlerdeki en yüksek üyelik: ['role','node_id'] ya da null. */
function member_best(int $u, array $ids): ?array
{
    if ($ids === []) {
        return null;
    }
    $best = null;
    foreach (db_all('SELECT node_id, role FROM node_members WHERE user_id = ? AND node_id IN (' . db_in($ids) . ')', array_merge([$u], $ids)) as $m) {
        if ($best === null || role_rank($m['role']) > role_rank($best['role'])) {
            $best = $m;
        }
    }
    return $best;
}

/** Kullanıcının düğümdeki rolü: owner | editor | commenter | viewer | null (erişim yok). */
function node_role(int $u, array $row): ?string
{
    if ((int) $row['user_id'] === $u) {
        return 'owner';
    }
    return member_best($u, node_chain((int) $row['user_id'], $row['id']))['role'] ?? null;
}

/** Satıra görüntüleyen kullanıcıyı ve rolünü ekler (node_json bunları kullanır). */
function node_annotate(int $u, array $row, ?string $role = null): array
{
    $row['_viewer'] = $u;
    $row['_access'] = $role ?? node_role($u, $row) ?? 'viewer';
    return $row;
}

/**
 * Tek erişim denetimi. Erişimi olmayana (ve sahip olmayana çöpteki düğüm) 404; rolü $need'den düşükse 403.
 * Dönen satırda _viewer ve _access vardır.
 */
function node_access(int $u, string $id, string $need = 'viewer', bool $allowTrashed = false): array
{
    if (!is_uuid($id)) {
        node_not_found();
    }
    $row = db_row(NODE_SELECT . ' WHERE n.id = ?', [$id]);
    if ($row === null) {
        node_not_found();
    }
    $role = node_role($u, $row);
    if ($role === null || ($row['trashed_at'] !== null && (!$allowTrashed || $role !== 'owner'))) {
        node_not_found();
    }
    if (role_rank($role) < role_rank($need)) {
        node_forbidden();
    }
    return node_annotate($u, $row, $role);
}

function node_get(int $u, string $id, bool $allowTrashed = false): array
{
    return node_access($u, $id, 'viewer', $allowTrashed);
}

/** Hedef klasör (null = kendi kökü). Çöpteki ya da dosya olan hedef 404; rol yetmezse 403. */
function node_folder(int $u, ?string $id, string $need = 'viewer'): ?array
{
    if ($id === null || $id === '' || $id === 'root') {
        return null;
    }
    $f = node_access($u, $id, $need);
    if ($f['kind'] !== 'folder') {
        node_not_found();
    }
    return $f;
}

/** Hedef klasörün sahibi (kök = işlemi yapan). */
function folder_owner(int $u, ?array $folder): int
{
    return $folder !== null ? (int) $folder['user_id'] : $u;
}

/** Yazmadan sonra satırı yeniden okur; görüntüleyen ve rol korunur. */
function node_refetch(array $node): array
{
    $row = db_row(NODE_SELECT . ' WHERE n.id = ?', [$node['id']]);
    if ($row === null) {
        node_not_found();
    }
    return node_annotate((int) ($node['_viewer'] ?? $row['user_id']), $row, $node['_access'] ?? null);
}

function iso(?string $dt): ?string
{
    return $dt === null ? null : str_replace(' ', 'T', $dt) . 'Z';
}

/** Kullanıcı adı (istek boyunca önbellekli). */
function user_name_cached(int $id): string
{
    static $cache = [];
    if (count($cache) > 1000) {
        $cache = [];
    }
    return $cache[$id] ??= (string) (db_val('SELECT name FROM users WHERE id = ?', [$id]) ?? '');
}

function node_json(array $r): array
{
    $sha = $r['blob_sha256'] ?? null;
    $access = $r['_access'] ?? 'owner';
    $starred = $access === 'owner' ? (bool) $r['is_starred']
        : db_val('SELECT 1 FROM node_stars WHERE user_id = ? AND node_id = ?', [(int) $r['_viewer'], $r['id']]) !== null;
    return [
        'id' => $r['id'],
        'parent_id' => $r['parent_id'],
        'kind' => $r['kind'],
        'name' => $r['name'],
        'size' => (int) $r['size'],
        'mime' => $r['mime'],
        'is_starred' => $starred,
        'trashed_at' => iso($r['trashed_at']),
        'created_at' => iso($r['created_at']),
        'updated_at' => iso($r['updated_at']),
        'date' => $r['kind'] === 'folder' ? iso($r['updated_at']) : (iso($r['content_date'] ?? null) ?? iso($r['created_at'])),
        'date_source' => $r['content_date_source'] ?? null,
        'version' => (int) $r['version'],
        'has_preview' => $sha !== null && function_exists('preview_status') && preview_status($sha, 'thumb') === 'ready',
        'owner' => ['id' => (int) $r['user_id'], 'name' => array_key_exists('owner_name', $r) ? (string) $r['owner_name'] : user_name_cached((int) $r['user_id'])],
        'access' => $access,
        'shared' => array_key_exists('is_shared', $r) ? (bool) $r['is_shared'] : db_val('SELECT 1 FROM node_members WHERE node_id = ? LIMIT 1', [$r['id']]) !== null,
        'color' => $r['color'] ?? null,
        'description' => $r['description'] ?? null,
        'shortcut_target_id' => $r['shortcut_target_id'] ?? null,
        'comment_count' => array_key_exists('comment_count', $r) ? (int) $r['comment_count'] : (int) db_val('SELECT COUNT(*) FROM node_comments WHERE node_id = ?', [$r['id']]),
    ];
}

function node_children(int $u, ?string $parentId, string $sort = 'name', string $dir = 'asc'): array
{
    $parent = node_folder($u, $parentId);
    $col = ['name' => 'n.name', 'size' => 'n.size', 'updated' => 'n.updated_at', 'date' => NODE_DATE_SQL][$sort] ?? 'n.name';
    $dir = strtolower($dir) === 'desc' ? 'DESC' : 'ASC';
    $rows = db_all(NODE_SELECT . " WHERE n.user_id = ? AND n.parent_id <=> ? AND n.trashed_at IS NULL
        ORDER BY n.kind = 'folder' DESC, $col $dir, n.name ASC", [folder_owner($u, $parent), $parent['id'] ?? null]);
    return node_annotate_children($u, $rows, $parent['_access'] ?? 'owner');
}

/** Aynı klasördeki satırlara rol ekler: üst klasörün rolü ile doğrudan üyeliğin büyüğü. */
function node_annotate_children(int $u, array $rows, string $parentRole): array
{
    if ($parentRole === 'owner' || $rows === []) {
        return array_map(fn($r) => node_annotate($u, $r, 'owner'), $rows);
    }
    $ids = array_column($rows, 'id');
    $direct = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        foreach (db_all('SELECT node_id, role FROM node_members WHERE user_id = ? AND node_id IN (' . db_in($chunk) . ')', array_merge([$u], $chunk)) as $m) {
            $direct[$m['node_id']] = $m['role'];
        }
    }
    return array_map(function ($r) use ($u, $parentRole, $direct) {
        $d = $direct[$r['id']] ?? null;
        return node_annotate($u, $r, role_rank($d) > role_rank($parentRole) ? $d : $parentRole);
    }, $rows);
}

/** Kökten düğüme: [{id,name}]. Sahip olmayan için yol, erişebildiği en üst klasörden başlar. */
function node_path(int $u, string $id): array
{
    $node = node_get($u, $id, true);
    $o = (int) $node['user_id'];
    $chain = node_chain($o, $node['id']);
    if ($o !== $u) {
        $member = [];
        foreach (db_all('SELECT node_id FROM node_members WHERE user_id = ? AND node_id IN (' . db_in($chain) . ')', array_merge([$u], $chain)) as $m) {
            $member[$m['node_id']] = true;
        }
        $top = 0;
        foreach ($chain as $i => $cid) {
            if (isset($member[$cid])) {
                $top = $i;
            }
        }
        $chain = array_slice($chain, 0, $top + 1);
    }
    $names = [];
    foreach (array_chunk($chain, 500) as $chunk) {
        foreach (db_all('SELECT id, name FROM nodes WHERE id IN (' . db_in($chunk) . ')', $chunk) as $r) {
            $names[$r['id']] = $r['name'];
        }
    }
    return array_map(fn($cid) => ['id' => $cid, 'name' => $names[$cid] ?? ''], array_reverse($chain));
}

/** Etkinlik kaydı (W2). action: create|rename|move|trash|restore|edit|upload|share|member_add|member_update|member_remove|comment|open|copy|shortcut. */
function activity_log(string $nodeId, int $actor, string $action, ?string $detail = null): void
{
    db_exec('INSERT INTO node_activity (node_id, user_id, action, detail, at) VALUES (?, ?, ?, ?, ?)',
        [$nodeId, $actor, $action, $detail !== null ? mb_substr($detail, 0, 500) : null, now_utc()]);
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


/** Yeni düğüm ekler ($o = sahip, $createdBy = oluşturan); ad çakışırsa 409 name_exists. */
function node_insert(int $o, ?string $parentId, string $kind, string $name, int $size = 0, string $mime = '', ?int $createdBy = null, ?string $shortcutTarget = null): string
{
    $id = uuid4();
    $now = now_utc();
    try {
        db_exec('INSERT INTO nodes (id, user_id, parent_id, kind, name, name_key, size, mime, shortcut_target_id, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $o, $parentId, $kind, $name, name_key($name), $size, $mime, $shortcutTarget, $createdBy ?? $o, $now, $now]);
    } catch (PDOException $e) {
        if (is_duplicate_key($e)) {
            name_exists_error($o, $parentId, $name);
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

/** Düğümü günceller (sürüm +1, updated_at) ve değişikliği sahibin akışına yazar; ad çakışmasında 409. */
function node_update(int $o, array $node, array $set, string $op): array
{
    $set['version'] = (int) $node['version'] + 1;
    $set['updated_at'] = now_utc();
    $cols = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($set)));
    try {
        db_exec("UPDATE nodes SET $cols WHERE id = ? AND user_id = ?", array_merge(array_values($set), [$node['id'], $o]));
    } catch (PDOException $e) {
        if (is_duplicate_key($e)) {
            name_exists_error($o, array_key_exists('parent_id', $set) ? $set['parent_id'] : $node['parent_id'], $set['name'] ?? $node['name']);
        }
        throw $e;
    }
    change_record($o, $node['id'], $op);
    return node_refetch($node);
}

function folder_create(int $u, ?string $parentId, string $name): array
{
    $name = name_clean($name);
    return of_tx(function () use ($u, $parentId, $name) {
        tree_lock_node($u, $parentId);
        $parent = node_folder($u, $parentId, 'editor');
        $o = folder_owner($u, $parent);
        $id = node_insert($o, $parent['id'] ?? null, 'folder', $name, 0, '', $u);
        change_record($o, $id, 'create');
        activity_log($id, $u, 'create');
        return node_get($u, $id);
    });
}

/** "a/b/c" yolundaki klasörleri (yoksa) oluşturur; son klasörün kimliğini döner. */
function folder_ensure_path(int $u, ?string $parentId, string $relPath): ?string
{
    return of_tx(function () use ($u, $parentId, $relPath) {
        tree_lock_node($u, $parentId);
        return folder_ensure_path_locked($u, $parentId, $relPath);
    });
}

function folder_ensure_path_locked(int $u, ?string $parentId, string $relPath): ?string
{
    $parent = node_folder($u, $parentId, 'editor');
    $o = folder_owner($u, $parent);
    $cur = $parent['id'] ?? null;
    foreach (array_filter(explode('/', str_replace('\\', '/', $relPath)), fn($p) => $p !== '') as $part) {
        $part = name_clean($part);
        $row = db_row('SELECT id, kind FROM nodes WHERE user_id = ? AND live_key = ?', [$o, ($cur ?? 'root') . '/' . name_key($part)]);
        if ($row !== null && $row['kind'] === 'folder') {
            $cur = $row['id'];
            continue;
        }
        if ($row !== null) {
            name_exists_error($o, $cur, $part);
        }
        $cur = folder_create($u, $cur, $part)['id'];
    }
    return $cur;
}

function node_rename(int $u, string $id, string $name, ?int $ifVersion): array
{
    $name = name_clean($name);
    return of_tx(function () use ($u, $id, $name, $ifVersion) {
        $o = tree_lock_node($u, $id);
        $node = node_access($u, $id, 'editor');
        node_check_version($node, $ifVersion);
        if ($node['name'] === $name) {
            return $node;
        }
        $r = node_update($o, $node, ['name' => $name, 'name_key' => name_key($name)], 'rename');
        activity_log($id, $u, 'rename', $node['name'] . ' → ' . $name);
        if ($node['kind'] === 'file' && function_exists('node_date_resolve')) {
            node_date_resolve($id); // ad tarihi (filename) değişmiş olabilir
            $r = node_refetch($r);
        }
        return $r;
    });
}

/** $folderId, $nodeId'nin kendisi veya alt klasörü mü? ($o = sahip) */
function node_is_within(int $o, ?string $folderId, string $nodeId): bool
{
    $cur = $folderId;
    $seen = [];
    while ($cur !== null && !isset($seen[$cur])) {
        if ($cur === $nodeId) {
            return true;
        }
        $seen[$cur] = true;
        $cur = db_val('SELECT parent_id FROM nodes WHERE id = ? AND user_id = ?', [$cur, $o]) ?: null;
    }
    return $cur !== null; // döngü (olmamalı): güvenli tarafta kal, reddet
}

/**
 * Taşır. Düğümde ve hedefte düzenleyen rolü gerekir; hedef aynı sahibin ağacında olmalı (sahiplik devri yok →
 * başka sahibin klasörüne 422 invalid_parent). Sahip olmayan köke taşıyamaz (403).
 */
function node_move(int $u, string $id, ?string $newParentId, ?int $ifVersion): array
{
    return of_tx(function () use ($u, $id, $newParentId, $ifVersion) {
        $o = tree_lock_node($u, $id);
        $node = node_access($u, $id, 'editor');
        node_check_version($node, $ifVersion);
        $folder = node_folder($u, $newParentId, 'editor');
        if ($folder === null && $node['_access'] !== 'owner') {
            node_forbidden();
        }
        if ($folder !== null && (int) $folder['user_id'] !== $o) {
            throw new ValidationError('invalid_parent', 'parent_id');
        }
        $target = $folder['id'] ?? null;
        if ($target === $node['parent_id']) {
            return $node;
        }
        if ($node['kind'] === 'folder' && node_is_within($o, $target, $node['id'])) {
            throw new ValidationError('invalid_parent', 'parent_id');
        }
        $r = node_update($o, $node, ['parent_id' => $target], 'move');
        activity_log($id, $u, 'move', $folder['name'] ?? '/');
        return $r;
    });
}

/** Düğümün (klasörse tüm alt ağacın) güncel sürümlerinin toplam boyutu. */
function node_tree_size(int $u, array $node): int
{
    if ($node['kind'] !== 'folder') {
        return (int) $node['size'];
    }
    $sum = 0;
    foreach (db_all("SELECT * FROM nodes WHERE user_id = ? AND parent_id = ? AND trashed_at IS NULL", [(int) $node['user_id'], $node['id']]) as $c) {
        $sum += node_tree_size($u, $c);
    }
    return $sum;
}

/** Kopyalar: kaynakta görüntüleyen, hedefte düzenleyen rolü; kopyanın sahibi ve kotası hedefin sahibi. */
function node_copy(int $u, string $id, ?string $newParentId, bool $alwaysSuffix = false): array
{
    return of_tx(function () use ($u, $id, $newParentId, $alwaysSuffix) {
        tree_lock_node($u, $newParentId);
        $node = node_get($u, $id);
        $folder = node_folder($u, $newParentId, 'editor');
        $dst = folder_owner($u, $folder);
        $target = $folder['id'] ?? null;
        if ($node['kind'] === 'folder' && $dst === (int) $node['user_id'] && node_is_within($dst, $target, $node['id'])) {
            throw new ValidationError('invalid_parent', 'parent_id');
        }
        quota_check($dst, node_tree_size($u, $node));
        $name = $node['name'];
        if ($alwaysSuffix || name_taken($dst, $target, $name)) {
            $name = name_free_variant($dst, $target, $name, t('files.copy_suffix'));
        }
        $newId = node_copy_into($dst, $u, $node, $target, $name);
        activity_log($newId, $u, 'copy', $node['name']);
        return node_get($u, $newId);
    });
}

/** Düğümü (alt ağacıyla) $dst kullanıcısının ağacına kopyalar; $actor oluşturan olarak yazılır. */
function node_copy_into(int $dst, int $actor, array $node, ?string $parentId, string $name): string
{
    $newId = node_insert($dst, $parentId, $node['kind'], $name, (int) $node['size'], (string) $node['mime'], $actor, $node['shortcut_target_id'] ?? null);
    if (($node['color'] ?? null) !== null || ($node['description'] ?? null) !== null) {
        db_exec('UPDATE nodes SET color = ?, description = ? WHERE id = ?', [$node['color'] ?? null, $node['description'] ?? null, $newId]);
    }
    if ($node['kind'] === 'file' && $node['current_version_id'] !== null) {
        $v = db_row('SELECT * FROM file_versions WHERE id = ?', [$node['current_version_id']]);
        blob_ref($v['blob_sha256']);
        db_exec('INSERT INTO file_versions (node_id, blob_sha256, size, created_at, created_by, source, client_modified_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$newId, $v['blob_sha256'], $v['size'], now_utc(), $actor, $v['source'], $v['client_modified_at'] ?? null]);
        db_exec('UPDATE nodes SET current_version_id = ? WHERE id = ?', [(int) db()->lastInsertId(), $newId]);
        quota_add($dst, (int) $v['size']);
        // Kopya, kaynağın tarihini taşır (içerik tarihi önbellekten; yükleme tarihi kaynağınki).
        db_exec('UPDATE nodes SET content_date = ?, content_date_source = ? WHERE id = ?', [$node['content_date'] ?? null, $node['content_date_source'] ?? null, $newId]);
        if (($node['content_date_source'] ?? null) === null && function_exists('node_date_after_write')) {
            node_date_after_write($newId);
        }
    }
    change_record($dst, $newId, 'create');
    if ($node['kind'] === 'folder') {
        foreach (db_all('SELECT * FROM nodes WHERE user_id = ? AND parent_id = ? AND trashed_at IS NULL', [(int) $node['user_id'], $node['id']]) as $c) {
            node_copy_into($dst, $actor, $c, $newId, $c['name']);
        }
    }
    return $newId;
}

/** Yıldız: sahip için düğümün kendisinde, diğerleri için kişisel (node_stars). */
function node_set_starred(int $u, string $id, bool $on): array
{
    return of_tx(function () use ($u, $id, $on) {
        $node = node_get($u, $id);
        if ($node['_access'] !== 'owner') {
            if ($on) {
                db_exec('INSERT IGNORE INTO node_stars (user_id, node_id, created_at) VALUES (?, ?, ?)', [$u, $id, now_utc()]);
            } else {
                db_exec('DELETE FROM node_stars WHERE user_id = ? AND node_id = ?', [$u, $id]);
            }
            return $node;
        }
        if ((bool) $node['is_starred'] === $on) {
            return $node;
        }
        return node_update($u, $node, ['is_starred' => $on ? 1 : 0], 'update');
    });
}

/** Alt ağaçtaki tüm düğüm kimlikleri (düğümün kendisi hariç); $sameTrash verilirse yalnız o çöp zamanıyla gidenler. */
function node_descendants(int $o, string $id, ?string $sameTrash = null): array
{
    $out = [];
    $queue = [$id];
    while ($queue) {
        $batch = array_splice($queue, 0, 500);
        $sql = 'SELECT id FROM nodes WHERE user_id = ? AND parent_id IN (' . db_in($batch) . ')';
        $args = array_merge([$o], $batch);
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

/** Çöpe taşır (düzenleyen). Paylaşılan ağaçta çöp, sahibin çöpüdür. */
function node_trash(int $u, string $id): void
{
    of_tx(function () use ($u, $id) {
        $o = tree_lock_node($u, $id);
        $node = node_access($u, $id, 'editor');
        $now = now_utc();
        $kids = array_values(array_filter(node_descendants($o, $id), fn($k) => db_val('SELECT trashed_at FROM nodes WHERE id = ?', [$k]) === null));
        foreach (array_chunk($kids, 500) as $chunk) {
            db_exec('UPDATE nodes SET trashed_at = ?, trashed_root = 0 WHERE user_id = ? AND id IN (' . db_in($chunk) . ')', array_merge([$now, $o], $chunk));
        }
        node_update($o, $node, ['trashed_at' => $now, 'trashed_root' => 1], 'trash');
        activity_log($id, $u, 'trash');
    });
}

/** Çöpteki kök (yalnız sahip görür). */
function trash_root(int $u, string $id): array
{
    $node = node_get($u, $id, true);
    if ($node['trashed_at'] === null || !(int) $node['trashed_root'] || $node['_access'] !== 'owner') {
        throw new ApiError(409, 'not_in_trash', t('common.not_found'));
    }
    return $node;
}

/**
 * Geri yüklenecek çöp kökü: sahip her zaman; sahip olmayan yalnız düğümü kendisi çöpe attıysa ve
 * (üst klasörler üzerinden) hâlâ düzenleyen rolü varsa. Diğer durumlar 404.
 */
function trash_root_restorable(int $u, string $id): array
{
    if (!is_uuid($id)) {
        node_not_found();
    }
    $row = db_row(NODE_SELECT . ' WHERE n.id = ?', [$id]);
    if ($row === null || (int) $row['user_id'] === $u) {
        return trash_root($u, $id);
    }
    $role = node_role($u, $row);
    if ($role === null || $row['trashed_at'] === null || !(int) $row['trashed_root'] || role_rank($role) < role_rank('editor')) {
        node_not_found();
    }
    $by = db_val("SELECT user_id FROM node_activity WHERE node_id = ? AND action = 'trash' ORDER BY id DESC LIMIT 1", [$id]);
    if ($by === null || (int) $by !== $u) {
        node_not_found();
    }
    return node_annotate($u, $row, $role);
}

/** Çöpten geri yükler (sahip ya da çöpe atan düzenleyen); düğüm sahibinin ağacında eski yerine döner. */
function node_restore(int $u, string $id): array
{
    return of_tx(function () use ($u, $id) {
        $o = tree_lock_node($u, $id);
        $node = trash_root_restorable($u, $id);
        $parent = $node['parent_id'] !== null ? db_row('SELECT id, trashed_at FROM nodes WHERE id = ? AND user_id = ?', [$node['parent_id'], $o]) : null;
        $target = ($parent !== null && $parent['trashed_at'] === null) ? $parent['id'] : null;
        if ($o !== $u && $target === null && $node['parent_id'] !== null) {
            node_not_found(); // üst klasör de çöpteyse yalnız sahip geri yükler (sahibin köküne düşerdi)
        }
        $name = name_taken($o, $target, $node['name']) ? name_free_variant($o, $target, $node['name'], t('files.restored_suffix')) : $node['name'];
        $kids = node_descendants($o, $id, $node['trashed_at']);
        foreach (array_chunk($kids, 500) as $chunk) {
            db_exec('UPDATE nodes SET trashed_at = NULL WHERE user_id = ? AND id IN (' . db_in($chunk) . ')', array_merge([$o], $chunk));
        }
        $r = node_update($o, $node, ['trashed_at' => null, 'trashed_root' => 0, 'parent_id' => $target, 'name' => $name, 'name_key' => name_key($name)], 'restore');
        activity_log($id, $u, 'restore');
        return $r;
    });
}

/** Tek düğümü (alt öğeleri olmadan) kalıcı siler: sürümler, blob sayaçları, kota, paylaşımlar, üyelik, yorum, yıldız, etkinlik. */
function node_delete_one(int $o, string $id): void
{
    $bytes = 0;
    foreach (db_all('SELECT blob_sha256, size FROM file_versions WHERE node_id = ?', [$id]) as $v) {
        blob_release($v['blob_sha256']);
        $bytes += (int) $v['size'];
    }
    db_exec('DELETE FROM file_versions WHERE node_id = ?', [$id]);
    db_exec('DELETE FROM shares WHERE node_id = ? AND user_id = ?', [$id, $o]);
    foreach (['node_members', 'node_comments', 'node_stars', 'node_activity'] as $t) {
        db_exec("DELETE FROM $t WHERE node_id = ?", [$id]);
    }
    db_exec('DELETE FROM nodes WHERE id = ? AND user_id = ?', [$id, $o]);
    if ($bytes > 0) {
        quota_add($o, -$bytes);
    }
    change_record($o, $id, 'delete');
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
