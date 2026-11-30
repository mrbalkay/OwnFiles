<?php
/**
 * OwnFiles — QR ile mobil uygulama eşleştirme (docs/INTEGRATION.md "QR ile eşleştirme").
 * Web oturumu 5 dakikalık tek kullanımlık kod üretir; iOS uygulaması kodu POST auth/pair ile token'a çevirir.
 * Kod veritabanında yalnız sha256 olarak saklanır.
 */
declare(strict_types=1);

const PAIR_TTL_SECONDS = 300;

/** Eşleştirme yükündeki sunucu adresi: yöneticinin OwnFiles adresi, yoksa config app.url, yoksa varsayılan. */
function pair_server_url(): string
{
    $set = trim((string) site_setting('apps.ownfiles_url', ''));
    if ($set !== '') {
        return rtrim($set, '/');
    }
    $cfg = trim((string) config('app.url', ''));
    return $cfg !== '' ? rtrim($cfg, '/') : apps_url('ownfiles');
}

/** Yeni kod: kullanıcının kullanılmamış eski kodları silinir. Düz kod yalnız burada döner. */
function pair_code_create(int $userId): array
{
    $code = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    $now = time();
    $exp = gmdate('Y-m-d H:i:s', $now + PAIR_TTL_SECONDS);
    db_exec('DELETE FROM pair_codes WHERE user_id = ? AND used_at IS NULL', [$userId]);
    db_exec('INSERT INTO pair_codes (user_id, code_hash, created_at, expires_at) VALUES (?, ?, ?, ?)', [$userId, hash('sha256', $code), gmdate('Y-m-d H:i:s', $now), $exp]);
    audit($userId, 'pair_code_create', '');
    return [
        'code' => $code,
        'expires_at' => iso($exp),
        'payload' => 'ownfiles://pair?server=' . rawurlencode(pair_server_url()) . '&code=' . $code,
    ];
}

/** Kodu tek seferlik kullanır (atomik); geçersizse null. Başarılıysa kullanıcı satırı. */
function pair_code_consume(string $code, string $deviceName): ?array
{
    if ($code === '' || strlen($code) > 64) {
        return null;
    }
    $hash = hash('sha256', $code);
    $now = now_utc();
    $n = db_exec("UPDATE pair_codes p JOIN users u ON u.id = p.user_id SET p.used_at = ?, p.device_name = ?
        WHERE p.code_hash = ? AND p.used_at IS NULL AND p.expires_at > ? AND u.status = 'active'", [$now, mb_substr($deviceName, 0, 120), $hash, $now]);
    if ($n !== 1) {
        return null;
    }
    $uid = (int) db_val('SELECT user_id FROM pair_codes WHERE code_hash = ?', [$hash]);
    audit($uid, 'pair_code_use', mb_substr($deviceName, 0, 120));
    return user_find($uid);
}

/** Günlük bakım: bir günden eski kodlar. */
function pair_codes_cleanup(): int
{
    return db_exec('DELETE FROM pair_codes WHERE expires_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
}

/** POST auth/pair-codes — yalnız web oturumu (+CSRF, api/index.php denetler); Bearer token kod üretemez. */
function api_pair_code_create(?array $user): array
{
    $user = api_need_user($user);
    if (api_auth_kind() !== 'session') {
        throw new ApiError(403, 'forbidden', t('common.forbidden'));
    }
    return api_ok(pair_code_create((int) $user['id']), 201);
}

/** POST auth/pair {code, device_name, platform} — girişsiz; IP başına 15 dk'da 10 deneme. Yanıt auth/login gibi. */
function api_pair(array $b): array
{
    if (!rate_limit('api-pair:' . client_ip(), 10, 900)) {
        throw new ApiError(429, 'rate_limited', t('auth.too_many'));
    }
    $code = is_string($b['code'] ?? null) ? trim($b['code']) : '';
    $device = is_string($b['device_name'] ?? null) && trim($b['device_name']) !== '' ? trim($b['device_name']) : 'iPhone';
    $u = pair_code_consume($code, $device);
    if ($u === null) {
        throw new ApiError(401, 'invalid_code', 'Kod geçersiz ya da süresi dolmuş; web\'de yeni kod üretin.');
    }
    $platform = (string) ($b['platform'] ?? 'ios');
    $token = api_token_issue((int) $u['id'], $device, $platform);
    db_exec('UPDATE users SET last_seen_at = ? WHERE id = ?', [now_utc(), $u['id']]);
    return api_ok(['token' => $token, 'user' => user_public($u)]);
}
