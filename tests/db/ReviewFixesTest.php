<?php
declare(strict_types=1);

/** İkinci bağlantıda kullanıcı satırını kilitler; $fn ana bağlantıda kilit beklerken zaman aşımına uğramalı. */
function assert_waits_for_tree_lock(int $u, callable $fn, string $what): void
{
    $c2 = test_db_second_connection();
    $c2->beginTransaction();
    $c2->query("SELECT id FROM users WHERE id = $u FOR UPDATE")->fetchAll();
    db()->exec('SET SESSION innodb_lock_wait_timeout = 1');
    try {
        $e = assert_throws(PDOException::class, $fn, "$what ağaç kilidini beklemeli");
        assert_true(str_contains($e->getMessage(), 'Lock wait timeout'), $e->getMessage());
    } finally {
        $c2->rollBack();
        db()->exec('SET SESSION innodb_lock_wait_timeout = 50');
        if (db()->inTransaction()) {
            db()->rollBack();
        }
    }
}

dbtest('inceleme: paylaşım parolası sahte IP başlığıyla sınırdan kaçamaz; paylaşım başına toplam sınır', function () {
    $u = mk_user();
    $f = put($u, null, 'a.txt', 'a')['node'];
    $t = basename(share_create($u, $f['id'], ['password' => 'gizli123'])['url']);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.5';
    for ($i = 0; $i < 10; $i++) {
        $_SERVER['HTTP_CF_CONNECTING_IP'] = "198.51.100.$i";
        try { share_resolve($t, 'yanlış'); } catch (ApiError $e) {}
    }
    $_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.99';
    assert_eq('429 rate_limited', api_code(fn() => share_resolve($t, 'gizli123')));
    unset($_SERVER['HTTP_CF_CONNECTING_IP']);
    // Farklı gerçek IP'lerden: paylaşım başına saatte 50
    for ($i = 0; $i < 50; $i++) {
        $_SERVER['REMOTE_ADDR'] = "192.0.2.$i";
        try { share_resolve($t, 'yanlış'); } catch (ApiError $e) {}
    }
    $_SERVER['REMOTE_ADDR'] = '192.0.2.200';
    assert_eq('429 rate_limited', api_code(fn() => share_resolve($t, 'gizli123')));
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
});

dbtest('inceleme: ağaç değişiklikleri kullanıcı başına kilitlenir (eşzamanlı taşıma döngüsü, klasör yükleme yarışı)', function () {
    $u = mk_user();
    $a = folder_create($u, null, 'A');
    $b = folder_create($u, null, 'B');
    assert_waits_for_tree_lock($u, fn() => node_move($u, $a['id'], $b['id'], null), 'taşıma');
    assert_waits_for_tree_lock($u, fn() => folder_ensure_path($u, null, 'Foto/2026'), 'klasör yolu');
    assert_waits_for_tree_lock($u, fn() => node_trash($u, $a['id']), 'çöp');
    assert_waits_for_tree_lock($u, fn() => put($u, $a['id'], 'x.txt', 'x'), 'dosya yazma');
    node_trash($u, $b['id']);
    assert_waits_for_tree_lock($u, fn() => node_purge($u, $b['id']), 'kalıcı silme');
    assert_waits_for_tree_lock($u, fn() => node_restore($u, $b['id']), 'geri yükleme');
});

dbtest('inceleme: 256 seviyeden derin ağaçta da kendi altına taşıma reddedilir', function () {
    $u = mk_user();
    $top = folder_create($u, null, 'Kök');
    $parent = $top['id'];
    $now = now_utc();
    for ($i = 0; $i < 300; $i++) {
        $id = uuid4();
        db_exec("INSERT INTO nodes (id, user_id, parent_id, kind, name, name_key, created_at, updated_at) VALUES (?, ?, ?, 'folder', ?, ?, ?, ?)", [$id, $u, $parent, "d$i", "d$i", $now, $now]);
        $parent = $id;
    }
    $e = assert_throws(ValidationError::class, fn() => node_move($u, $top['id'], $parent, null));
    assert_eq('parent_id', $e->field);
});

