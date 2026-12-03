<?php
declare(strict_types=1);

function call(string $method, string $path, ?int $u, array $body = [], array $query = [], $stream = null): array
{
    return api_route($method, $path, $u !== null ? user_find($u) : null, $body, $query, $stream);
}

dbtest('api: giriş gerekli, ping açık', function () {
    assert_eq(200, call('GET', '/v1/ping', null)['status']);
    assert_eq('401 unauthorized', api_code(fn() => call('GET', '/v1/nodes', null)));
    assert_eq('405 method_not_allowed', api_code(fn() => call('DELETE', '/v1/ping', null)));
});

dbtest('api: klasör oluştur, listele, yeniden adlandır, taşı, yıldızla, çöp', function () {
    $u = mk_user();
    $r = call('POST', '/v1/folders', $u, ['parent_id' => null, 'name' => 'Belgeler']);
    assert_eq(201, $r['status']);
    $id = $r['json']['node']['id'];
    $sub = call('POST', '/v1/folders', $u, ['parent_id' => $id, 'name' => 'Alt'])['json']['node'];
    $list = call('GET', '/v1/nodes', $u, [], ['parent' => $id])['json'];
    assert_eq('Belgeler', $list['folder']['name']);
    assert_eq([['id' => $id, 'name' => 'Belgeler']], $list['folder']['path']);
    assert_eq(['Alt'], array_column($list['nodes'], 'name'));
    assert_eq(null, call('GET', '/v1/nodes', $u, [], ['parent' => 'root'])['json']['folder']);
    $p = call('PATCH', "/v1/nodes/{$sub['id']}", $u, ['name' => 'Alt2', 'parent_id' => null, 'is_starred' => true, 'if_version' => $sub['version']])['json']['node'];
    assert_eq(['Alt2', null, true], [$p['name'], $p['parent_id'], $p['is_starred']]);
    assert_eq(['Alt2'], array_column(call('GET', '/v1/starred', $u)['json']['nodes'], 'name'));
    call('DELETE', "/v1/nodes/{$sub['id']}", $u);
    assert_eq(['Alt2'], array_column(call('GET', '/v1/trash', $u)['json']['nodes'], 'name'));
    $g = call('GET', "/v1/nodes/$id", $u)['json'];
    assert_eq('Belgeler', $g['node']['name']);
});

dbtest('api: toplu işlemler kısmi başarı döner', function () {
    $u = mk_user();
    $a = folder_create($u, null, 'A');
    $b = folder_create($u, null, 'B');
    $r = call('POST', '/v1/nodes/move', $u, ['ids' => [$a['id'], $b['id'], uuid4()], 'parent_id' => $b['id']])['json'];
    assert_eq([$a['id']], array_column($r['done'], 'id'));
    assert_eq(2, count($r['failed']));
    $codes = array_column($r['failed'], 'code');
    sort($codes);
    assert_eq(['invalid_parent', 'not_found'], $codes);
    $c = call('POST', '/v1/nodes/copy', $u, ['ids' => [$b['id']], 'parent_id' => null])['json'];
    assert_eq('B (kopya)', $c['done'][0]['name']);
    call('POST', '/v1/nodes/trash', $u, ['ids' => [$b['id']]]);
    assert_eq(1, count(call('POST', '/v1/nodes/restore', $u, ['ids' => [$b['id']]])['json']['done']));
    call('POST', '/v1/nodes/trash', $u, ['ids' => [$b['id']]]);
    assert_eq(1, count(call('POST', '/v1/nodes/purge', $u, ['ids' => [$b['id']]])['json']['done']));
});

