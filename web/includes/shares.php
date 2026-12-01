<?php
/**
 * OwnFiles — bağlantıyla paylaşım. Token 128 bit (22 karakter base64url), veritabanında yalnız sha256'sı.
 * Süresi dolan, iptal edilen ya da çöpteki düğümün bağlantısı 404. Paylaşım sayfası: web/f/index.php.
 */
declare(strict_types=1);

const SHARE_MIN_PASSWORD = 6;

function share_base_url(): string
{
    $b = (string) (site_setting('share.base_url') ?: config('app.url', ''));
    return rtrim($b, '/');
}

function share_token_new(): string
{
    return rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
}

function share_json(array $s): array
{
    $n = db_row('SELECT name, kind FROM nodes WHERE id = ?', [$s['node_id']]);
    return [
        'id' => (int) $s['id'],
        'node_id' => $s['node_id'],
        'node_name' => $n['name'] ?? null,
        'node_kind' => $n['kind'] ?? null,
        'has_password' => $s['password_hash'] !== null,
        'expires_at' => iso($s['expires_at']),
        'allow_download' => (bool) $s['allow_download'],
        'revoked_at' => iso($s['revoked_at']),
        'last_access_at' => iso($s['last_access_at']),
        'access_count' => (int) $s['access_count'],
        'created_at' => iso($s['created_at']),
    ];
}

/** Seçenekleri doğrular: [expires_at|null|false(değişmez), password_hash|null|false, allow_download|null]. */
function share_options(array $o): array
{
    $exp = false;
    if (array_key_exists('expires_in_days', $o)) {
        $d = $o['expires_in_days'];
        if ($d === null || $d === '' || $d === 0) {
            $exp = null;
        } elseif (in_array((int) $d, [1, 7, 30, 90, 365], true)) {
            $exp = gmdate('Y-m-d H:i:s', time() + (int) $d * 86400);
        } else {
            throw new ValidationError('invalid_expiry', 'expires_in_days');
        }
    }
    $pw = false;
    if (array_key_exists('password', $o)) {
        if ($o['password'] === null || $o['password'] === '') {
            $pw = null;
        } elseif (mb_strlen((string) $o['password']) < SHARE_MIN_PASSWORD) {
            throw new ValidationError('password_too_short', 'password');
        } else {
            $pw = password_hash((string) $o['password'], PASSWORD_DEFAULT);
        }
    }
    $dl = array_key_exists('allow_download', $o) ? (api_bool($o['allow_download']) ? 1 : 0) : null;
    return [$exp, $pw, $dl];
}

/** Bağlantı oluşturur: sahip ya da düzenleyen. Satırın user_id'si düğümün sahibi, created_by oluşturan. */
function share_create(int $u, string $nodeId, array $o): array
{
    $node = node_access($u, $nodeId, 'editor');
    [$exp, $pw, $dl] = share_options($o);
    $token = share_token_new();
    db_exec('INSERT INTO shares (user_id, created_by, node_id, token_hash, password_hash, expires_at, allow_download, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
        (int) $node['user_id'], $u, $node['id'], hash('sha256', $token), $pw ?: null, $exp ?: null, $dl ?? 1, now_utc(),
    ]);
    $id = (int) db()->lastInsertId();
    audit($u, 'share_create', $node['name'] . ' #' . $id);
    activity_log($node['id'], $u, 'share', 'link');
    return ['share' => share_json(share_row($u, $id)), 'url' => share_base_url() . '/f/' . $token];
}

/**
 * Bağlantıyı sahibi her zaman, oluşturan ise yalnız düğümde hâlâ düzenleyen (ya da üstü) rolü varken yönetir;
 * erişimini kaybeden oluşturan bağlantıyı göremez ve değiştiremez (404).
 */
function share_manageable(int $u, array $s): bool
{
    if ((int) $s['user_id'] === $u) {
        return true;
    }
    if ((int) $s['created_by'] !== $u) {
        return false;
    }
    $n = db_row('SELECT id, user_id, trashed_at FROM nodes WHERE id = ?', [$s['node_id']]);
    return $n !== null && $n['trashed_at'] === null && role_rank(node_role($u, $n)) >= role_rank('editor');
}

function share_row(int $u, int $id): array
{
    $s = db_row('SELECT * FROM shares WHERE id = ? AND (user_id = ? OR created_by = ?)', [$id, $u, $u]);
    if ($s === null || !share_manageable($u, $s)) {
        node_not_found();
    }
    return $s;
}

/** Etkin (iptal edilmemiş) ve yönetebildiğim paylaşımlar (bkz. share_manageable); $nodeId verilirse yalnız o düğümünkiler. */
function share_list(int $u, ?string $nodeId): array
{
    $sql = 'SELECT * FROM shares WHERE (user_id = ? OR created_by = ?) AND revoked_at IS NULL';
    $args = [$u, $u];
    if ($nodeId !== null) {
        $sql .= ' AND node_id = ?';
        $args[] = $nodeId;
    }
    $rows = array_filter(db_all($sql . ' ORDER BY created_at DESC', $args), fn($s) => share_manageable($u, $s));
    return array_map('share_json', array_values($rows));
}

function share_update(int $u, int $id, array $o): array
{
    $s = share_row($u, $id);
    [$exp, $pw, $dl] = share_options($o);
    if ($exp !== false) {
        db_exec('UPDATE shares SET expires_at = ? WHERE id = ?', [$exp, $s['id']]);
    }
    if ($pw !== false) {
        db_exec('UPDATE shares SET password_hash = ? WHERE id = ?', [$pw, $s['id']]);
    }
    if ($dl !== null) {
        db_exec('UPDATE shares SET allow_download = ? WHERE id = ?', [$dl, $s['id']]);
    }
    return share_json(share_row($u, $id));
}