dbtest('inceleme: doğrulanmış özetle blob_put dosyayı ikinci kez özetlemez', function () {
    $p = temp_dir('ofsrc') . '/c';
    file_put_contents($p, 'içerik');
    $sha = hash('sha256', 'içerik');
    blob_put($p, $sha, true, true);
    assert_true(is_file(blob_path($sha)));
    $q = temp_dir('ofsrc') . '/d';
    file_put_contents($q, 'başka');
    assert_throws(ValidationError::class, fn() => blob_put($q, $sha, true), 'doğrulanmamış çağrı yine özetler');
});

dbtest('inceleme: Office işleri ayrı türde; genel işçi almaz, ağsız işçi alır', function () {
    $u = mk_user();
    tools_override(['soffice' => '/usr/bin/soffice']);
    put($u, null, 'a.docx', 'PK-docx');
    db_exec("DELETE FROM jobs WHERE type = 'meta'"); // tarih işi (dates.php) genel işçinindir
    $job = db_row('SELECT * FROM jobs ORDER BY id DESC LIMIT 1');
    assert_eq('office', $job['type']);
    assert_eq(null, job_claim('genel', job_types_general()));
    $c = job_claim('ofis', ['office']);
    assert_eq((int) $job['id'], (int) $c['id']);
    assert_true(!in_array('office', job_types_general(), true));
});

dbtest('inceleme: arama NFD ile yazılan adı bulur', function () {
    $u = mk_user();
    put($u, null, 'Gül.txt', 'g');
    $r = api_route('GET', '/v1/search', user_find($u), [], ['q' => "Gu\u{0308}l"]);
    assert_eq(['Gül.txt'], array_column($r['json']['nodes'], 'name'));
});

dbtest('inceleme: GC, başka işlemin kilitlediği blobu silmez', function () {
    $u = mk_user();
    $n = put($u, null, 'a.txt', 'gc-yarış')['node'];
    node_trash($u, $n['id']);
    node_purge($u, $n['id']);
    $sha = hash('sha256', 'gc-yarış');
    db_exec('UPDATE blobs SET released_at = ? WHERE sha256 = ?', [gmdate('Y-m-d H:i:s', time() - 90000), $sha]);
    $c2 = test_db_second_connection();
    $c2->query("SELECT GET_LOCK('" . blob_lock_name($sha) . "', 0)")->fetchAll();
    assert_eq(0, blobs_gc());
    assert_true(is_file(blob_path($sha)));
    $c2->query("SELECT RELEASE_LOCK('" . blob_lock_name($sha) . "')")->fetchAll();
    assert_eq(1, blobs_gc());
});

dbtest('inceleme: askıdaki kullanıcının bağlantıları çalışmaz; paylaşım zip sınırı', function () {
    $u = mk_user();
    $f = folder_create($u, null, 'A');
    $t = basename(share_create($u, $f['id'], [])['url']);
    $s = share_resolve($t, null);
    $_SERVER['REMOTE_ADDR'] = '192.0.2.9';
    for ($i = 0; $i < 5; $i++) {
        assert_true(share_zip_allowed($s), "zip $i");
    }
    assert_eq(false, share_zip_allowed($s));
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    db_exec("UPDATE users SET status = 'suspended' WHERE id = ?", [$u]);
    assert_eq('404 not_found', api_code(fn() => share_resolve($t, null)));
});

dbtest('inceleme: Windows platformu jetonda saklanır', function () {
    $u = mk_user();
    $tok = api_token_issue($u, 'PC', 'windows');
    assert_eq('windows', db_val('SELECT platform FROM api_tokens WHERE token_hash = ?', [hash('sha256', $tok)]));
});
