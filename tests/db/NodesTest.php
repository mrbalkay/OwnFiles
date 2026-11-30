<?php
declare(strict_types=1);

function mk_user(string $email = 'a@test.local', ?int $quota = null): int
{
    return user_create($email, 'parola-12345', 'Test', false, $quota);
}

/** Test için kullanıcının klasörüne doğrudan dosya düğümü (Task 5'ten bağımsız). */
function mk_file(int $u, ?string $parent, string $name, string $content): array
{
    $sha = hash('sha256', $content);
    $p = temp_dir('ofsrc') . '/c';
    file_put_contents($p, $content);
    blob_put($p, $sha, true);
    $id = uuid4();
    $now = now_utc();
    db_exec("INSERT INTO nodes (id, user_id, parent_id, kind, name, name_key, size, mime, created_at, updated_at) VALUES (?, ?, ?, 'file', ?, ?, ?, 'text/plain', ?, ?)",
        [$id, $u, $parent, $name, name_key($name), strlen($content), $now, $now]);
    db_exec('INSERT INTO file_versions (node_id, blob_sha256, size, created_at, created_by, source) VALUES (?, ?, ?, ?, ?, ?)', [$id, $sha, strlen($content), $now, $u, 'web']);
    db_exec('UPDATE nodes SET current_version_id = ? WHERE id = ?', [(int) db()->lastInsertId(), $id]);
    quota_add($u, strlen($content));
    return node_get($u, $id);
}

function api_code(callable $fn): string
{
    $e = assert_throws(ApiError::class, $fn);
    return $e->status . ' ' . $e->errorCode;
}

dbtest('düğüm: klasör oluştur, listele, yol', function () {
    $u = mk_user();
    $a = folder_create($u, null, 'Belgeler');
    $b = folder_create($u, $a['id'], '2026');
    mk_file($u, $a['id'], 'z.txt', 'z');
    $kids = node_children($u, $a['id']);
    assert_eq(['2026', 'z.txt'], array_column($kids, 'name'), 'klasörler önce');
    assert_eq([['id' => $a['id'], 'name' => 'Belgeler'], ['id' => $b['id'], 'name' => '2026']], node_path($u, $b['id']));
    assert_eq(['Belgeler'], array_column(node_children($u, null), 'name'));
    $j = node_json($b);
    foreach (['id', 'parent_id', 'kind', 'name', 'size', 'mime', 'is_starred', 'trashed_at', 'created_at', 'updated_at', 'version', 'has_preview'] as $k) {
        assert_true(array_key_exists($k, $j), "alan yok: $k");
    }
});

dbtest('düğüm: aynı ad (büyük/küçük harf farklı) 409, başkasının düğümü 404', function () {
    $u = mk_user();
    $v = mk_user('b@test.local');
    folder_create($u, null, 'Fatura');
    assert_eq('409 name_exists', api_code(fn() => folder_create($u, null, 'fatura')));
    $x = folder_create($v, null, 'Fatura'); // başka kullanıcı serbest
    assert_eq('404 not_found', api_code(fn() => node_get($u, $x['id'])));
    assert_eq('404 not_found', api_code(fn() => folder_create($u, $x['id'], 'iç')));
    assert_eq('404 not_found', api_code(fn() => node_get($u, 'bozuk-id')));
});

dbtest('düğüm: yeniden adlandırma, sürüm denetimi, klasörü kendi altına taşıma reddi', function () {
    $u = mk_user();
    $a = folder_create($u, null, 'A');
    $b = folder_create($u, $a['id'], 'B');
    $r = node_rename($u, $a['id'], 'A2', (int) $a['version']);
    assert_eq('A2', $r['name']);
    assert_eq((int) $a['version'] + 1, (int) $r['version']);
    assert_eq('409 version_conflict', api_code(fn() => node_rename($u, $a['id'], 'A3', (int) $a['version'])));
    $e = assert_throws(ValidationError::class, fn() => node_move($u, $a['id'], $b['id'], null));
    assert_eq('parent_id', $e->field);
    assert_throws(ValidationError::class, fn() => node_move($u, $a['id'], $a['id'], null));
    $m = node_move($u, $b['id'], null, null);
    assert_eq(null, $m['parent_id']);
});

dbtest('düğüm: çöp, geri yükleme ve ad çakışması', function () {
    $u = mk_user();
    $a = folder_create($u, null, 'Proje');
    $f = mk_file($u, $a['id'], 'rapor.pdf', 'r1');
    node_trash($u, $a['id']);
    assert_eq([], node_children($u, null));
    assert_eq([$a['id']], array_column(trash_list($u), 'id'), 'yalnız kök');
    folder_create($u, null, 'Proje');
    $back = node_restore($u, $a['id']);
    assert_eq('Proje (geri yüklendi)', $back['name']);
    assert_eq(['rapor.pdf'], array_column(node_children($u, $a['id']), 'name'), 'alt öğeler de döndü');
    // Üst klasörü çöpte olan dosya köke döner
    node_trash($u, $f['id']);
    node_trash($u, $a['id']);
    $ff = node_restore($u, $f['id']);
    assert_eq(null, $ff['parent_id']);
});

dbtest('düğüm: kopyalama blob sayacını ve kotayı artırır; kota aşımı', function () {
    $u = mk_user('a@test.local', 10);
    $f = mk_file($u, null, 'a.txt', 'abcd');
    $sha = hash('sha256', 'abcd');
    $c = node_copy($u, $f['id'], null);
    assert_eq('a (kopya).txt', $c['name']);
    assert_eq(2, (int) db_val('SELECT ref_count FROM blobs WHERE sha256 = ?', [$sha]));
    assert_eq(8, (int) db_val('SELECT used_bytes FROM users WHERE id = ?', [$u]));
    $e = assert_throws(ValidationError::class, fn() => node_copy($u, $f['id'], null));
    assert_eq('quota_exceeded', $e->getMessage());
});

dbtest('düğüm: kalıcı silme, değişiklik akışı', function () {
    $u = mk_user();
    $a = folder_create($u, null, 'A');
    $f = mk_file($u, $a['id'], 'x.txt', 'xyz');
    node_rename($u, $a['id'], 'B', null);
    assert_eq('409 not_in_trash', api_code(fn() => node_purge($u, $a['id'])));
    node_trash($u, $a['id']);
    node_purge($u, $a['id']);
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM nodes'));
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM file_versions'));
    assert_eq(0, (int) db_val('SELECT ref_count FROM blobs'));
    assert_eq(0, (int) db_val('SELECT used_bytes FROM users WHERE id = ?', [$u]));
    $ch = changes_since($u, 0);
    $ops = array_map(fn($c) => $c['op'], $ch['changes']);
    assert_eq(['create', 'rename', 'trash', 'delete', 'delete'], $ops);
    assert_eq(null, $ch['changes'][4]['node']);
    assert_eq(false, $ch['more']);
    assert_eq(0, count(changes_since($u, $ch['cursor'])['changes']));
    $f; // dosyanın create kaydı mk_file ile yazılmaz (doğrudan SQL)
});

dbtest('düğüm: yıldız ve çöpü boşalt', function () {
    $u = mk_user();
    $a = folder_create($u, null, 'A');
    assert_eq(true, node_set_starred($u, $a['id'], true)['is_starred'] === 1 || node_json(node_get($u, $a['id']))['is_starred'] === true);
    node_trash($u, $a['id']);
    assert_eq(1, trash_empty($u));
    assert_eq(0, count(trash_list($u)));
});
