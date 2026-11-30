<?php
declare(strict_types=1);

dbtest('depolama: kullanım, çöp/eski sürüm boyutu, en büyük dosyalar sayfalı', function () {
    $u = mk_user('a@test.local', 1000);
    $v = mk_user('b@test.local');
    put($u, null, 'kucuk.txt', 'aa');
    put($u, null, 'buyuk.bin', str_repeat('x', 50));
    put($u, null, 'orta.txt', str_repeat('y', 10));
    put($u, null, 'orta.txt', str_repeat('z', 20)); // eski sürüm 10 bayt
    $t = put($u, null, 'cop.txt', str_repeat('c', 5))['node'];
    node_trash($u, $t['id']);
    folder_create($u, null, 'Klasör');
    put($v, null, 'baskasinin.bin', str_repeat('q', 500));
    $r = call('GET', '/v1/storage', $u)['json'];
    assert_eq([87, 1000, 5, 10], [$r['used_bytes'], $r['quota_bytes'], $r['trash_bytes'], $r['versions_bytes']]);
    assert_eq(['buyuk.bin', 'orta.txt', 'kucuk.txt'], array_column($r['files'], 'name'), 'boyuta göre, çöp ve klasör hariç');
    $p = call('GET', '/v1/storage', $u, [], ['limit' => 1, 'offset' => 1])['json']['files'];
    assert_eq(['orta.txt'], array_column($p, 'name'));
    assert_eq('401 unauthorized', api_code(fn() => call('GET', '/v1/storage', null)));
});

dbtest('ana sayfa: son açılan/düzenlenen dosyalar ve sık kullanılan klasörler', function () {
    [$a, $b, $c, $f] = share_fixture();
    $p = folder_create($a, null, 'Projeler');
    $x = put($a, $p['id'], 'x.txt', 'x')['node'];
    $y = put($a, $p['id'], 'y.txt', 'y')['node'];
    $z = put($a, $f['id'], 'z.txt', 'z')['node'];
    $eski = put($a, null, 'eski.txt', 'e')['node'];
    db_exec('UPDATE node_activity SET at = ? WHERE node_id = ?', [gmdate('Y-m-d H:i:s', time() - 40 * 86400), $eski['id']]);
    db_exec('UPDATE node_activity SET at = ? WHERE node_id = ?', [gmdate('Y-m-d H:i:s', time() - 100), $x['id']]);
    $h = call('GET', '/v1/home', $a)['json'];
    assert_eq([$z['id'], $y['id'], $x['id']], array_column($h['recent'], 'id'), 'yeni önce, 30 günden eskiler yok');
    assert_eq($p['id'], $h['folders'][0]['id'], 'en çok etkinlik olan klasör önce');
    assert_true(in_array($f['id'], array_column($h['folders'], 'id'), true));
    // Üye: paylaşılan dosyayı açınca önerilere girer; erişimi kalkınca çıkar
    add_member($a, $f['id'], 'b@test.local', 'viewer');
    call('GET', "/v1/nodes/{$z['id']}/content", $b);
    $hb = call('GET', '/v1/home', $b)['json'];
    assert_eq([$z['id']], array_column($hb['recent'], 'id'));
    assert_eq('viewer', $hb['recent'][0]['access']);
    call('DELETE', "/v1/nodes/{$f['id']}/members/$b", $a);
    assert_eq([], call('GET', '/v1/home', $b)['json']['recent']);
    assert_eq(['recent' => [], 'folders' => []], call('GET', '/v1/home', $c)['json']);
});

