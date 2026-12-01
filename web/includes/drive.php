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
    $owner = $node['_access'] === 'owner'; // çöpteki alt öğelerin etkinliğini yalnız sahip görür
    $limit = max(1, min(200, $limit));
    $ids = [$node['id']];
    if ($node['kind'] === 'folder') {
        $ids = array_merge($ids, array_slice(node_descendants((int) $node['user_id'], $node['id']), 0, ACTIVITY_SCAN_MAX));
    }
    $rows = [];
    foreach (array_chunk($ids, 1000) as $chunk) {
        $rows = array_merge($rows, db_all("SELECT a.id, a.node_id, a.user_id, a.action, a.detail, a.at, us.name AS user_name, n.name AS node_name
            FROM node_activity a LEFT JOIN users us ON us.id = a.user_id LEFT JOIN nodes n ON n.id = a.node_id
            WHERE a.node_id IN (" . db_in($chunk) . ") AND a.action <> 'open'" . ($owner ? '' : ' AND n.trashed_at IS NULL') . "
            ORDER BY a.at DESC, a.id DESC LIMIT $limit", $chunk));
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

/* ---------------------------------------------------------- gelişmiş arama (W6) */

const SEARCH_TYPES = [
    'document' => ['application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.oasis.opendocument.text', 'application/rtf', 'text/plain', 'text/markdown'],
    'spreadsheet' => ['application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.oasis.opendocument.spreadsheet', 'text/csv'],
    'presentation' => ['application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/vnd.oasis.opendocument.presentation'],
    'pdf' => ['application/pdf'],
    'archive' => ['application/zip', 'application/x-7z-compressed', 'application/vnd.rar', 'application/gzip', 'application/x-tar'],
];
const SEARCH_SHARED_MAX = 20000;

/** Kullanıcının saat diliminde bir anı UTC 'Y-m-d H:i:s' olarak verir. */
function search_tz(int $u): DateTimeZone
{
    try {
        return new DateTimeZone((string) (db_val('SELECT timezone FROM users WHERE id = ?', [$u]) ?: 'UTC'));
    } catch (Throwable $e) {
        return new DateTimeZone('UTC');
    }
}

function search_utc(DateTimeImmutable $d): string
{
    return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** after/before: tarih (YYYY-MM-DD, kullanıcının saat diliminde; before o günü kapsar) ya da ISO-8601 an. */
function search_date($v, string $field, DateTimeZone $tz, bool $endOfDay): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    $v = (string) $v;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, $tz);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            throw new ValidationError('invalid_date', $field);
        }
        return search_utc($endOfDay ? $d->modify('+1 day') : $d);
    }
    $utc = api_iso_to_utc($v);
    if ($utc === null || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $v)) {
        throw new ValidationError('invalid_date', $field);
    }
    return $utc;
}

/** Bana paylaşılan ağaçlardaki (çöpte olmayan) tüm düğüm kimlikleri. */
function shared_tree_ids(int $u): array
{
    $ids = [];
    foreach (db_all('SELECT m.node_id, n.user_id FROM node_members m JOIN nodes n ON n.id = m.node_id WHERE m.user_id = ? AND n.user_id <> ? AND n.trashed_at IS NULL', [$u, $u]) as $m) {
        $ids[$m['node_id']] = true;
        foreach (node_descendants((int) $m['user_id'], $m['node_id']) as $d) {
            $ids[$d] = true;
            if (count($ids) >= SEARCH_SHARED_MAX) {
                break 2;
            }
        }
    }
    return array_keys($ids);
}

/**
 * Gelişmiş arama: q (ad içinde), type, modified, after, before, day, owner=me|others, starred=1, in=<klasör>.
 * Kendi düğümlerim ve bana paylaşılanlar; çöp hariç. Sorgu ve filtre yoksa boş.
 */
