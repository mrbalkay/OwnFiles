<?php
declare(strict_types=1);

dbtest('etkinlik: kim ne yaptı, klasörde alt öğeler, açma gösterilmez, erişim', function () {
    [$a, $b, $c, $f] = share_fixture();
    add_member($a, $f['id'], 'b@test.local', 'editor');
    $file = put($b, $f['id'], 'n.txt', 'bir')['node'];
    put($b, $f['id'], 'n.txt', 'iki');
    node_rename($a, $file['id'], 'm.txt', null);
    call('GET', "/v1/nodes/{$file['id']}/content", $b);
    $act = call('GET', "/v1/nodes/{$file['id']}/activity", $b)['json']['activity'];
    assert_eq(['rename', 'upload', 'create'], array_column($act, 'action'), 'yeni önce, open yok');
    assert_eq(['id' => $a, 'name' => 'Ayşe'], $act[0]['user']);
    assert_eq('n.txt → m.txt', $act[0]['detail']);
    assert_eq($b, $act[2]['user']['id']);
    assert_true(str_ends_with($act[0]['at'], 'Z'));
    assert_eq(['id' => $file['id'], 'name' => 'm.txt'], $act[0]['node']);
    $fa = call('GET', "/v1/nodes/{$f['id']}/activity", $a, [], ['limit' => 2])['json']['activity'];
    assert_eq(2, count($fa));
    $all = array_column(call('GET', "/v1/nodes/{$f['id']}/activity", $a)['json']['activity'], 'action');
    assert_eq(['rename', 'upload', 'create', 'member_add', 'create'], $all, 'klasör: alt öğeler dahil');
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$f['id']}/activity", $c)));
});

dbtest('etkinlik: taşıma, çöp, geri yükleme, paylaşım bağlantısı ve üye değişiklikleri yazılır', function () {
    [$a, $b, $c, $f] = share_fixture();
    $x = folder_create($a, null, 'X');
    node_move($a, $x['id'], $f['id'], null);
    node_trash($a, $x['id']);
    node_restore($a, $x['id']);
    share_create($a, $x['id'], []);
    add_member($a, $x['id'], 'b@test.local', 'viewer');
    call('PATCH', "/v1/nodes/{$x['id']}/members/$b", $a, ['role' => 'editor']);
    call('DELETE', "/v1/nodes/{$x['id']}/members/$b", $a);
    $acts = array_column(call('GET', "/v1/nodes/{$x['id']}/activity", $a)['json']['activity'], 'action');
    assert_eq(['member_remove', 'member_update', 'member_add', 'share', 'restore', 'trash', 'move', 'create'], $acts);
});

