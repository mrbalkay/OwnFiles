<?php
/**
 * OwnFiles — REST API yönlendiricisi ve uç işleyicileri (/api/v1/...).
 * Sözleşme: docs/ARCHITECTURE.md. api_route() test edilebilir: yanıtı dizi olarak döner.
 *
 * Yanıt biçimleri:
 *   ['status' => 200, 'json' => [...]]
 *   ['status' => 200, 'file' => ['path','mime','name','inline'=>bool]]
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
    return [
        ['GET', '#^/v1/ping$#', fn() => api_ok(['ok' => true, 'version' => OF_VERSION, 'schema' => SCHEMA_VERSION])],
        ['POST', '#^/v1/auth/login$#', fn() => api_login($body)],
        ['POST', '#^/v1/auth/logout$#', fn() => api_logout(api_need_user($user))],
        ['GET', '#^/v1/me$#', fn() => api_ok(['user' => user_public(api_need_user($user))])],
    ];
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
