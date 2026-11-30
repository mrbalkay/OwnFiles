<?php
declare(strict_types=1);

/** Sahip A (a@), üye B (b@), yabancı C (c@) ve A'nın "Ortak" klasörü. */
function share_fixture(): array
{
    $a = mk_user('a@test.local');
    $b = mk_user('b@test.local');
    $c = mk_user('c@test.local');
    db_exec('UPDATE users SET name = ? WHERE id = ?', ['Ayşe', $a]);
    db_exec('UPDATE users SET name = ? WHERE id = ?', ['Bora', $b]);
    $f = folder_create($a, null, 'Ortak');
    return [$a, $b, $c, $f];
}

function add_member(int $actor, string $nodeId, string $email, string $role): array
{
    return call('POST', "/v1/nodes/$nodeId/members", $actor, ['email' => $email, 'role' => $role]);
}

dbtest('üyeler: sahip e-postayla ekler, liste, düğüm alanları (owner/access/shared)', function () {
    [$a, $b, $c, $f] = share_fixture();
    $r = add_member($a, $f['id'], 'B@test.local', 'viewer');
    assert_eq(201, $r['status']);
    assert_eq(['user_id' => $b, 'name' => 'Bora', 'email' => 'b@test.local', 'role' => 'viewer', 'inherited_from' => null], $r['json']['member']);
    $l = call('GET', "/v1/nodes/{$f['id']}/members", $a)['json'];
    assert_eq(['id' => $a, 'name' => 'Ayşe', 'email' => 'a@test.local'], $l['owner']);
    assert_eq([$b], array_column($l['members'], 'user_id'));
    $own = call('GET', "/v1/nodes/{$f['id']}", $a)['json']['node'];
    assert_eq(['owner', true, ['id' => $a, 'name' => 'Ayşe']], [$own['access'], $own['shared'], $own['owner']]);
    foreach (['color', 'description', 'shortcut_target_id', 'comment_count'] as $k) {
        assert_true(array_key_exists($k, $own), "alan yok: $k");
    }
    $seen = call('GET', "/v1/nodes/{$f['id']}", $b)['json'];
    assert_eq('viewer', $seen['node']['access']);
    assert_eq([['id' => $f['id'], 'name' => 'Ortak']], $seen['path']);
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$f['id']}", $c)));
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$f['id']}/members", $c)));
    assert_eq('404 not_found', api_code(fn() => add_member($c, $f['id'], 'c@test.local', 'editor')));
    assert_eq('404 user_not_found', api_code(fn() => add_member($a, $f['id'], 'yok@test.local', 'viewer')));
    assert_eq('422 validation_failed', api_code(fn() => add_member($a, $f['id'], 'c@test.local', 'owner')));
    assert_eq('422 validation_failed', api_code(fn() => add_member($a, $f['id'], 'a@test.local', 'viewer')), 'sahip üye olamaz');
    assert_eq('403 forbidden', api_code(fn() => add_member($b, $f['id'], 'c@test.local', 'viewer')), 'görüntüleyen ekleyemez');
});

dbtest('üyeler: klasör paylaşımı alt öğelere miras, en yüksek rol, benimle paylaşılanlar', function () {
    [$a, $b, $c, $f] = share_fixture();
    $sub = folder_create($a, $f['id'], 'Alt');
    $file = put($a, $sub['id'], 'not.txt', 'merhaba')['node'];
    add_member($a, $f['id'], 'b@test.local', 'viewer');
    add_member($a, $sub['id'], 'b@test.local', 'editor');
    assert_eq('viewer', call('GET', "/v1/nodes/{$f['id']}", $b)['json']['node']['access']);
    $g = call('GET', "/v1/nodes/{$file['id']}", $b)['json'];
    assert_eq('editor', $g['node']['access'], 'en yüksek rol');
    assert_eq(['Ortak', 'Alt', 'not.txt'], array_column($g['path'], 'name'));
    $m = call('GET', "/v1/nodes/{$file['id']}/members", $a)['json']['members'];
    assert_eq([[$b, 'editor', $sub['id']]], array_map(fn($x) => [$x['user_id'], $x['role'], $x['inherited_from']], $m));
    $list = call('GET', '/v1/nodes', $b, [], ['parent' => $sub['id']])['json'];
    assert_eq(['not.txt'], array_column($list['nodes'], 'name'));
    assert_eq('editor', $list['nodes'][0]['access']);
    assert_eq(['Ortak', 'Alt'], array_column($list['folder']['path'], 'name'));
    $content = call('GET', "/v1/nodes/{$file['id']}/content", $b);
    assert_eq(blob_path(hash('sha256', 'merhaba')), $content['file']['path']);
    $swm = call('GET', '/v1/shared-with-me', $b)['json']['nodes'];
    assert_eq([$f['id']], array_column($swm, 'id'), 'yalnız kökler');
    assert_eq([], call('GET', '/v1/shared-with-me', $c)['json']['nodes']);
    assert_eq([], call('GET', '/v1/shared-with-me', $a)['json']['nodes']);
    assert_eq('404 not_found', api_code(fn() => call('GET', '/v1/nodes', $c, [], ['parent' => $sub['id']])));
});