dbtest('metin belgesi: oluştur, oku, kaydet (sürüm), if_version çakışması', function () {
    [$a, $b, $c, $f] = share_fixture();
    $r = call('POST', '/v1/files/text', $a, ['parent_id' => $f['id'], 'name' => 'Notlar', 'content' => "Merhaba\nDünya"]);
    assert_eq(201, $r['status']);
    $n = $r['json']['node'];
    assert_eq(['Notlar.txt', 'text/plain', strlen("Merhaba\nDünya")], [$n['name'], $n['mime'], $n['size']]);
    assert_eq('Liste.md', call('POST', '/v1/files/text', $a, ['parent_id' => null, 'name' => 'Liste.md', 'content' => '# Liste'])['json']['node']['name']);
    assert_eq('409 name_exists', api_code(fn() => call('POST', '/v1/files/text', $a, ['parent_id' => $f['id'], 'name' => 'notlar.txt', 'content' => ''])));
    assert_eq('422 validation_failed', api_code(fn() => call('POST', '/v1/files/text', $a, ['name' => 'a.docx', 'content' => 'x'])));
    assert_eq('422 validation_failed', api_code(fn() => call('POST', '/v1/files/text', $a, ['name' => 'b.txt', 'content' => str_repeat('a', 5 * 1024 * 1024 + 1)])));
    $g = call('GET', "/v1/nodes/{$n['id']}/text", $a)['json'];
    assert_eq("Merhaba\nDünya", $g['content']);
    assert_eq($n['id'], $g['node']['id']);
    $s1 = call('PUT', "/v1/nodes/{$n['id']}/text", $a, ['content' => 'v2', 'if_version' => $n['version']])['json']['node'];
    assert_eq(2, $s1['size']);
    assert_eq('v2', call('GET', "/v1/nodes/{$n['id']}/text", $a)['json']['content']);
    $e = assert_throws(ApiError::class, fn() => call('PUT', "/v1/nodes/{$n['id']}/text", $a, ['content' => 'v3', 'if_version' => $n['version']]));
    assert_eq([409, 'version_conflict', $s1['version']], [$e->status, $e->errorCode, $e->extra['node']['version']]);
    $same = call('PUT', "/v1/nodes/{$n['id']}/text", $a, ['content' => 'v2'])['json']['node'];
    assert_eq($s1['version'], $same['version'], 'içerik aynıysa değişmez');
    $pdf = put($a, null, 'b.pdf', '%PDF')['node'];
    assert_eq('422 not_text', api_code(fn() => call('GET', "/v1/nodes/{$pdf['id']}/text", $a)));
    assert_eq('422 not_text', api_code(fn() => call('PUT', "/v1/nodes/{$pdf['id']}/text", $a, ['content' => 'x'])));
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$n['id']}/text", $c)));
});

dbtest('metin belgesi: aynı dakikadaki kayıtlar aynı kişininse birleşir; düzenleyen yazar, görüntüleyen okur', function () {
    [$a, $b, $c, $f] = share_fixture();
    add_member($a, $f['id'], 'b@test.local', 'editor');
    add_member($a, $f['id'], 'c@test.local', 'viewer');
    $n = call('POST', '/v1/files/text', $b, ['parent_id' => $f['id'], 'name' => 'Ortak.md', 'content' => 'a'])['json']['node'];
    assert_eq([$a, 'editor'], [$n['owner']['id'], $n['access']]);
    call('PUT', "/v1/nodes/{$n['id']}/text", $b, ['content' => 'ab']);
    call('PUT', "/v1/nodes/{$n['id']}/text", $b, ['content' => 'abc']);
    $vers = call('GET', "/v1/nodes/{$n['id']}/versions", $a)['json']['versions'];
    assert_eq(1, count($vers), 'aynı dakika, aynı kişi: birleşti');
    assert_eq(3, $vers[0]['size']);
    assert_eq(3, (int) db_val('SELECT used_bytes FROM users WHERE id = ?', [$a]), 'kota birleşen sürümü bir kez sayar');
    assert_eq(1, (int) db_val('SELECT ref_count FROM blobs WHERE sha256 = ?', [hash('sha256', 'abc')]));
    assert_eq(0, (int) db_val('SELECT ref_count FROM blobs WHERE sha256 = ?', [hash('sha256', 'ab')]), 'ara içerik bırakıldı');
    call('PUT', "/v1/nodes/{$n['id']}/text", $a, ['content' => 'abcd']);
    assert_eq(2, count(call('GET', "/v1/nodes/{$n['id']}/versions", $a)['json']['versions']), 'başka kişi: yeni sürüm');
    db_exec('UPDATE file_versions SET created_at = ? WHERE node_id = ?', [gmdate('Y-m-d H:i:s', time() - 120), $n['id']]);
    call('PUT', "/v1/nodes/{$n['id']}/text", $a, ['content' => 'abcde']);
    assert_eq(3, count(call('GET', "/v1/nodes/{$n['id']}/versions", $a)['json']['versions']), 'dakika geçti: yeni sürüm');
    assert_eq('abcde', call('GET', "/v1/nodes/{$n['id']}/text", $c)['json']['content']);
    assert_eq('403 forbidden', api_code(fn() => call('PUT', "/v1/nodes/{$n['id']}/text", $c, ['content' => 'x'])));
    assert_eq('403 forbidden', api_code(fn() => call('POST', '/v1/files/text', $c, ['parent_id' => $f['id'], 'name' => 'c.txt', 'content' => 'x'])));
    $d = mk_user('d@test.local');
    assert_eq('404 not_found', api_code(fn() => call('PUT', "/v1/nodes/{$n['id']}/text", $d, ['content' => 'x'])));
});
