<?php
declare(strict_types=1);

/** Web oturumuyla (session) API çağrısı; QR eşleştirme kodu yalnız web oturumundan üretilir. */
function call_session(string $method, string $path, int $u, array $body = []): array
{
    $GLOBALS['__of_auth'] = 'session';
    try {
        return call($method, $path, $u, $body);
    } finally {
        unset($GLOBALS['__of_auth']);
    }
}

function pair_new(int $u): array
{
    return call_session('POST', '/v1/auth/pair-codes', $u)['json'];
}

dbtest('eşleştirme: web oturumu kod üretir; yük ownfiles:// şemasında sunucu adresi ve kodla', function () {
    $u = mk_user();
    db_exec("DELETE FROM site_settings WHERE `key` LIKE 'apps.%'");
    site_setting_set('apps.ownfiles_url', 'https://dosya.example:8444');
    site_setting_cache_clear();
    $r = call_session('POST', '/v1/auth/pair-codes', $u);
    assert_eq(201, $r['status']);
    $j = $r['json'];
    assert_true((bool) preg_match('/^[A-Za-z0-9_-]{22}$/', $j['code']), 'kod 22 karakter base64url');
    assert_eq('ownfiles://pair?server=' . rawurlencode('https://dosya.example:8444') . '&code=' . $j['code'], $j['payload']);
    $exp = strtotime($j['expires_at']);
    assert_true(abs($exp - (time() + 300)) <= 5, 'süre 5 dk');
    assert_true(str_ends_with($j['expires_at'], 'Z'));
    $row = db_row('SELECT * FROM pair_codes WHERE user_id = ?', [$u]);
    assert_eq(hash('sha256', $j['code']), $row['code_hash'], 'kod düz saklanmaz');
    assert_eq(null, $row['used_at']);
    assert_eq(1, (int) db_val("SELECT COUNT(*) FROM audit_log WHERE user_id = ? AND action = 'pair_code_create'", [$u]));
    db_exec("DELETE FROM site_settings WHERE `key` LIKE 'apps.%'");
    site_setting_cache_clear();
});

dbtest('eşleştirme: Bearer token ile ve girişsiz kod üretilemez', function () {
    $u = mk_user();
    assert_eq('403 forbidden', api_code(fn() => call('POST', '/v1/auth/pair-codes', $u)));
    assert_eq('401 unauthorized', api_code(fn() => call('POST', '/v1/auth/pair-codes', null)));
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM pair_codes'));
});

dbtest('eşleştirme: kod token ve kullanıcı döner; ikinci kullanım reddedilir', function () {
    $_SERVER['REMOTE_ADDR'] = '198.51.100.10';
    $u = mk_user();
    $code = pair_new($u)['code'];
    $r = call('POST', '/v1/auth/pair', null, ['code' => $code, 'device_name' => 'Ayşe iPhone', 'platform' => 'ios']);
    assert_eq(200, $r['status']);
    assert_eq($u, $r['json']['user']['id']);
    $tok = db_row('SELECT * FROM api_tokens WHERE token_hash = ?', [hash('sha256', $r['json']['token'])]);
    assert_eq(['Ayşe iPhone', 'ios', $u], [$tok['name'], $tok['platform'], (int) $tok['user_id']]);
    $row = db_row('SELECT used_at, device_name FROM pair_codes WHERE user_id = ?', [$u]);
    assert_true($row['used_at'] !== null);
    assert_eq('Ayşe iPhone', $row['device_name']);
    assert_eq('401 invalid_code', api_code(fn() => call('POST', '/v1/auth/pair', null, ['code' => $code, 'device_name' => 'x', 'platform' => 'ios'])));
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
});