dbtest('üyeler: rol değiştirme, çıkarma, üyenin kendini çıkarması', function () {
    [$a, $b, $c, $f] = share_fixture();
    add_member($a, $f['id'], 'b@test.local', 'viewer');
    add_member($a, $f['id'], 'c@test.local', 'viewer');
    assert_eq('403 forbidden', api_code(fn() => call('PATCH', "/v1/nodes/{$f['id']}/members/$c", $b, ['role' => 'editor'])));
    assert_eq('403 forbidden', api_code(fn() => call('DELETE', "/v1/nodes/{$f['id']}/members/$c", $b)));
    $p = call('PATCH', "/v1/nodes/{$f['id']}/members/$b", $a, ['role' => 'editor'])['json']['member'];
    assert_eq('editor', $p['role']);
    assert_eq('422 validation_failed', api_code(fn() => call('PATCH', "/v1/nodes/{$f['id']}/members/$b", $a, ['role' => 'x'])));
    // Düzenleyen üye yönetebilir
    call('PATCH', "/v1/nodes/{$f['id']}/members/$c", $b, ['role' => 'commenter']);
    assert_eq('commenter', call('GET', "/v1/nodes/{$f['id']}", $c)['json']['node']['access']);
    assert_eq(['ok' => true], call('DELETE', "/v1/nodes/{$f['id']}/members/$c", $c)['json'], 'kendini çıkarır');
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$f['id']}", $c)));
    call('DELETE', "/v1/nodes/{$f['id']}/members/$b", $a);
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$f['id']}", $b)));
    assert_eq('404 not_found', api_code(fn() => call('DELETE', "/v1/nodes/{$f['id']}/members/$b", $a)), 'üye değil');
    assert_eq(false, call('GET', "/v1/nodes/{$f['id']}", $a)['json']['node']['shared']);
});

