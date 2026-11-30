<?php
/**
 * OwnFiles — Google Drive eşdeğerliği uçları (docs/superpowers/specs/2026-11-30-drive-parity-and-ios-design.md §4):
 * kişilerle paylaşım (üyeler), benimle paylaşılanlar, yıldızlılar, etkinlik, yorumlar, kısayollar, renk/açıklama,
 * kopyasını oluştur.
 * Erişim her zaman node_access() üzerinden: erişimi olmayana 404, rolü yetmeyene 403.
 */
declare(strict_types=1);

/** Klasör renkleri (Drive'ın 24 renginden 12'si). */
const FOLDER_COLORS = ['#ac725e', '#f83a22', '#ff7537', '#fad165', '#16a765', '#7bd148', '#42d692', '#9fe1e7', '#4986e7', '#9a9cff', '#cd74e6', '#c2c2c2'];
const COMMENT_MAX = 4000;
const DESCRIPTION_MAX = 1000;
const ACTIVITY_SCAN_MAX = 5000;

/* --------------------------------------------------------------- üyeler (W1) */

function member_role_valid($role): string
{
    if (!is_string($role) || !in_array($role, MEMBER_ROLES, true)) {
        throw new ValidationError('invalid_role', 'role');
    }
    return $role;
}

function member_json(array $r, ?string $inheritedFrom = null): array
{
    return ['user_id' => (int) $r['user_id'], 'name' => (string) $r['name'], 'email' => (string) $r['email'], 'role' => $r['role'], 'inherited_from' => $inheritedFrom];
}