dbtest('api: yükleme, içerik, sürümler, arama, son, kullanım, değişiklikler', function () {
    $u = mk_user();
    $s = call('POST', '/v1/uploads', $u, ['filename' => 'Kira Sözleşmesi.pdf', 'size' => 4, 'parent_id' => 'root']);
    assert_eq(201, $s['status']);
    $id = $s['json']['id'];
    $r = call('PUT', "/v1/uploads/$id", $u, [], ['offset' => '0', 'complete' => '1'], mem_stream('%PDF'));
    assert_eq('created', $r['json']['complete']['status']);
    $node = $r['json']['complete']['node'];
    $f = call('GET', "/v1/nodes/{$node['id']}/content", $u, [], ['inline' => '1']);
    assert_eq(['application/pdf', 'Kira Sözleşmesi.pdf', true], [$f['file']['mime'], $f['file']['name'], $f['file']['inline']]);
    assert_eq('%PDF', file_get_contents($f['file']['path']));
    $s2 = call('POST', '/v1/uploads', $u, ['filename' => 'kira sözleşmesi.pdf', 'size' => 5])['json'];
    call('PUT', "/v1/uploads/{$s2['id']}", $u, [], ['offset' => '0'], mem_stream('%PDF2'));
    assert_eq('versioned', call('POST', "/v1/uploads/{$s2['id']}/complete", $u)['json']['status']);
    $vers = call('GET', "/v1/nodes/{$node['id']}/versions", $u)['json']['versions'];
    assert_eq(2, count($vers));
    $old = call('GET', "/v1/nodes/{$node['id']}/versions/{$vers[1]['id']}/content", $u);
    assert_eq('%PDF', file_get_contents($old['file']['path']));
    call('POST', "/v1/nodes/{$node['id']}/versions/{$vers[1]['id']}/restore", $u);
    assert_eq(['Kira Sözleşmesi.pdf'], array_column(call('GET', '/v1/search', $u, [], ['q' => 'sozlesme'])['json']['nodes'], 'name'), 'aksan duyarsız');
    assert_eq([], call('GET', '/v1/search', $u, [], ['q' => '%'])['json']['nodes'], 'joker karakter kaçışlı');
    assert_eq(1, count(call('GET', '/v1/recent', $u)['json']['nodes']));
    $use = call('GET', '/v1/usage', $u)['json'];
    assert_eq([13, null, 0, 9], [$use['used_bytes'], $use['quota_bytes'], $use['trash_bytes'], $use['versions_bytes']]);
    $ch = call('GET', '/v1/changes', $u, [], ['cursor' => '0'])['json'];
    assert_true(count($ch['changes']) >= 3);
    $t = call('GET', "/v1/nodes/{$node['id']}/thumb", $u);
    assert_true(in_array($t['status'], [200, 202], true));
});

dbtest('api: kullanım — disk bilgisi yalnız yöneticiye', function () {
    $u = mk_user();
    assert_true(!array_key_exists('disk', call('GET', '/v1/usage', $u)['json']), 'normal kullanıcı diski görmez');
    assert_true(!array_key_exists('disk', call('GET', '/v1/storage', $u)['json']), 'depolama sayfası da göstermez');
    $admin = user_create('admin@test.local', 'parola-12345', 'Yönetici', true, null);
    $d = call('GET', '/v1/usage', $admin)['json']['disk'];
    assert_true($d === null || ($d['total_bytes'] > 0 && $d['free_bytes'] >= 0 && $d['free_bytes'] <= $d['total_bytes']));
});

dbtest('api: zip indir, başkasının düğümü 404', function () {
    $u = mk_user();
    $v = mk_user('b@test.local');
    $a = folder_create($u, null, 'A');
    put($u, $a['id'], 'x.txt', 'x');
    $z = call('POST', '/v1/zip', $u, ['ids' => [$a['id']]])['json'];
    assert_true(str_starts_with($z['download'], 'zip/'));
    $f = call('GET', '/v1/' . $z['download'], $u, [], ['name' => 'A.zip']);
    assert_eq(['application/zip', 'A.zip'], [$f['file']['mime'], $f['file']['name']]);
    assert_eq('404 not_found', api_code(fn() => call('GET', '/v1/' . $z['download'], $v)));
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$a['id']}", $v)));
    assert_eq('404 not_found', api_code(fn() => call('PATCH', "/v1/nodes/{$a['id']}", $v, ['name' => 'X'])));
});

dbtest('api: doğrulama 422, kota 413', function () {
    $u = mk_user('a@test.local', 3);
    $e = assert_throws(ApiError::class, fn() => call('POST', '/v1/folders', $u, ['name' => 'a:b']));
    assert_eq([422, 'validation_failed', 'name'], [$e->status, $e->errorCode, $e->extra['field']]);
    assert_eq('413 quota_exceeded', api_code(fn() => call('POST', '/v1/uploads', $u, ['filename' => 'b.bin', 'size' => 4])));
});
