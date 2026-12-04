<?php
/**
 * OwnFiles — REST API yönlendiricisi ve uç işleyicileri (/api/v1/...).
 * Sözleşme: docs/ARCHITECTURE.md. api_route() test edilebilir: yanıtı dizi olarak döner.
 *
 * Yanıt biçimleri:
 *   ['status' => 200, 'json' => [...]]
 *   ['status' => 200, 'file' => ['path','mime','name','inline'=>bool, 'headers'=>[ad=>değer]?]]
 *   ['status' => 202, 'svg' => '<svg…>']  (önizleme henüz hazır değil)
 */
declare(strict_types=1);

final class ApiError extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message = '', public readonly array $extra = [])
    {
        parent::__construct($message !== '' ? $message : $errorCode);
    }
}

function api_ok(array $json, int $status = 200): array
{
    return ['status' => $status, 'json' => $json];
}

function api_not_found(): never
{
    throw new ApiError(404, 'not_found', t('common.not_found'));
}

function api_need_user(?array $user): array
{
    if ($user === null) {
        throw new ApiError(401, 'unauthorized', 'Giriş gerekli.');
    }
    return $user;
}

function api_bool($v): bool
{
    return $v === true || $v === 1 || $v === '1' || $v === 'true';
}

/** ISO 8601 → 'Y-m-d H:i:s' (UTC) veya null. */
function api_iso_to_utc($v): ?string
{
    if (!is_string($v) || $v === '') {
        return null;
    }
    try {
        $dt = new DateTimeImmutable($v);
    } catch (Throwable $e) {
        return null;
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** Kimlik doğrulama yöntemi: 'bearer' (iOS) veya 'session' (web). */
function api_auth_kind(): string
{
    return $GLOBALS['__of_auth'] ?? 'bearer';
}

/** Ana yönlendirici. Doğrulama hataları 422 ApiError'a çevrilir. */
function api_route(string $method, string $path, ?array $user, array $body = [], array $query = [], $stream = null): array
{
    try {
        return api_dispatch($method, $path, $user, $body, $query, $stream);
    } catch (ValidationError $e) {
        $code = $e->getMessage() === 'quota_exceeded' ? 'quota_exceeded' : 'validation_failed';
        throw new ApiError($code === 'quota_exceeded' ? 413 : 422, $code, $e->getMessage(), ['field' => $e->field]);
    }
}

/** Rota tablosu: [metot, düzenli ifade, işleyici]. Diğer modüller api_routes_extra() ile ekler. */
function api_routes(?array $user, array $body, array $query, $stream): array
{
    $uuid = '([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})';
    $routes = [
        ['GET', '#^/v1/ping$#', fn() => api_ok(['ok' => true, 'version' => OF_VERSION, 'schema' => SCHEMA_VERSION])],
        ['POST', '#^/v1/auth/login$#', fn() => api_login($body)],
        ['POST', '#^/v1/auth/pair-codes$#', fn() => api_pair_code_create($user)],
        ['POST', '#^/v1/auth/pair$#', fn() => api_pair($body)],
        ['POST', '#^/v1/auth/logout$#', fn() => api_logout(api_need_user($user))],
        ['GET', '#^/v1/me$#', fn() => api_ok(['user' => user_public(api_need_user($user))])],
        // Klasör ağacı
        ['GET', '#^/v1/nodes$#', fn() => api_nodes_list(api_need_user($user), $query)],
        ['POST', '#^/v1/folders$#', fn() => api_ok(['node' => node_json(folder_create(api_uid($user), api_opt_id($body, 'parent_id'), (string) ($body['name'] ?? '')))], 201)],
        ['POST', '#^/v1/nodes/(copy|move|trash|restore|purge)$#', fn($m) => api_nodes_bulk(api_need_user($user), $m[1], $body)],
        ['GET', "#^/v1/nodes/$uuid$#", fn($m) => api_node_get(api_need_user($user), $m[1])],
        ['PATCH', "#^/v1/nodes/$uuid$#", fn($m) => api_node_patch(api_need_user($user), $m[1], $body)],
        ['DELETE', "#^/v1/nodes/$uuid$#", function ($m) use ($user) { node_trash(api_uid($user), $m[1]); return api_ok(['ok' => true]); }],
        ['GET', "#^/v1/nodes/$uuid/content$#", fn($m) => api_node_content(api_need_user($user), $m[1], null, api_bool($query['inline'] ?? null))],
        ['GET', "#^/v1/nodes/$uuid/thumb$#", fn($m) => api_node_thumb(api_need_user($user), $m[1])],
        ['GET', "#^/v1/nodes/$uuid/pdf$#", fn($m) => api_node_pdf(api_need_user($user), $m[1])],
        ['GET', "#^/v1/nodes/$uuid/video$#", fn($m) => api_node_video(api_need_user($user), $m[1], $query)],
        ['GET', "#^/v1/nodes/$uuid/video/info$#", fn($m) => api_node_video_info(api_need_user($user), $m[1])],
        ['GET', "#^/v1/nodes/$uuid/versions$#", fn($m) => api_ok(['versions' => file_versions(api_uid($user), $m[1])])],
        ['POST', "#^/v1/nodes/$uuid/versions/(\d+)/restore$#", fn($m) => api_ok(['node' => version_restore(api_uid($user), $m[1], (int) $m[2])])],
        ['GET', "#^/v1/nodes/$uuid/versions/(\d+)/content$#", fn($m) => api_node_content(api_need_user($user), $m[1], (int) $m[2], false)],
        // Listeler
        ['GET', '#^/v1/search$#', fn() => api_search(api_need_user($user), $query)],
        ['GET', '#^/v1/recent$#', fn() => api_nodes_out(db_all(NODE_SELECT . ' WHERE n.user_id = ? AND n.kind = \'file\' AND n.trashed_at IS NULL ORDER BY n.updated_at DESC LIMIT 100', [api_uid($user)]))],
        ['GET', '#^/v1/trash$#', fn() => api_nodes_out(trash_list(api_uid($user)))],
        ['POST', '#^/v1/trash/empty$#', fn() => api_ok(['purged' => trash_empty(api_uid($user))])],
        ['GET', '#^/v1/usage$#', fn() => api_usage(api_need_user($user))],
        ['GET', '#^/v1/changes$#', fn() => api_ok(changes_since(api_uid($user), (int) ($query['cursor'] ?? 0), (int) ($query['limit'] ?? 1000)))],
        // Zip
        ['POST', '#^/v1/zip$#', fn() => api_zip_create(api_need_user($user), $body)],
        ['GET', '#^/v1/zip/([0-9a-f]{32})$#', fn($m) => api_zip_get(api_need_user($user), $m[1], $query)],
        // Yükleme
        ['GET', '#^/v1/uploads$#', fn() => api_ok(['uploads' => upload_list(api_uid($user))])],
        ['GET', '#^/v1/uploads/history$#', fn() => api_ok(upload_history_list(api_uid($user), $query))],
        ['POST', '#^/v1/uploads/history$#', fn() => api_ok(upload_history_report(api_uid($user), $body, api_source()), 201)],
        ['DELETE', '#^/v1/uploads/history$#', fn() => api_ok(['deleted' => upload_history_clear(api_uid($user))])],
        ['DELETE', "#^/v1/uploads/$uuid$#", fn($m) => api_ok(['ok' => upload_cancel($m[1], api_uid($user))])],
        ['POST', '#^/v1/uploads$#', fn() => api_upload_start(api_need_user($user), $body)],
        ['GET', "#^/v1/uploads/$uuid$#", fn($m) => api_ok(['received' => upload_received($m[1], api_uid($user))])],
        ['PUT', "#^/v1/uploads/$uuid$#", fn($m) => api_upload_chunk(api_need_user($user), $m[1], $query, $stream)],
        ['POST', "#^/v1/uploads/$uuid/complete$#", fn($m) => api_ok(upload_complete($m[1], api_uid($user)))],
    ];
    if (function_exists('api_drive_routes')) {
        $routes = array_merge($routes, api_drive_routes($user, $body, $query, $uuid));
    }
    if (function_exists('api_share_routes')) {
        $routes = array_merge($routes, api_share_routes($user, $body, $query, $uuid));
    }
    return $routes;
}

function api_dispatch(string $method, string $path, ?array $user, array $body, array $query, $stream): array
{
    $method = strtoupper($method);
    $path = '/' . trim($path, '/');
    $methodMismatch = false;
    foreach (api_routes($user, $body, $query, $stream) as [$verb, $re, $fn]) {
        if (preg_match($re, $path, $m)) {
            if ($verb !== $method) {
                $methodMismatch = true;
                continue;
            }
            return $fn($m);
        }
    }
    if ($methodMismatch) {
        throw new ApiError(405, 'method_not_allowed', 'Yöntem desteklenmiyor.');
    }
    api_not_found();
}

/* ------------------------------------------------------------------ auth */

function api_login(array $b): array
{
    $email = trim((string) ($b['email'] ?? ''));
    if (!rate_limit('api-login:' . client_ip() . ':' . mb_strtolower($email), 10, 900)) {
        throw new ApiError(429, 'rate_limited', t('auth.too_many'));
    }
    $u = user_verify_password($email, (string) ($b['password'] ?? ''));
    if ($u === null) {
        throw new ApiError(401, 'invalid_credentials', t('auth.invalid_credentials'));
    }
    $platform = (string) ($b['platform'] ?? 'ios');
    $token = api_token_issue((int) $u['id'], (string) ($b['device_name'] ?? 'iPhone'), $platform);
    db_exec('UPDATE users SET last_seen_at = ? WHERE id = ?', [now_utc(), $u['id']]);
    return api_ok(['token' => $token, 'user' => user_public($u)]);
}

function api_logout(array $user): array
{
    if (api_auth_kind() === 'session') {
        logout_user();
    } else {
        api_token_revoke_current();
    }
    return api_ok(['ok' => true]);
}

/* ----------------------------------------------------------------- nodes */

function api_uid(?array $user): int
{
    return (int) api_need_user($user)['id'];
}

/** Gövdedeki isteğe bağlı kimlik ('root' / boş = null). */
function api_opt_id(array $b, string $key): ?string
{
    $v = $b[$key] ?? null;
    return ($v === null || $v === '' || $v === 'root') ? null : (string) $v;
}

/** Yükleme ve sürüm kaynağı: web oturumu → web; token → token'ın platformu (ios/windows). */
function api_source(): string
{
    if (api_auth_kind() === 'session') {
        return 'web';
    }
    $tok = api_bearer_token();
    $p = $tok !== null ? db_val('SELECT platform FROM api_tokens WHERE token_hash = ?', [hash('sha256', $tok)]) : null;
    return in_array($p, ['ios', 'windows'], true) ? $p : 'app';
}

function api_nodes_out(array $rows): array
{
    return api_ok(['nodes' => array_map('node_json', $rows)]);
}

function api_nodes_list(array $user, array $q): array
{
    $u = (int) $user['id'];
    $parent = api_opt_id($q, 'parent');
    $rows = node_children($u, $parent, (string) ($q['sort'] ?? 'name'), (string) ($q['dir'] ?? 'asc'));
    $folder = null;
    if ($parent !== null) {
        $f = node_get($u, $parent);
        $folder = ['id' => $f['id'], 'name' => $f['name'], 'path' => node_path($u, $f['id'])];
    }
    return api_ok(['folder' => $folder, 'nodes' => array_map('node_json', $rows)]);
}

function api_node_get(array $user, string $id): array
{
    $u = (int) $user['id'];
    $n = node_get($u, $id, true);
    return api_ok(['node' => node_json($n), 'path' => node_path($u, $id)]);
}

function api_node_patch(array $user, string $id, array $b): array
{
    $u = (int) $user['id'];
    $ifv = isset($b['if_version']) && $b['if_version'] !== null ? (int) $b['if_version'] : null;
    return api_ok(['node' => node_json(of_tx(function () use ($u, $id, $b, $ifv) {
        tree_lock_node($u, $id);
        $n = node_get($u, $id);
        if (isset($b['name']) && $b['name'] !== $n['name']) {
            $n = node_rename($u, $id, (string) $b['name'], $ifv);
            $ifv = null;
        }
        if (array_key_exists('parent_id', $b)) {
            $n = node_move($u, $id, api_opt_id($b, 'parent_id'), $ifv);
            $ifv = null;
        } elseif ($ifv !== null) {
            node_check_version($n, $ifv);
        }
        if (array_key_exists('is_starred', $b)) {
            $n = node_set_starred($u, $id, api_bool($b['is_starred']));
        }
        if (array_key_exists('color', $b) || array_key_exists('description', $b)) {
            $n = node_set_meta($u, $id, $b);
        }
        return $n;
    }))]);
}

/** Toplu işlem; her öğe ayrı denenir: {done:[node|{id}], failed:[{id,code}]}. */
function api_nodes_bulk(array $user, string $op, array $b): array
{
    $u = (int) $user['id'];
    $ids = array_values(array_unique(array_map('strval', (array) ($b['ids'] ?? []))));
    if ($ids === [] || count($ids) > 1000) {
        throw new ValidationError('invalid_ids', 'ids');
    }
    $parent = api_opt_id($b, 'parent_id');
    $done = $failed = [];
    foreach ($ids as $id) {
        try {
            $r = match ($op) {
                'copy' => node_json(node_copy($u, $id, $parent)),
                'move' => node_json(node_move($u, $id, $parent, null)),
                'trash' => (function () use ($u, $id) { node_trash($u, $id); return ['id' => $id]; })(),
                'restore' => node_json(node_restore($u, $id)),
                'purge' => (function () use ($u, $id) { node_purge($u, $id); return ['id' => $id]; })(),
            };
            $done[] = $r;
        } catch (ApiError $e) {
            $failed[] = ['id' => $id, 'code' => $e->errorCode];
        } catch (ValidationError $e) {
            $failed[] = ['id' => $id, 'code' => $e->getMessage()];
        }
    }
    if ($op === 'purge' && $done) {
        audit($u, 'purge', count($done) . ' öğe');
    }
    return api_ok(['done' => $done, 'failed' => $failed]);
}

function api_node_content(array $user, string $id, ?int $versionId, bool $inline): array
{
    $u = (int) $user['id'];
    $n = node_get($u, $id, $versionId !== null);
    if ($n['kind'] !== 'file') {
        node_not_found();
    }
    $sha = $versionId !== null ? file_version_row($u, $id, $versionId)['blob_sha256'] : $n['blob_sha256'];
    if ($sha === null || !is_file(blob_path($sha))) {
        throw new ApiError(410, 'content_missing', 'Dosyanın içeriği diskte bulunamadı; yöneticiye bildirin.');
    }
    if ($versionId === null && function_exists('activity_open')) {
        activity_open($u, $n['id']);
    }
    return ['status' => 200, 'file' => ['path' => blob_path($sha), 'mime' => $n['mime'], 'name' => $n['name'], 'inline' => $inline]];
}

function api_placeholder_svg(string $kind): string
{
    $label = ['folder' => '📁', 'image' => '🖼', 'video' => '🎬', 'pdf' => 'PDF', 'office' => 'DOC'][$kind] ?? '…';
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 120"><rect width="120" height="120" rx="12" fill="#eef1fb"/>'
        . '<text x="60" y="70" font-size="28" text-anchor="middle" fill="#7c8db5" font-family="sans-serif">' . htmlspecialchars($label) . '</text></svg>';
}

function api_node_thumb(array $user, string $id): array
{
    $n = node_get((int) $user['id'], $id);
    $sha = $n['blob_sha256'] ?? null;
    $thumb = $sha !== null ? derived_find($sha, 'thumb') : null;
    if ($thumb !== null) {
        return ['status' => 200, 'file' => ['path' => $thumb, 'mime' => str_ends_with($thumb, '.webp') ? 'image/webp' : 'image/jpeg', 'name' => 'thumb', 'inline' => true]];
    }
    return ['status' => 202, 'svg' => api_placeholder_svg($n['kind'] === 'folder' ? 'folder' : (string) preview_kind($n['mime'], $n['name']))];
}

function api_node_pdf(array $user, string $id): array
{
    $n = node_get((int) $user['id'], $id);
    $sha = $n['blob_sha256'] ?? null;
    if ($sha === null || preview_kind($n['mime'], $n['name']) !== 'office') {
        node_not_found();
    }
    $pdf = derived_find($sha, 'pdf');
    if ($pdf !== null) {
        return ['status' => 200, 'file' => ['path' => $pdf, 'mime' => 'application/pdf', 'name' => pathinfo($n['name'], PATHINFO_FILENAME) . '.pdf', 'inline' => true]];
    }
    if (!(tools_detect()['soffice'] ?? null)) {
        throw new ApiError(404, 'no_preview', 'Bu sunucuda Office önizlemesi kurulu değil.');
    }
    preview_enqueue($sha, $n['mime'], $n['name']);
    return api_ok(['status' => 'pending'], 202);
}

function api_search(array $user, array $q): array
{
    return api_ok(['nodes' => array_map('node_json', search_nodes((int) $user['id'], $q))]);
}

function api_usage(array $user): array
{
    $u = (int) $user['id'];
    $r = db_row('SELECT quota_bytes, used_bytes FROM users WHERE id = ?', [$u]);
    $trash = (int) db_val('SELECT COALESCE(SUM(v.size), 0) FROM file_versions v JOIN nodes n ON n.id = v.node_id WHERE n.user_id = ? AND n.trashed_at IS NOT NULL', [$u]);
    $old = (int) db_val('SELECT COALESCE(SUM(v.size), 0) FROM file_versions v JOIN nodes n ON n.id = v.node_id WHERE n.user_id = ? AND n.trashed_at IS NULL AND v.id <> n.current_version_id', [$u]);
    $out = ['used_bytes' => (int) $r['used_bytes'], 'quota_bytes' => $r['quota_bytes'] !== null ? (int) $r['quota_bytes'] : null, 'trash_bytes' => $trash, 'versions_bytes' => $old];
    // Sunucu diski (toplam/boş) yalnız yöneticiye gösterilir; salt okunur sorgu.
    if ((int) ($user['is_admin'] ?? 0)) {
        $out['disk'] = storage_disk_info();
    }
    return api_ok($out);
}

/** Depolama kökünün bulunduğu diskin toplam ve boş alanı (bayt); okunamazsa null. */
function storage_disk_info(): ?array
{
    $root = storage_root();
    $total = is_dir($root) ? @disk_total_space($root) : false;
    $free = is_dir($root) ? @disk_free_space($root) : false;
    if (!$total || $free === false) {
        return null;
    }
    return ['total_bytes' => (int) $total, 'free_bytes' => (int) $free];
}

function api_zip_create(array $user, array $b): array
{
    $z = zip_build((int) $user['id'], array_map('strval', (array) ($b['ids'] ?? [])));
    return api_ok(['download' => 'zip/' . $z['token'], 'name' => $z['name'], 'size' => $z['size']]);
}

function api_zip_get(array $user, string $token, array $q): array
{
    $path = zip_path_for((int) $user['id'], $token);
    $name = (string) ($q['name'] ?? 'OwnFiles.zip');
    try {
        $name = name_clean($name);
    } catch (ValidationError $e) {
        $name = 'OwnFiles.zip';
    }
    if (!str_ends_with(strtolower($name), '.zip')) {
        $name .= '.zip';
    }
    return ['status' => 200, 'file' => ['path' => $path, 'mime' => 'application/zip', 'name' => $name, 'inline' => false]];
}

/* --------------------------------------------------------------- uploads */

function api_upload_start(array $user, array $b): array
{
    $r = upload_start((int) $user['id'], $b, api_source());
    return api_ok($r, $r['id'] === null ? 200 : 201);
}

function api_upload_chunk(array $user, string $id, array $q, $stream): array
{
    $offset = isset($q['offset']) ? (int) $q['offset'] : null;
    if ($offset === null) {
        $range = (string) ($_SERVER['HTTP_CONTENT_RANGE'] ?? '');
        if (preg_match('#^bytes (\d+)-\d+/\d+$#', $range, $m)) {
            $offset = (int) $m[1];
        }
    }
    if ($offset === null) {
        throw new ValidationError('offset_required', 'offset');
    }
    if (!is_resource($stream)) {
        throw new ValidationError('body_required', 'body');
    }
    $uid = (int) $user['id'];
    $received = upload_chunk($id, $uid, $offset, $stream);
    $out = ['received' => $received];
    if (api_bool($q['complete'] ?? null) && $received === (int) db_val('SELECT size FROM uploads WHERE id = ?', [$id])) {
        $out['complete'] = upload_complete($id, $uid);
    }
    return api_ok($out);
}
