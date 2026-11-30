<?php
declare(strict_types=1);

/** Sahip A, düzenleyen E (e@) ve A'nın "Ortak" klasörü. */
function web_review_fixture(): array
{
    $a = mk_user('a@test.local');
    $e = mk_user('e@test.local');
    $f = folder_create($a, null, 'Ortak');
    call('POST', "/v1/nodes/{$f['id']}/members", $a, ['email' => 'e@test.local', 'role' => 'editor']);
    return [$a, $e, $f];
}

dbtest('inceleme: üyelikten çıkarılan düzenleyen oluşturduğu bağlantıyı yönetemez ve göremez', function () {
    [$a, $e, $f] = web_review_fixture();
    $s = call('POST', '/v1/shares', $e, ['node_id' => $f['id'], 'password' => 'gizli123'])['json']['share'];
    assert_eq([$s['id']], array_column(call('GET', '/v1/shares', $e)['json']['shares'], 'id'), 'erişimi varken görür');
    call('DELETE', "/v1/nodes/{$f['id']}/members/$e", $a);
    assert_eq('404 not_found', api_code(fn() => call('PATCH', "/v1/shares/{$s['id']}", $e, ['password' => null, 'expires_in_days' => 365])));
    assert_eq('404 not_found', api_code(fn() => call('DELETE', "/v1/shares/{$s['id']}", $e)));
    assert_eq([], call('GET', '/v1/shares', $e)['json']['shares']);
    assert_eq([], call('GET', '/v1/shares', $e, [], ['node_id' => $f['id']])['json']['shares']);
    assert_true(call('GET', '/v1/shares', $a)['json']['shares'][0]['has_password'], 'parola duruyor');
    // Sahip yine yönetir
    assert_eq(200, call('DELETE', "/v1/shares/{$s['id']}", $a)['status']);
});

dbtest('inceleme: görüntüleyene düşürülen düzenleyen bağlantıyı yönetemez', function () {
    [$a, $e, $f] = web_review_fixture();
    $s = call('POST', '/v1/shares', $e, ['node_id' => $f['id']])['json']['share'];
    call('PATCH', "/v1/nodes/{$f['id']}/members/$e", $a, ['role' => 'viewer']);
    assert_eq('404 not_found', api_code(fn() => call('PATCH', "/v1/shares/{$s['id']}", $e, ['allow_download' => false])));
});

dbtest('inceleme: düzenleyen kendi çöpe attığını geri yükler; başkasınınkini, kalıcı silmeyi yapamaz', function () {
    [$a, $e, $f] = web_review_fixture();
    $x = put($a, $f['id'], 'x.txt', 'x')['node'];
    $y = put($a, $f['id'], 'y.txt', 'y')['node'];
    assert_eq(200, call('DELETE', "/v1/nodes/{$x['id']}", $e)['status']);
    node_trash($a, $y['id']);
    $r = call('POST', '/v1/nodes/restore', $e, ['ids' => [$x['id'], $y['id']]])['json'];
    assert_eq([$x['id']], array_column($r['done'], 'id'));
    assert_eq('editor', $r['done'][0]['access']);
    assert_eq($f['id'], $r['done'][0]['parent_id']);
    assert_eq([['id' => $y['id'], 'code' => 'not_found']], $r['failed']);
    assert_eq(null, db_val('SELECT trashed_at FROM nodes WHERE id = ?', [$x['id']]));
    // Kalıcı silme yalnız sahip
    call('DELETE', "/v1/nodes/{$x['id']}", $e);
    $p = call('POST', '/v1/nodes/purge', $e, ['ids' => [$x['id']]])['json'];
    assert_eq([], $p['done']);
    // Erişimini kaybeden düzenleyen geri yükleyemez
    call('DELETE', "/v1/nodes/{$f['id']}/members/$e", $a);
    $r = call('POST', '/v1/nodes/restore', $e, ['ids' => [$x['id']]])['json'];
    assert_eq([], $r['done']);
    // Sahip geri yükler
    assert_eq([$x['id']], array_column(call('POST', '/v1/nodes/restore', $a, ['ids' => [$x['id']]])['json']['done'], 'id'));
});

dbtest('inceleme: üst klasörü de çöpteyse düzenleyen geri yükleyemez (sahibin köküne düşmez)', function () {
    [$a, $e, $f] = web_review_fixture();
    $sub = folder_create($a, $f['id'], 'Alt');
    $x = put($a, $sub['id'], 'x.txt', 'x')['node'];
    call('DELETE', "/v1/nodes/{$x['id']}", $e);
    call('DELETE', "/v1/nodes/{$sub['id']}", $e);
    $r = call('POST', '/v1/nodes/restore', $e, ['ids' => [$x['id']]])['json'];
    assert_eq([['id' => $x['id'], 'code' => 'not_found']], $r['failed']);
    assert_eq([$sub['id']], array_column(call('POST', '/v1/nodes/restore', $e, ['ids' => [$sub['id']]])['json']['done'], 'id'));
    assert_eq([$x['id']], array_column(call('POST', '/v1/nodes/restore', $e, ['ids' => [$x['id']]])['json']['done'], 'id'));
});