dbtest('eşleştirme: süresi dolan, bilinmeyen ve boş kod reddedilir', function () {
    $_SERVER['REMOTE_ADDR'] = '198.51.100.11';
    $u = mk_user();
    $code = pair_new($u)['code'];
    db_exec('UPDATE pair_codes SET expires_at = ? WHERE user_id = ?', [gmdate('Y-m-d H:i:s', time() - 1), $u]);
    assert_eq('401 invalid_code', api_code(fn() => call('POST', '/v1/auth/pair', null, ['code' => $code, 'device_name' => 'x', 'platform' => 'ios'])));
    assert_eq('401 invalid_code', api_code(fn() => call('POST', '/v1/auth/pair', null, ['code' => 'AAAAAAAAAAAAAAAAAAAAAA', 'device_name' => 'x', 'platform' => 'ios'])));
    assert_eq('401 invalid_code', api_code(fn() => call('POST', '/v1/auth/pair', null, ['code' => '', 'platform' => 'ios'])));
    assert_eq('401 invalid_code', api_code(fn() => call('POST', '/v1/auth/pair', null, ['code' => ['dizi'], 'platform' => 'ios'])));
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
});

dbtest('eşleştirme: yeni kod öncekini geçersiz kılar; başka kullanıcının kodu kendi kullanıcısına bağlanır', function () {
    $_SERVER['REMOTE_ADDR'] = '198.51.100.12';
    $u = mk_user();
    $v = mk_user('b@test.local');
    $old = pair_new($u)['code'];
    $new = pair_new($u)['code'];
    $other = pair_new($v)['code'];
    assert_eq('401 invalid_code', api_code(fn() => call('POST', '/v1/auth/pair', null, ['code' => $old, 'device_name' => 'x', 'platform' => 'ios'])));
    assert_eq($u, call('POST', '/v1/auth/pair', null, ['code' => $new, 'device_name' => 'x', 'platform' => 'ios'])['json']['user']['id']);
    assert_eq($v, call('POST', '/v1/auth/pair', null, ['code' => $other, 'device_name' => 'x', 'platform' => 'ios'])['json']['user']['id'], 'v\'nin kodu u\'nun yeni kodundan etkilenmez');
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
});

dbtest('eşleştirme: askıya alınan kullanıcının kodu çalışmaz', function () {
    $_SERVER['REMOTE_ADDR'] = '198.51.100.13';
    $u = mk_user();
    $code = pair_new($u)['code'];
    db_exec("UPDATE users SET status = 'suspended' WHERE id = ?", [$u]);
    assert_eq('401 invalid_code', api_code(fn() => call('POST', '/v1/auth/pair', null, ['code' => $code, 'device_name' => 'x', 'platform' => 'ios'])));
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM api_tokens WHERE user_id = ?', [$u]));
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
});

dbtest('eşleştirme: IP başına 15 dakikada 10 deneme', function () {
    $_SERVER['REMOTE_ADDR'] = '198.51.100.14';
    $u = mk_user();
    for ($i = 0; $i < 10; $i++) {
        try { call('POST', '/v1/auth/pair', null, ['code' => 'yanlis' . $i, 'platform' => 'ios']); } catch (ApiError $e) {}
    }
    $code = pair_new($u)['code'];
    assert_eq('429 rate_limited', api_code(fn() => call('POST', '/v1/auth/pair', null, ['code' => $code, 'device_name' => 'x', 'platform' => 'ios'])));
    $_SERVER['REMOTE_ADDR'] = '198.51.100.15';
    assert_eq(200, call('POST', '/v1/auth/pair', null, ['code' => $code, 'device_name' => 'x', 'platform' => 'ios'])['status'], 'başka IP etkilenmez');
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
});

dbtest('şema 3: pair_codes kurulu; 003 migrasyonu tekrar çalıştırılabilir', function () {
    assert_true(SCHEMA_VERSION >= 3);
    $cols = db()->query('SHOW COLUMNS FROM pair_codes')->fetchAll(PDO::FETCH_COLUMN);
    assert_eq(['id', 'user_id', 'code_hash', 'created_at', 'expires_at', 'used_at', 'device_name'], $cols);
    site_setting_set('schema_version', '2');
    site_setting_cache_clear();
    assert_eq(SCHEMA_VERSION, migrations_run());
});
