<?php
declare(strict_types=1);

dbtest('paylaşım: oluştur, token düz saklanmaz, çöz', function () {
    $u = mk_user();
    $f = put($u, null, 'a.pdf', '%PDF')['node'];
    site_setting_set('share.base_url', 'https://ev.tail.ts.net:10000');
    $r = share_create($u, $f['id'], ['expires_in_days' => 7]);
    $token = basename($r['url']);
    assert_eq(22, strlen($token));
    assert_true(str_starts_with($r['url'], 'https://ev.tail.ts.net:10000/f/'));
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM shares WHERE token_hash = ?', [$token]));
    assert_eq(1, (int) db_val('SELECT COUNT(*) FROM shares WHERE token_hash = ?', [hash('sha256', $token)]));
    $s = share_resolve($token, null);
    assert_eq($f['id'], $s['node']['id']);
    assert_true($r['share']['expires_at'] !== null);
    assert_eq(1, count(share_list($u, null)));
});

dbtest('paylaşım: iptal, süre dolmuş, çöpteki düğüm 404', function () {
    $u = mk_user();
    $f = put($u, null, 'a.txt', 'a')['node'];
    $t1 = basename(share_create($u, $f['id'], [])['url']);
    $s2 = share_create($u, $f['id'], []);
    $t2 = basename($s2['url']);
    share_revoke($u, (int) $s2['share']['id']);
    assert_eq('404 not_found', api_code(fn() => share_resolve($t2, null)));
    $t3 = basename(share_create($u, $f['id'], ['expires_in_days' => 1])['url']);
    db_exec('UPDATE shares SET expires_at = ? WHERE token_hash = ?', [gmdate('Y-m-d H:i:s', time() - 10), hash('sha256', $t3)]);
    assert_eq('404 not_found', api_code(fn() => share_resolve($t3, null)));
    node_trash($u, $f['id']);
    assert_eq('404 not_found', api_code(fn() => share_resolve($t1, null)));
    assert_eq('404 not_found', api_code(fn() => share_resolve('yanlis-token-xxxxxxxxx', null)));
});

dbtest('paylaşım: parola, deneme sınırı', function () {
    $u = mk_user();
    $f = put($u, null, 'a.txt', 'a')['node'];
    $t = basename(share_create($u, $f['id'], ['password' => 'gizli123'])['url']);
    assert_eq('401 password_required', api_code(fn() => share_resolve($t, null)));
    assert_eq($f['id'], share_resolve($t, 'gizli123')['node']['id']);
    for ($i = 0; $i < 10; $i++) {
        try {
            share_resolve($t, 'yanlış');
        } catch (ApiError $e) {
        }
    }
    assert_eq('429 rate_limited', api_code(fn() => share_resolve($t, 'gizli123')));
    $e = assert_throws(ValidationError::class, fn() => share_create($u, $f['id'], ['password' => '123']));
    assert_eq('password', $e->field);
});

dbtest('paylaşım: klasör içinde gezinme sınırı, indirme izni', function () {
    $u = mk_user();
    $a = folder_create($u, null, 'Paylaşılan');
    $in = put($u, $a['id'], 'iç.txt', 'iç')['node'];
    $out = put($u, null, 'dış.txt', 'dış')['node'];
    $t = basename(share_create($u, $a['id'], ['allow_download' => false])['url']);
    $s = share_resolve($t, null);
    assert_eq($in['id'], share_child($s, $in['id'])['id']);
    assert_eq('404 not_found', api_code(fn() => share_child($s, $out['id'])));
    assert_eq('404 not_found', api_code(fn() => share_child($s, 'yok')));
    assert_eq('403 download_disabled', api_code(fn() => share_assert_download($s)));
    $v = mk_user('b@test.local');
    assert_eq('404 not_found', api_code(fn() => share_create($v, $a['id'], [])));
});

dbtest('paylaşım: API uçları', function () {
    $u = mk_user();
    $f = put($u, null, 'a.txt', 'a')['node'];
    $r = call('POST', '/v1/shares', $u, ['node_id' => $f['id'], 'expires_in_days' => 30, 'password' => null]);
    assert_eq(201, $r['status']);
    $id = $r['json']['share']['id'];
    assert_eq(1, count(call('GET', '/v1/shares', $u, [], ['node_id' => $f['id']])['json']['shares']));
    assert_eq(false, call('PATCH', "/v1/shares/$id", $u, ['allow_download' => false])['json']['share']['allow_download']);
    call('DELETE', "/v1/shares/$id", $u);
    assert_eq(0, count(call('GET', '/v1/shares', $u)['json']['shares']), 'iptal edilenler listelenmez');
});

dbtest('paylaşım: bağlantıyla paylaşılan klasördeki kısayollar ziyaretçiye görünmez', function () {
    $u = mk_user();
    $a = folder_create($u, null, 'Paylaşılan');
    $dis = put($u, null, 'gizli.txt', 'gizli')['node'];
    $sc = shortcut_create($u, $dis['id'], $a['id']);
    $s = share_resolve(basename(share_create($u, $a['id'], [])['url']), null);
    assert_eq('404 not_found', api_code(fn() => share_child($s, $sc['id'])));
    assert_eq([], share_children($s, $a['id']));
    $t = basename(share_create($u, $sc['id'], [])['url']);
    assert_eq('404 not_found', api_code(fn() => share_resolve($t, null)), 'kısayolun kendi bağlantısı çözülmez');
});