function search_nodes(int $u, array $q): array
{
    $term = trim((string) (Normalizer::normalize((string) ($q['q'] ?? ''), Normalizer::FORM_C) ?: ''));
    if (mb_strlen($term) > 200) {
        return [];
    }
    $limit = max(1, min(200, (int) ($q['limit'] ?? 100)));
    $where = ['n.trashed_at IS NULL'];
    $args = [];
    $filtered = $term !== '';
    if ($term !== '') {
        $where[] = 'n.name LIKE ?';
        $args[] = '%' . addcslashes($term, '%_\\') . '%';
    }
    $type = (string) ($q['type'] ?? '');
    if ($type !== '') {
        $filtered = true;
        if ($type === 'folder' || $type === 'shortcut') {
            $where[] = 'n.kind = ?';
            $args[] = $type;
        } elseif (in_array($type, ['image', 'video', 'audio'], true)) {
            $where[] = "n.kind = 'file' AND n.mime LIKE ?";
            $args[] = $type . '/%';
        } elseif (isset(SEARCH_TYPES[$type])) {
            $where[] = "n.kind = 'file' AND n.mime IN (" . db_in(SEARCH_TYPES[$type]) . ')';
            $args = array_merge($args, SEARCH_TYPES[$type]);
        } else {
            throw new ValidationError('invalid_type', 'type');
        }
    }
    $tz = search_tz($u);
    $now = new DateTimeImmutable('now', $tz);
    $from = $to = null;
    $modified = (string) ($q['modified'] ?? '');
    if ($modified !== '') {
        [$from, $to] = match ($modified) {
            'today' => [search_utc($now->setTime(0, 0)), null],
            '7d' => [search_utc($now->modify('-7 days')), null],
            '30d' => [search_utc($now->modify('-30 days')), null],
            'this_year' => [search_utc($now->setDate((int) $now->format('Y'), 1, 1)->setTime(0, 0)), null],
            'last_year' => [search_utc($now->setDate((int) $now->format('Y') - 1, 1, 1)->setTime(0, 0)), search_utc($now->setDate((int) $now->format('Y'), 1, 1)->setTime(0, 0))],
            default => throw new ValidationError('invalid_modified', 'modified'),
        };
    }
    $after = search_date($q['after'] ?? null, 'after', $tz, false);
    $before = search_date($q['before'] ?? null, 'before', $tz, true);
    foreach ([['>=', $from], ['<', $to], ['>=', $after], ['<', $before]] as [$op, $val]) {
        if ($val !== null) {
            $where[] = NODE_DATE_SQL . " $op ?"; // dosyanın kendi tarihi (content_date ?? created_at; klasörde updated_at)
            $args[] = $val;
            $filtered = true;
        }
    }
    // day: o yerel günün tarihini taşıyan (dosyanın kendi tarihi), o gün oluşturulan ya da değiştirilen düğümler ("o günün dosyaları").
    $day = (string) ($q['day'] ?? '');
    if ($day !== '') {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            throw new ValidationError('invalid_date', 'day');
        }
        $dFrom = search_date($day, 'day', $tz, false);
        $dTo = search_date($day, 'day', $tz, true);
        $where[] = '((n.content_date >= ? AND n.content_date < ?) OR (n.created_at >= ? AND n.created_at < ?) OR (n.updated_at >= ? AND n.updated_at < ?))';
        array_push($args, $dFrom, $dTo, $dFrom, $dTo, $dFrom, $dTo);
        $filtered = true;
    }
    $owner = (string) ($q['owner'] ?? '');
    if (!in_array($owner, ['', 'me', 'others'], true)) {
        throw new ValidationError('invalid_owner', 'owner');
    }
    $starred = api_bool($q['starred'] ?? null);
    $filtered = $filtered || $starred || $owner !== '';
    $within = null;
    if (($q['in'] ?? '') !== '' && ($q['in'] ?? '') !== 'root') {
        $folder = node_folder($u, (string) $q['in']);
        $within = ['owner' => (int) $folder['user_id'], 'ids' => array_slice(node_descendants((int) $folder['user_id'], $folder['id']), 0, SEARCH_SHARED_MAX)];
        $filtered = true;
    }
    if (!$filtered) {
        return [];
    }
    $order = " ORDER BY n.kind = 'folder' DESC, " . NODE_DATE_SQL . " DESC LIMIT $limit";
    $cond = implode(' AND ', $where);
    $rows = [];
    // Kendi düğümlerim
    if ($owner !== 'others' && ($within === null || $within['owner'] === $u)) {
        $w = $cond . ' AND n.user_id = ?' . ($starred ? ' AND n.is_starred = 1' : '');
        $a = array_merge($args, [$u]);
        foreach (search_id_chunks($within['ids'] ?? null) as $chunk) {
            $sql = NODE_SELECT . ' WHERE ' . $w . ($chunk !== null ? ' AND n.id IN (' . db_in($chunk) . ')' : '') . $order;
            foreach (db_all($sql, $chunk !== null ? array_merge($a, $chunk) : $a) as $r) {
                $rows[] = node_annotate($u, $r, 'owner');
            }
        }
    }
    // Bana paylaşılanlar
    if ($owner !== 'me' && ($within === null || $within['owner'] !== $u)) {
        $ids = $within !== null ? $within['ids'] : shared_tree_ids($u);
        $w = $cond . ' AND n.user_id <> ?' . ($starred ? ' AND EXISTS (SELECT 1 FROM node_stars s WHERE s.node_id = n.id AND s.user_id = ?)' : '');
        $a = array_merge($args, [$u], $starred ? [$u] : []);
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (db_all(NODE_SELECT . ' WHERE ' . $w . ' AND n.id IN (' . db_in($chunk) . ')' . $order, array_merge($a, $chunk)) as $r) {
                $role = node_role($u, $r);
                if ($role !== null) {
                    $rows[] = node_annotate($u, $r, $role);
                }
            }
        }
    }
    $date = fn(array $r) => (string) ($r['kind'] === 'folder' ? $r['updated_at'] : ($r['content_date'] ?? $r['created_at']));
    usort($rows, fn($x, $y) => (($y['kind'] === 'folder') <=> ($x['kind'] === 'folder')) ?: strcmp($date($y), $date($x)));
    return array_slice($rows, 0, $limit);
}