dbtest('düzenleyen: paylaşılan ağaçta klasör, yükleme (sahibin kotası), ad, taşıma, çöp', function () {
    [$a, $b, $c, $f] = share_fixture();
    db_exec('UPDATE users SET quota_bytes = 100 WHERE id = ?', [$a]);
    add_member($a, $f['id'], 'b@test.local', 'editor');
    $mine = folder_create($b, null, 'Benim');
    $sub = call('POST', '/v1/folders', $b, ['parent_id' => $f['id'], 'name' => 'B klasörü'])['json']['node'];
    assert_eq(['editor', $a], [$sub['access'], $sub['owner']['id']]);
    assert_eq($b, (int) db_val('SELECT created_by FROM nodes WHERE id = ?', [$sub['id']]));
    // Yükleme API'siyle paylaşılan klasöre
    $s = call('POST', '/v1/uploads', $b, ['filename' => 'b.txt', 'size' => 5, 'parent_id' => $sub['id']]);
    assert_eq(201, $s['status']);
    call('PUT', "/v1/uploads/{$s['json']['id']}", $b, [], ['offset' => 0], mem_stream('bbbbb'));
    $done = call('POST', "/v1/uploads/{$s['json']['id']}/complete", $b)['json'];
    assert_eq(['created', $a], [$done['status'], $done['node']['owner']['id']]);
    assert_eq(5, (int) db_val('SELECT used_bytes FROM users WHERE id = ?', [$a]), 'sahibin kotası');
    assert_eq(0, (int) db_val('SELECT used_bytes FROM users WHERE id = ?', [$b]));
    assert_eq($b, (int) db_val('SELECT created_by FROM file_versions WHERE node_id = ?', [$done['node']['id']]));
    assert_eq('413 quota_exceeded', api_code(fn() => call('POST', '/v1/uploads', $b, ['filename' => 'big.bin', 'size' => 200, 'parent_id' => $sub['id']])));
    // Yeni sürüm (aynı ad) ve göreli yol
    assert_eq('versioned', put($b, $sub['id'], 'b.txt', 'cc')['status']);
    $rel = upload_start($b, ['filename' => 'r.txt', 'size' => 0, 'parent_id' => $f['id'], 'relative_path' => 'X/Y'], 'web');
    $rr = upload_complete($rel['id'], $b);
    assert_eq(['Ortak', 'X', 'Y', 'r.txt'], array_column(node_path($b, $rr['node']['id']), 'name'));
    // Ad değiştir, ağaç içinde taşı
    $ren = call('PATCH', "/v1/nodes/{$done['node']['id']}", $b, ['name' => 'b2.txt'])['json']['node'];
    assert_eq(['b2.txt', 'editor'], [$ren['name'], $ren['access']]);
    $mv = call('PATCH', "/v1/nodes/{$done['node']['id']}", $b, ['parent_id' => $f['id']])['json']['node'];
    assert_eq($f['id'], $mv['parent_id']);
    // Ağaç dışına taşıma yok
    assert_eq('403 forbidden', api_code(fn() => call('PATCH', "/v1/nodes/{$done['node']['id']}", $b, ['parent_id' => null])));
    assert_eq('422 validation_failed', api_code(fn() => call('PATCH', "/v1/nodes/{$done['node']['id']}", $b, ['parent_id' => $mine['id']])));
    assert_eq('422 validation_failed', api_code(fn() => call('PATCH', "/v1/nodes/{$mine['id']}", $b, ['parent_id' => $f['id']])), 'kendi düğümünü başkasının ağacına taşıyamaz');
    // Çöp: sahibin çöpüne gider, üye artık göremez
    call('DELETE', "/v1/nodes/{$sub['id']}", $b);
    assert_eq([$sub['id']], array_column(call('GET', '/v1/trash', $a)['json']['nodes'], 'id'));
    assert_eq([], call('GET', '/v1/trash', $b)['json']['nodes']);
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$sub['id']}", $b)));
    // Çöpe atan düzenleyen geri yükleyebilir (geri al), kalıcı silemez
    assert_eq('not_found', call('POST', '/v1/nodes/purge', $b, ['ids' => [$sub['id']]])['json']['failed'][0]['code']);
    assert_eq([$sub['id']], array_column(call('POST', '/v1/nodes/restore', $b, ['ids' => [$sub['id']]])['json']['done'], 'id'));
});

dbtest('görüntüleyen ve yorumcu yazamaz (403); yabancı 404', function () {
    [$a, $b, $c, $f] = share_fixture();
    $file = put($a, $f['id'], 'x.txt', 'x')['node'];
    add_member($a, $f['id'], 'b@test.local', 'commenter');
    assert_eq('403 forbidden', api_code(fn() => call('POST', '/v1/folders', $b, ['parent_id' => $f['id'], 'name' => 'Y'])));
    assert_eq('403 forbidden', api_code(fn() => call('PATCH', "/v1/nodes/{$file['id']}", $b, ['name' => 'y.txt'])));
    assert_eq('403 forbidden', api_code(fn() => call('DELETE', "/v1/nodes/{$file['id']}", $b)));
    assert_eq('403 forbidden', api_code(fn() => call('POST', '/v1/uploads', $b, ['filename' => 'u.txt', 'size' => 1, 'parent_id' => $f['id']])));
    assert_eq('403 forbidden', api_code(fn() => call('POST', '/v1/shares', $b, ['node_id' => $file['id']])));
    assert_eq('403 forbidden', api_code(fn() => call('POST', "/v1/nodes/{$file['id']}/versions/1/restore", $b)));
    assert_eq('404 not_found', api_code(fn() => call('POST', '/v1/folders', $c, ['parent_id' => $f['id'], 'name' => 'Y'])));
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$file['id']}/content", $c)));
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$file['id']}/versions", $c)));
    assert_eq(1, count(call('GET', "/v1/nodes/{$file['id']}/versions", $b)['json']['versions']));
    // Zip görüntüleyene açık, yabancıya değil
    assert_eq(200, call('POST', '/v1/zip', $b, ['ids' => [$f['id']]])['status']);
    assert_eq('404 not_found', api_code(fn() => call('POST', '/v1/zip', $c, ['ids' => [$f['id']]])));
});