dbtest('yorumlar: yorumcu yazar, görüntüleyen okur ama yazamaz, silme kuralları', function () {
    [$a, $b, $c, $f] = share_fixture();
    $file = put($a, $f['id'], 'r.pdf', '%PDF')['node'];
    $d = mk_user('d@test.local');
    add_member($a, $f['id'], 'b@test.local', 'commenter');
    add_member($a, $f['id'], 'd@test.local', 'viewer');
    $r = call('POST', "/v1/nodes/{$file['id']}/comments", $b, ['body' => '  Sayfa 3 hatalı <b>!</b> ']);
    assert_eq(201, $r['status']);
    $cm = $r['json']['comment'];
    assert_eq(['user' => ['id' => $b, 'name' => 'Bora'], 'body' => 'Sayfa 3 hatalı <b>!</b>'], ['user' => $cm['user'], 'body' => $cm['body']]);
    assert_true(is_int($cm['id']) && str_ends_with($cm['created_at'], 'Z'));
    call('POST', "/v1/nodes/{$file['id']}/comments", $a, ['body' => 'Düzelttim']);
    $list = call('GET', "/v1/nodes/{$file['id']}/comments", $d)['json']['comments'];
    assert_eq(['Sayfa 3 hatalı <b>!</b>', 'Düzelttim'], array_column($list, 'body'), 'eski önce');
    assert_eq(2, call('GET', "/v1/nodes/{$file['id']}", $a)['json']['node']['comment_count']);
    assert_eq('403 forbidden', api_code(fn() => call('POST', "/v1/nodes/{$file['id']}/comments", $d, ['body' => 'x'])));
    assert_eq('404 not_found', api_code(fn() => call('POST', "/v1/nodes/{$file['id']}/comments", $c, ['body' => 'x'])));
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$file['id']}/comments", $c)));
    assert_eq('422 validation_failed', api_code(fn() => call('POST', "/v1/nodes/{$file['id']}/comments", $b, ['body' => '   '])));
    assert_eq('422 validation_failed', api_code(fn() => call('POST', "/v1/nodes/{$file['id']}/comments", $b, ['body' => str_repeat('ç', 4001)])));
    $mine = $list[0]['id'];
    $owners = $list[1]['id'];
    assert_eq('403 forbidden', api_code(fn() => call('DELETE', "/v1/comments/$owners", $b)), 'başkasının yorumu');
    assert_eq('403 forbidden', api_code(fn() => call('DELETE', "/v1/comments/$mine", $d)));
    assert_eq('404 not_found', api_code(fn() => call('DELETE', "/v1/comments/$mine", $c)));
    assert_eq('404 not_found', api_code(fn() => call('DELETE', '/v1/comments/99999', $a)));
    assert_eq(['ok' => true], call('DELETE', "/v1/comments/$mine", $b)['json'], 'yorum sahibi siler');
    assert_eq(['ok' => true], call('DELETE', "/v1/comments/$owners", $a)['json']);
    // dosya sahibi başkasının yorumunu da siler
    $id = call('POST', "/v1/nodes/{$file['id']}/comments", $b, ['body' => 'yine'])['json']['comment']['id'];
    call('DELETE', "/v1/comments/$id", $a);
    assert_eq([], call('GET', "/v1/nodes/{$file['id']}/comments", $a)['json']['comments']);
    assert_true(in_array('comment', array_column(call('GET', "/v1/nodes/{$file['id']}/activity", $a)['json']['activity'], 'action'), true));
});

dbtest('kısayol: hedefe işaret eder, ad çakışması, hedef silinince bulunamaz', function () {
    [$a, $b, $c, $f] = share_fixture();
    $file = put($a, $f['id'], 'plan.pdf', '%PDF')['node'];
    add_member($a, $f['id'], 'b@test.local', 'viewer');
    $r = call('POST', '/v1/shortcuts', $b, ['target_id' => $file['id'], 'parent_id' => null]);
    assert_eq(201, $r['status']);
    $s = $r['json']['node'];
    assert_eq(['shortcut', 'plan.pdf', $file['id'], 'owner', $b, 0], [$s['kind'], $s['name'], $s['shortcut_target_id'], $s['access'], $s['owner']['id'], $s['size']]);
    assert_eq('plan (2).pdf', call('POST', '/v1/shortcuts', $b, ['target_id' => $file['id']])['json']['node']['name']);
    $names = array_column(call('GET', '/v1/nodes', $b)['json']['nodes'], 'name');
    sort($names);
    assert_eq(['plan (2).pdf', 'plan.pdf'], $names);
    assert_eq('404 not_found', api_code(fn() => call('POST', '/v1/shortcuts', $c, ['target_id' => $file['id']])), 'hedefe erişimi yok');
    assert_eq('403 forbidden', api_code(fn() => call('POST', '/v1/shortcuts', $b, ['target_id' => $file['id'], 'parent_id' => $f['id']])), 'görüntüleyen paylaşılan klasöre ekleyemez');
    assert_eq('422 validation_failed', api_code(fn() => call('POST', '/v1/shortcuts', $b, ['target_id' => $s['id']])), 'kısayola kısayol yok');
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$s['id']}/content", $b)), 'kısayolun içeriği yok');
    node_trash($a, $file['id']);
    assert_eq('404 not_found', api_code(fn() => call('GET', "/v1/nodes/{$s['shortcut_target_id']}", $b)), 'hedef silinince bulunamadı');
    assert_eq('shortcut', call('GET', "/v1/nodes/{$s['id']}", $b)['json']['node']['kind'], 'kısayol durur');
    // kısayol kopyalanınca hedefi korunur, zip'e girmez
    $cp = call('POST', '/v1/nodes/copy', $b, ['ids' => [$s['id']], 'parent_id' => null])['json']['done'][0];
    assert_eq($file['id'], $cp['shortcut_target_id']);
});