/** {owner:{id,name,email}, members:[…]} — doğrudan ve üst klasörlerden gelen üyeler (kişi başına en yüksek rol). */
function members_list(int $u, string $id): array
{
    $node = node_get($u, $id);
    $o = (int) $node['user_id'];
    $chain = node_chain($o, $node['id']);
    $best = [];
    $rows = db_all('SELECT m.node_id, m.user_id, m.role, us.name, us.email FROM node_members m JOIN users us ON us.id = m.user_id
        WHERE m.node_id IN (' . db_in($chain) . ')', $chain);
    foreach ($rows as $r) {
        $uid = (int) $r['user_id'];
        $cur = $best[$uid] ?? null;
        $better = $cur === null || role_rank($r['role']) > role_rank($cur['role'])
            || (role_rank($r['role']) === role_rank($cur['role']) && $r['node_id'] === $node['id']);
        if ($better) {
            $best[$uid] = $r;
        }
    }
    usort($best, fn($a, $b) => strcmp(mb_strtolower((string) $a['name']), mb_strtolower((string) $b['name'])) ?: (int) $a['user_id'] <=> (int) $b['user_id']);
    $owner = db_row('SELECT id, name, email FROM users WHERE id = ?', [$o]);
    return [
        'owner' => ['id' => $o, 'name' => (string) ($owner['name'] ?? ''), 'email' => (string) ($owner['email'] ?? '')],
        'members' => array_map(fn($r) => member_json($r, $r['node_id'] === $node['id'] ? null : $r['node_id']), $best),
    ];
}

/** Doğrudan üyelik satırı (kullanıcı bilgisiyle) ya da null. */
function member_row(string $nodeId, int $userId): ?array
{
    return db_row('SELECT m.node_id, m.user_id, m.role, us.name, us.email FROM node_members m JOIN users us ON us.id = m.user_id WHERE m.node_id = ? AND m.user_id = ?', [$nodeId, $userId]);
}

/** Üye ekler ya da rolünü günceller (sahip veya düzenleyen). Kullanıcı yoksa 404 user_not_found. */
function member_add(int $u, string $id, $email, $role): array
{
    $role = member_role_valid($role);
    $node = node_access($u, $id, 'editor');
    $target = is_string($email) && trim($email) !== '' ? user_find_by_email($email) : null;
    if ($target === null || $target['status'] !== 'active') {
        throw new ApiError(404, 'user_not_found', t('files.user_not_found'));
    }
    if ((int) $target['id'] === (int) $node['user_id']) {
        throw new ValidationError('owner_cannot_be_member', 'email');
    }
    db_exec('INSERT INTO node_members (node_id, user_id, role, created_by, created_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE role = VALUES(role)',
        [$node['id'], $target['id'], $role, $u, now_utc()]);
    activity_log($node['id'], $u, 'member_add', $target['email'] . ' (' . $role . ')');
    return member_json(member_row($node['id'], (int) $target['id']));
}

function member_update(int $u, string $id, int $userId, $role): array
{
    $role = member_role_valid($role);
    $node = node_access($u, $id, 'editor');
    $m = member_row($node['id'], $userId) ?? node_not_found();
    db_exec('UPDATE node_members SET role = ? WHERE node_id = ? AND user_id = ?', [$role, $node['id'], $userId]);
    activity_log($node['id'], $u, 'member_update', $m['email'] . ' (' . $role . ')');
    return member_json(member_row($node['id'], $userId));
}

/** Üyeyi çıkarır: sahip veya düzenleyen; üye kendini de çıkarabilir. */
function member_remove(int $u, string $id, int $userId): void
{
    $node = $userId === $u ? node_get($u, $id) : node_access($u, $id, 'editor');
    $m = member_row($node['id'], $userId) ?? node_not_found();
    db_exec('DELETE FROM node_members WHERE node_id = ? AND user_id = ?', [$node['id'], $userId]);
    activity_log($node['id'], $u, 'member_remove', (string) $m['email']);
}

/** Bana doğrudan paylaşılan kökler (üst klasörü de bana paylaşılmış olanlar hariç), en yeni paylaşım önce. */
function shared_with_me(int $u): array
{
    $out = [];
    foreach (db_all('SELECT m.node_id, m.role FROM node_members m JOIN nodes n ON n.id = m.node_id
        WHERE m.user_id = ? AND n.trashed_at IS NULL AND n.user_id <> ? ORDER BY m.created_at DESC, n.name', [$u, $u]) as $m) {
        $row = db_row(NODE_SELECT . ' WHERE n.id = ?', [$m['node_id']]);
        if ($row === null) {
            continue;
        }
        $ancestors = array_slice(node_chain((int) $row['user_id'], $row['id']), 1);
        if (member_best($u, $ancestors) !== null) {
            continue;
        }
        $out[] = node_annotate($u, $row, $m['role']);
    }
    return $out;
}

/** Yıldızlılar: kendi düğümlerim + erişebildiğim düğümlerdeki kişisel yıldızlarım. */
function starred_list(int $u): array
{
    $own = array_map(fn($r) => node_annotate($u, $r, 'owner'),
        db_all(NODE_SELECT . " WHERE n.user_id = ? AND n.is_starred = 1 AND n.trashed_at IS NULL ORDER BY n.kind = 'folder' DESC, n.name", [$u]));
    $others = [];
    foreach (db_all(NODE_SELECT . " JOIN node_stars s ON s.node_id = n.id AND s.user_id = ? WHERE n.trashed_at IS NULL AND n.user_id <> ? ORDER BY n.kind = 'folder' DESC, n.name", [$u, $u]) as $r) {
        $role = node_role($u, $r);
        if ($role !== null) {
            $others[] = node_annotate($u, $r, $role);
        }
    }
    return array_merge($own, $others);
}

/* -------------------------------------------------------------- etkinlik (W2) */

/** Düğümün (klasörse alt öğelerinin de) etkinliği, yeni önce. "open" kayıtları gösterilmez. */
function activity_list(int $u, string $id, int $limit = 50): array
{
    $node = node_get($u, $id);
    $limit = max(1, min(200, $limit));
    $ids = [$node['id']];
    if ($node['kind'] === 'folder') {
        $ids = array_merge($ids, array_slice(node_descendants((int) $node['user_id'], $node['id']), 0, ACTIVITY_SCAN_MAX));
    }
    $rows = [];
    foreach (array_chunk($ids, 1000) as $chunk) {
        $rows = array_merge($rows, db_all("SELECT a.id, a.node_id, a.user_id, a.action, a.detail, a.at, us.name AS user_name, n.name AS node_name
            FROM node_activity a LEFT JOIN users us ON us.id = a.user_id LEFT JOIN nodes n ON n.id = a.node_id
            WHERE a.node_id IN (" . db_in($chunk) . ") AND a.action <> 'open' ORDER BY a.at DESC, a.id DESC LIMIT $limit", $chunk));
    }
    usort($rows, fn($x, $y) => strcmp($y['at'], $x['at']) ?: (int) $y['id'] <=> (int) $x['id']);
    return array_map(fn($r) => [
        'at' => iso($r['at']),
        'user' => ['id' => (int) $r['user_id'], 'name' => (string) ($r['user_name'] ?? '')],
        'action' => $r['action'],
        'detail' => $r['detail'],
        'node' => ['id' => $r['node_id'], 'name' => (string) ($r['node_name'] ?? '')],
    ], array_slice($rows, 0, $limit));
}

/** Açma kaydı (Ana sayfa önerileri için); aynı kişi/düğüm için 10 dakikada bir. */
function activity_open(int $u, string $nodeId): void
{
    $recent = db_val("SELECT 1 FROM node_activity WHERE user_id = ? AND node_id = ? AND action = 'open' AND at > ? LIMIT 1", [$u, $nodeId, gmdate('Y-m-d H:i:s', time() - 600)]);
    if ($recent === null) {
        activity_log($nodeId, $u, 'open');
    }
}

/* -------------------------------------------------------------- yorumlar (W3) */

function comment_json(array $r): array
{
    return ['id' => (int) $r['id'], 'user' => ['id' => (int) $r['user_id'], 'name' => (string) ($r['user_name'] ?? '')], 'body' => $r['body'], 'created_at' => iso($r['created_at'])];
}

const COMMENT_SELECT = 'SELECT c.*, us.name AS user_name FROM node_comments c LEFT JOIN users us ON us.id = c.user_id';

function comments_list(int $u, string $id): array
{
    $node = node_get($u, $id);
    return array_map('comment_json', db_all(COMMENT_SELECT . ' WHERE c.node_id = ? ORDER BY c.created_at, c.id', [$node['id']]));
}

/** Yorum ekler (yorumcu ve üstü). Gövde düz metindir; istemci HTML olarak göstermez. */
function comment_add(int $u, string $id, $body): array
{
    $node = node_access($u, $id, 'commenter');
    $body = is_string($body) ? trim(str_replace("\r\n", "\n", $body)) : '';
    if ($body === '' || mb_strlen($body) > COMMENT_MAX || !mb_check_encoding($body, 'UTF-8')) {
        throw new ValidationError('invalid_body', 'body');
    }
    db_exec('INSERT INTO node_comments (node_id, user_id, body, created_at) VALUES (?, ?, ?, ?)', [$node['id'], $u, $body, now_utc()]);
    $cid = (int) db()->lastInsertId();
    activity_log($node['id'], $u, 'comment', mb_substr($body, 0, 100));
    return comment_json(db_row(COMMENT_SELECT . ' WHERE c.id = ?', [$cid]));
}

/** Yorumu siler: yorumun sahibi ya da dosyanın sahibi; erişimi olmayana 404, diğerlerine 403. */
function comment_delete(int $u, int $commentId): void
{
    $c = db_row('SELECT * FROM node_comments WHERE id = ?', [$commentId]) ?? node_not_found();
    $node = node_get($u, $c['node_id']);
    if ((int) $c['user_id'] !== $u && $node['_access'] !== 'owner') {
        node_forbidden();
    }
    db_exec('DELETE FROM node_comments WHERE id = ?', [$commentId]);
}

/* ------------------------------------------------------------- kısayollar (W4) */

/** Hedefe işaret eden kısayol oluşturur (hedefte görüntüleyen, klasörde düzenleyen rolü). */
function shortcut_create(int $u, $targetId, ?string $parentId): array
{
    return of_tx(function () use ($u, $targetId, $parentId) {
        tree_lock_node($u, $parentId);
        $target = node_get($u, is_string($targetId) ? $targetId : '');
        if ($target['kind'] === 'shortcut') {
            throw new ValidationError('invalid_target', 'target_id');
        }
        $folder = node_folder($u, $parentId, 'editor');
        $o = folder_owner($u, $folder);
        $pid = $folder['id'] ?? null;
        $name = name_taken($o, $pid, $target['name']) ? name_free_numbered($o, $pid, $target['name']) : $target['name'];
        $id = node_insert($o, $pid, 'shortcut', $name, 0, '', $u, $target['id']);
        change_record($o, $id, 'create');
        activity_log($id, $u, 'shortcut', $target['name']);
        return node_get($u, $id);
    });
}

/* -------------------------------------------------------- renk / açıklama (W5) */

/** PATCH'teki color/description alanlarını uygular (düzenleyen). Değişiklik yoksa düğümü olduğu gibi döner. */
function node_set_meta(int $u, string $id, array $b): array
{
    $node = node_access($u, $id, 'editor');
    $set = [];
    if (array_key_exists('color', $b)) {
        $color = $b['color'] === null || $b['color'] === '' ? null : strtolower((string) $b['color']);
        if ($color !== null && ($node['kind'] !== 'folder' || !in_array($color, FOLDER_COLORS, true))) {
            throw new ValidationError('invalid_color', 'color');
        }
        if ($color !== $node['color']) {
            $set['color'] = $color;
        }
    }
    if (array_key_exists('description', $b)) {
        $desc = $b['description'] === null ? null : trim((string) $b['description']);
        $desc = $desc === '' ? null : $desc;
        if ($desc !== null && mb_strlen($desc) > DESCRIPTION_MAX) {
            throw new ValidationError('description_too_long', 'description');
        }
        if ($desc !== $node['description']) {
            $set['description'] = $desc;
        }
    }
    if ($set === []) {
        return $node;
    }
    $r = node_update((int) $node['user_id'], $node, $set, 'update');
    activity_log($node['id'], $u, 'edit', implode(',', array_keys($set)));
    return $r;
}

/* ------------------------------------------------------ kopyasını oluştur (W13) */

/** Aynı klasörde "ad (kopya)"; o klasörde düzenleme yetkisi yoksa kendi köküne. */
function node_copy_here(int $u, string $id): array
{
    $node = node_get($u, $id);
    $target = null;
    if ($node['parent_id'] !== null) {
        try {
            $target = node_folder($u, $node['parent_id'], 'editor')['id'];
        } catch (ApiError $e) {
            $target = null;
        }
    }
    return node_copy($u, $id, $target, true);
}

/* ----------------------------------------------------------------- yollar */

function api_drive_routes(?array $user, array $body, array $query, string $uuid): array
{
    return [
        ['GET', "#^/v1/nodes/$uuid/members$#", fn($m) => api_ok(members_list(api_uid($user), $m[1]))],
        ['POST', "#^/v1/nodes/$uuid/members$#", fn($m) => api_ok(['member' => member_add(api_uid($user), $m[1], $body['email'] ?? null, $body['role'] ?? null)], 201)],
        ['PATCH', "#^/v1/nodes/$uuid/members/(\d+)$#", fn($m) => api_ok(['member' => member_update(api_uid($user), $m[1], (int) $m[2], $body['role'] ?? null)])],
        ['DELETE', "#^/v1/nodes/$uuid/members/(\d+)$#", function ($m) use ($user) { member_remove(api_uid($user), $m[1], (int) $m[2]); return api_ok(['ok' => true]); }],
        ['GET', '#^/v1/shared-with-me$#', fn() => api_nodes_out(shared_with_me(api_uid($user)))],
        ['GET', '#^/v1/starred$#', fn() => api_nodes_out(starred_list(api_uid($user)))],
        ['GET', "#^/v1/nodes/$uuid/activity$#", fn($m) => api_ok(['activity' => activity_list(api_uid($user), $m[1], (int) ($query['limit'] ?? 50))])],
        ['GET', "#^/v1/nodes/$uuid/comments$#", fn($m) => api_ok(['comments' => comments_list(api_uid($user), $m[1])])],
        ['POST', "#^/v1/nodes/$uuid/comments$#", fn($m) => api_ok(['comment' => comment_add(api_uid($user), $m[1], $body['body'] ?? null)], 201)],
        ['DELETE', '#^/v1/comments/(\d+)$#', function ($m) use ($user) { comment_delete(api_uid($user), (int) $m[1]); return api_ok(['ok' => true]); }],
        ['POST', '#^/v1/shortcuts$#', fn() => api_ok(['node' => node_json(shortcut_create(api_uid($user), $body['target_id'] ?? null, api_opt_id($body, 'parent_id')))], 201)],
        ['POST', "#^/v1/nodes/$uuid/copy-here$#", fn($m) => api_ok(['node' => node_json(node_copy_here(api_uid($user), $m[1]))], 201)],
    ];
}