/** Kimlik kısıtı yoksa tek bir null, varsa 1000'lik parçalar. */
function search_id_chunks(?array $ids): array
{
    return $ids === null ? [null] : array_chunk($ids, 1000);
}

/* ------------------------------------------------------- depolama, ana sayfa (W7, W8) */

/** {used_bytes, quota_bytes, trash_bytes, versions_bytes, files:[Node]} — en büyük dosyalar önce. */
function storage_overview(int $u, int $limit, int $offset): array
{
    $limit = max(1, min(200, $limit));
    $offset = max(0, $offset);
    $usage = api_usage(user_find($u) ?? api_not_found())['json'];
    $files = db_all(NODE_SELECT . " WHERE n.user_id = ? AND n.kind = 'file' AND n.trashed_at IS NULL ORDER BY n.size DESC, n.name LIMIT $limit OFFSET $offset", [$u]);
    return $usage + ['files' => array_map(fn($r) => node_json(node_annotate($u, $r, 'owner')), $files)];
}

/** Ana sayfa önerileri: son 30 günde açtığım/düzenlediğim dosyalar ve en çok çalıştığım klasörler. */
function home_suggestions(int $u): array
{
    $since = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    $rows = db_all("SELECT a.node_id, MAX(a.at) AS last_at, MAX(a.id) AS last_id, COUNT(*) AS hits, n.kind, n.parent_id
        FROM node_activity a JOIN nodes n ON n.id = a.node_id
        WHERE a.user_id = ? AND a.at >= ? AND n.trashed_at IS NULL
        GROUP BY a.node_id, n.kind, n.parent_id ORDER BY last_at DESC, last_id DESC LIMIT 500", [$u, $since]);
    $recent = [];
    $folderHits = [];
    foreach ($rows as $r) {
        $folder = $r['kind'] === 'folder' ? $r['node_id'] : $r['parent_id'];
        if ($folder !== null) {
            $folderHits[$folder] = ($folderHits[$folder] ?? 0) + (int) $r['hits'];
        }
        if ($r['kind'] === 'file' && count($recent) < 20) {
            $n = home_node($u, $r['node_id']);
            if ($n !== null) {
                $recent[] = $n;
            }
        }
    }
    arsort($folderHits);
    $folders = [];
    foreach (array_keys($folderHits) as $fid) {
        $n = home_node($u, (string) $fid);
        if ($n !== null && $n['kind'] === 'folder') {
            $folders[] = $n;
        }
        if (count($folders) >= 8) {
            break;
        }
    }
    return ['recent' => $recent, 'folders' => $folders];
}

/** Erişilebilir, çöpte olmayan düğümün JSON'u ya da null. */
function home_node(int $u, string $id): ?array
{
    try {
        return node_json(node_get($u, $id));
    } catch (ApiError $e) {
        return null;
    }
}

/* ----------------------------------------------------------- metin belgesi (W9) */

const TEXT_MAX = 5242880; // 5 MB
const TEXT_EXTS = ['txt', 'md'];
const TEXT_MERGE_SECONDS = 60;

function text_content_valid($content): string
{
    if (!is_string($content) || strlen($content) > TEXT_MAX || !mb_check_encoding($content, 'UTF-8')) {
        throw new ValidationError('invalid_content', 'content');
    }
    return $content;
}

/** İçeriği depoya koyar (çağırana bir referans) ve özetini döner. */
function text_blob(string $content): string
{
    $sha = hash('sha256', $content);
    $tmp = storage_path('tmp') . '/text-' . bin2hex(random_bytes(8));
    if (file_put_contents($tmp, $content) !== strlen($content)) {
        @unlink($tmp);
        throw new RuntimeException('Metin diske yazılamadı (disk dolu olabilir)');
    }
    blob_put($tmp, $sha, true, true);
    return $sha;
}

/** Düğüm düzenlenebilir bir metin belgesi mi (.txt/.md, ≤ 5 MB)? Değilse 422 not_text. */
function text_assert(array $node): void
{
    $ext = strtolower((string) pathinfo($node['name'], PATHINFO_EXTENSION));
    if ($node['kind'] !== 'file' || !in_array($ext, TEXT_EXTS, true) || (int) $node['size'] > TEXT_MAX) {
        throw new ApiError(422, 'not_text', t('files.not_text'));
    }
}

/** Yeni .txt/.md belgesi (uzantı yoksa .txt). Aynı ad varsa 409 name_exists. */
function text_create(int $u, ?string $parentId, $name, $content, string $source): array
{
    $name = name_clean((string) $name);
    $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === '') {
        $name = name_clean($name . '.txt');
    } elseif (!in_array($ext, TEXT_EXTS, true)) {
        throw new ValidationError('invalid_extension', 'name');
    }
    $content = text_content_valid($content);
    $o = folder_owner($u, node_folder($u, $parentId, 'editor'));
    quota_check($o, strlen($content));
    $sha = text_blob($content);
    return file_put($u, $parentId, $name, $sha, strlen($content), $source, 'fail')['node'];
}