dbtest('paylaşım bağlantısı: düzenleyen oluşturur ve kendi bağlantısını yönetir; sahip görür', function () {
    [$a, $b, $c, $f] = share_fixture();
    add_member($a, $f['id'], 'b@test.local', 'editor');
    $r = call('POST', '/v1/shares', $b, ['node_id' => $f['id']]);
    assert_eq(201, $r['status']);
    $id = $r['json']['share']['id'];
    $s = share_resolve(basename($r['json']['url']), null);
    assert_eq($f['id'], $s['node']['id']);
    assert_eq(1, count(call('GET', '/v1/shares', $a)['json']['shares']), 'sahip görür');
    assert_eq(1, count(call('GET', '/v1/shares', $b)['json']['shares']), 'oluşturan görür');
    assert_eq(0, count(call('GET', '/v1/shares', $c)['json']['shares']));
    assert_eq('404 not_found', api_code(fn() => call('DELETE', "/v1/shares/$id", $c)));
    call('DELETE', "/v1/shares/$id", $b);
    assert_eq('404 not_found', api_code(fn() => share_resolve(basename($r['json']['url']), null)));
});

dbtest('üye: kişisel yıldız sahibinkini değiştirmez; kopya kendi alanına (kendi kotası)', function () {
    [$a, $b, $c, $f] = share_fixture();
    $file = put($a, $f['id'], 'k.txt', 'kkkk')['node'];
    add_member($a, $f['id'], 'b@test.local', 'viewer');
    $st = call('PATCH', "/v1/nodes/{$file['id']}", $b, ['is_starred' => true])['json']['node'];
    assert_eq(true, $st['is_starred']);
    assert_eq(false, call('GET', "/v1/nodes/{$file['id']}", $a)['json']['node']['is_starred']);
    assert_eq([$file['id']], array_column(call('GET', '/v1/starred', $b)['json']['nodes'], 'id'));
    assert_eq([], call('GET', '/v1/starred', $a)['json']['nodes']);
    $cp = call('POST', '/v1/nodes/copy', $b, ['ids' => [$file['id']], 'parent_id' => null])['json']['done'][0];
    assert_eq(['owner', $b, 'k.txt'], [$cp['access'], $cp['owner']['id'], $cp['name']]);
    assert_eq(4, (int) db_val('SELECT used_bytes FROM users WHERE id = ?', [$b]));
    $cpf = call('POST', '/v1/nodes/copy', $b, ['ids' => [$f['id']], 'parent_id' => null])['json']['done'][0];
    assert_eq(['k.txt'], array_column(node_children($b, $cpf['id']), 'name'), 'klasör kopyası alt öğeleriyle');
    assert_eq('403 forbidden', api_code(fn() => node_copy($b, $file['id'], $f['id'])), 'görüntüleyen paylaşılan klasöre kopyalayamaz');
});

dbtest('düzenleyen: yazma işlemleri sahibin ağaç kilidini bekler', function () {
    [$a, $b, $c, $f] = share_fixture();
    add_member($a, $f['id'], 'b@test.local', 'editor');
    $x = folder_create($a, $f['id'], 'X');
    assert_waits_for_tree_lock($a, fn() => folder_create($b, $f['id'], 'Yeni'), 'üye klasör oluşturma');
    assert_waits_for_tree_lock($a, fn() => node_rename($b, $x['id'], 'X2', null), 'üye ad değiştirme');
    assert_waits_for_tree_lock($a, fn() => node_trash($b, $x['id']), 'üye çöp');
    assert_waits_for_tree_lock($a, fn() => put($b, $f['id'], 'p.txt', 'p'), 'üye dosya yazma');
});

dbtest('kalıcı silme üyelik, yorum, yıldız ve etkinlik kayıtlarını da siler', function () {
    [$a, $b, $c, $f] = share_fixture();
    add_member($a, $f['id'], 'b@test.local', 'editor');
    call('PATCH', "/v1/nodes/{$f['id']}", $b, ['is_starred' => true]);
    node_trash($a, $f['id']);
    node_purge($a, $f['id']);
    foreach (['node_members', 'node_stars', 'node_activity', 'node_comments'] as $t) {
        assert_eq(0, (int) db_val("SELECT COUNT(*) FROM $t WHERE node_id = ?", [$f['id']]), $t);
    }
});
