<?php
/**
 * OwnFiles — Google Drive eşdeğerliği uçları (docs/superpowers/specs/2026-11-30-drive-parity-and-ios-design.md §4):
 * kişilerle paylaşım (üyeler), benimle paylaşılanlar, yıldızlılar.
 * Erişim her zaman node_access() üzerinden: erişimi olmayana 404, rolü yetmeyene 403.
 */
declare(strict_types=1);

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
    ];
}