function text_get(int $u, string $id): array
{
    $node = node_get($u, $id);
    text_assert($node);
    $sha = $node['blob_sha256'];
    $content = $sha !== null && is_file(blob_path($sha)) ? file_get_contents(blob_path($sha)) : false;
    if ($content === false) {
        throw new ApiError(410, 'content_missing', 'Dosyanın içeriği diskte bulunamadı; yöneticiye bildirin.');
    }
    return ['content' => $content, 'node' => node_json($node)];
}

/**
 * Belgeyi kaydeder (düzenleyen). if_version tutmazsa 409 version_conflict. Güncel sürümü aynı kişi son
 * TEXT_MERGE_SECONDS saniyede oluşturduysa yeni sürüm açılmaz, o sürümün içeriği değiştirilir (otomatik kaydetme).
 */
function text_put(int $u, string $id, $content, ?int $ifVersion, string $source): array
{
    $content = text_content_valid($content);
    $peek = node_access($u, $id, 'editor');
    text_assert($peek);
    $sha = hash('sha256', $content);
    if ($sha === $peek['blob_sha256'] && ($ifVersion === null || $ifVersion === (int) $peek['version'])) {
        return $peek;
    }
    $sha = text_blob($content);
    $size = strlen($content);
    try {
        return of_tx(function () use ($u, $id, $sha, $size, $ifVersion, $source) {
            $o = tree_lock_node($u, $id);
            $node = node_access($u, $id, 'editor');
            text_assert($node);
            node_check_version($node, $ifVersion);
            if ($sha === $node['blob_sha256']) {
                blob_release($sha);
                return $node;
            }
            $cur = db_row('SELECT * FROM file_versions WHERE id = ?', [$node['current_version_id']]);
            $merge = $cur !== null && (int) $cur['created_by'] === $u && $cur['created_at'] >= gmdate('Y-m-d H:i:s', time() - TEXT_MERGE_SECONDS);
            if (!$merge) {
                quota_check($o, $size);
                return file_add_version($o, $node, $sha, $size, $source, $u, 'edit');
            }
            quota_check($o, max(0, $size - (int) $cur['size']));
            db_exec('UPDATE file_versions SET blob_sha256 = ?, size = ? WHERE id = ?', [$sha, $size, $cur['id']]);
            blob_release($cur['blob_sha256']);
            quota_add($o, $size - (int) $cur['size']);
            return node_update($o, $node, ['size' => $size], 'update');
        });
    } catch (Throwable $e) {
        blob_release($sha);
        throw $e;
    }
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
        ['GET', '#^/v1/storage$#', fn() => api_ok(storage_overview(api_uid($user), (int) ($query['limit'] ?? 50), (int) ($query['offset'] ?? 0)))],
        ['GET', '#^/v1/home$#', fn() => api_ok(home_suggestions(api_uid($user)))],
        ['POST', '#^/v1/files/text$#', fn() => api_ok(['node' => text_create(api_uid($user), api_opt_id($body, 'parent_id'), $body['name'] ?? '', $body['content'] ?? null, api_source())], 201)],
        ['GET', "#^/v1/nodes/$uuid/text$#", fn($m) => api_ok(text_get(api_uid($user), $m[1]))],
        ['PUT', "#^/v1/nodes/$uuid/text$#", fn($m) => api_ok(['node' => node_json(text_put(api_uid($user), $m[1], $body['content'] ?? null,
            isset($body['if_version']) && $body['if_version'] !== null ? (int) $body['if_version'] : null, api_source()))])],
        ['POST', "#^/v1/nodes/$uuid/copy-here$#", fn($m) => api_ok(['node' => node_json(node_copy_here(api_uid($user), $m[1]))], 201)],
    ];
}