function share_revoke(int $u, int $id): array
{
    $s = share_row($u, $id);
    db_exec('UPDATE shares SET revoked_at = COALESCE(revoked_at, ?) WHERE id = ?', [now_utc(), $s['id']]);
    audit($u, 'share_revoke', '#' . $id);
    return share_json(share_row($u, $id));
}

/**
 * Bağlantıyı çözer: {share, node}. Geçersiz/iptal/süresi dolmuş/çöpteki → 404; parola gerekiyorsa 401
 * password_required; parola denemeleri IP + paylaşım başına 10/15 dk (429).
 */
function share_resolve(string $token, ?string $password, bool $passwordOk = false): array
{
    if (!preg_match('/^[A-Za-z0-9_-]{22}$/', $token)) {
        node_not_found();
    }
    $s = db_row('SELECT * FROM shares WHERE token_hash = ?', [hash('sha256', $token)]);
    if ($s === null || $s['revoked_at'] !== null || ($s['expires_at'] !== null && $s['expires_at'] < now_utc())) {
        node_not_found();
    }
    $node = db_row(NODE_SELECT . " WHERE n.id = ? AND n.user_id = ? AND n.trashed_at IS NULL AND n.kind <> 'shortcut' AND EXISTS (SELECT 1 FROM users u WHERE u.id = n.user_id AND u.status = 'active')", [$s['node_id'], $s['user_id']]);
    if ($node === null) {
        node_not_found();
    }
    if ($s['password_hash'] !== null && !$passwordOk) {
        if ($password === null || $password === '') {
            throw new ApiError(401, 'password_required', 'Bu bağlantı parola korumalı.');
        }
        // IP başına 10/15 dk ve (IP'den bağımsız) paylaşım başına 50/saat
        if (!rate_limit('share-pw:' . client_ip() . ':' . $s['id'], 10, 900) || !rate_limit('share-pw-all:' . $s['id'], 50, 3600)) {
            throw new ApiError(429, 'rate_limited', t('auth.too_many'));
        }
        if (!password_verify($password, $s['password_hash'])) {
            throw new ApiError(401, 'password_required', 'Parola yanlış.');
        }
    }
    return ['share' => $s, 'node' => $node];
}

/** Görüntülemeyi sayar. */
function share_touch(array $s): void
{
    db_exec('UPDATE shares SET access_count = access_count + 1, last_access_at = ? WHERE id = ?', [now_utc(), $s['share']['id']]);
}

/** Paylaşılan düğümün kendisi ya da altındaki (çöpte olmayan, kısayol olmayan) bir düğüm; değilse 404. */
function share_child(array $s, string $nodeId): array
{
    $u = (int) $s['share']['user_id'];
    if (!is_uuid($nodeId)) {
        node_not_found();
    }
    $n = db_row(NODE_SELECT . " WHERE n.id = ? AND n.user_id = ? AND n.trashed_at IS NULL AND n.kind <> 'shortcut'", [$nodeId, $u]);
    if ($n === null || !node_is_within($u, $n['id'], $s['node']['id'])) {
        node_not_found();
    }
    return $n;
}

/** Bağlantı ziyaretçisine gösterilen alt öğeler: kısayollar hariç (hedefleri paylaşımın dışında olabilir). */
function share_children(array $s, string $folderId): array
{
    $f = share_child($s, $folderId);
    return array_values(array_filter(node_children((int) $s['share']['user_id'], $f['id']), fn($k) => $k['kind'] !== 'shortcut'));
}

/** Paylaşımdan zip indirme: IP + paylaşım başına saatte 5 (diski doldurmaya karşı). */
function share_zip_allowed(array $s): bool
{
    return rate_limit('share-zip:' . client_ip() . ':' . $s['share']['id'], 5, 3600);
}

function share_assert_download(array $s): void
{
    if (!(int) $s['share']['allow_download']) {
        throw new ApiError(403, 'download_disabled', 'Bu bağlantıda indirme kapalı.');
    }
}

function api_share_routes(?array $user, array $body, array $query, string $uuid): array
{
    return [
        ['GET', '#^/v1/shares$#', fn() => api_ok(['shares' => share_list(api_uid($user), isset($query['node_id']) && $query['node_id'] !== '' ? (string) $query['node_id'] : null)])],
        ['POST', '#^/v1/shares$#', fn() => api_ok(share_create(api_uid($user), (string) ($body['node_id'] ?? ''), $body), 201)],
        ['PATCH', '#^/v1/shares/(\d+)$#', fn($m) => api_ok(['share' => share_update(api_uid($user), (int) $m[1], $body)])],
        ['DELETE', '#^/v1/shares/(\d+)$#', fn($m) => api_ok(['share' => share_revoke(api_uid($user), (int) $m[1])])],
    ];
}

/** Paylaşım sayfasında oynatılacak video (auto kalite; video.php video_pick) ya da null (hazır değil). Yoklamaz. */
function share_video_pick(array $node): ?array
{
    $sha = (string) ($node['blob_sha256'] ?? '');
    if (!is_sha256($sha) || !is_file(blob_path($sha)) || !function_exists('video_pick')) {
        return null;
    }
    return video_pick($sha, video_probe_get($sha, false), 'auto', (string) $node['mime']);
}