dbtest('renk ve açıklama: PATCH ile, doğrulama, yalnız düzenleyen', function () {
    [$a, $b, $c, $f] = share_fixture();
    $file = put($a, $f['id'], 'x.txt', 'x')['node'];
    add_member($a, $f['id'], 'b@test.local', 'editor');
    $n = call('PATCH', "/v1/nodes/{$f['id']}", $b, ['color' => '#4986e7', 'description' => 'Aile belgeleri'])['json']['node'];
    assert_eq(['#4986e7', 'Aile belgeleri', 2], [$n['color'], $n['description'], $n['version']]);
    $n = call('PATCH', "/v1/nodes/{$f['id']}", $a, ['color' => null, 'description' => ''])['json']['node'];
    assert_eq([null, null], [$n['color'], $n['description']]);
    assert_eq('Dosya notu', call('PATCH', "/v1/nodes/{$file['id']}", $a, ['description' => 'Dosya notu'])['json']['node']['description']);
    $e = api_code(fn() => call('PATCH', "/v1/nodes/{$f['id']}", $a, ['color' => '#123456']));
    assert_eq('422 validation_failed', $e);
    assert_eq('422 validation_failed', api_code(fn() => call('PATCH', "/v1/nodes/{$file['id']}", $a, ['color' => '#4986e7'])), 'dosyaya renk yok');
    assert_eq('422 validation_failed', api_code(fn() => call('PATCH', "/v1/nodes/{$f['id']}", $a, ['description' => str_repeat('a', 1001)])));
    add_member($a, $f['id'], 'c@test.local', 'commenter');
    assert_eq('403 forbidden', api_code(fn() => call('PATCH', "/v1/nodes/{$f['id']}", $c, ['description' => 'x'])));
    $d = mk_user('d@test.local');
    assert_eq('404 not_found', api_code(fn() => call('PATCH', "/v1/nodes/{$f['id']}", $d, ['color' => '#4986e7'])));
    assert_eq(12, count(FOLDER_COLORS));
});

dbtest('kopyasını oluştur: aynı klasörde "ad (kopya)", üye için kendi alanı', function () {
    [$a, $b, $c, $f] = share_fixture();
    $file = put($a, $f['id'], 'rapor.pdf', '%PDF-1')['node'];
    $r = call('POST', "/v1/nodes/{$file['id']}/copy-here", $a);
    assert_eq(201, $r['status']);
    assert_eq(['rapor (kopya).pdf', $f['id']], [$r['json']['node']['name'], $r['json']['node']['parent_id']]);
    assert_eq('rapor (kopya 2).pdf', call('POST', "/v1/nodes/{$file['id']}/copy-here", $a)['json']['node']['name']);
    $fc = call('POST', "/v1/nodes/{$f['id']}/copy-here", $a)['json']['node'];
    assert_eq(['Ortak (kopya)', null], [$fc['name'], $fc['parent_id']]);
    add_member($a, $f['id'], 'b@test.local', 'viewer');
    $bc = call('POST', "/v1/nodes/{$file['id']}/copy-here", $b)['json']['node'];
    assert_eq([null, $b], [$bc['parent_id'], $bc['owner']['id']], 'görüntüleyen: kendi köküne');
    add_member($a, $f['id'], 'c@test.local', 'editor');
    $cc = call('POST', "/v1/nodes/{$file['id']}/copy-here", $c)['json']['node'];
    assert_eq([$f['id'], $a], [$cc['parent_id'], $cc['owner']['id']], 'düzenleyen: aynı klasöre, sahibin alanı');
    $d = mk_user('d@test.local');
    assert_eq('404 not_found', api_code(fn() => call('POST', "/v1/nodes/{$file['id']}/copy-here", $d)));
});

dbtest('etkinlik: üye çöpteki alt öğelerin etkinliğini görmez, sahip görür', function () {
    [$a, $b, $c, $f] = share_fixture();
    add_member($a, $f['id'], 'b@test.local', 'viewer');
    $x = put($a, $f['id'], 'gizlenen.txt', 'x')['node'];
    node_trash($a, $x['id']);
    $forB = array_column(array_column(call('GET', "/v1/nodes/{$f['id']}/activity", $b)['json']['activity'], 'node'), 'name');
    assert_true(!in_array('gizlenen.txt', $forB, true), 'üye görmemeli');
    $forA = array_column(array_column(call('GET', "/v1/nodes/{$f['id']}/activity", $a)['json']['activity'], 'node'), 'name');
    assert_true(in_array('gizlenen.txt', $forA, true), 'sahip görmeli');
});
