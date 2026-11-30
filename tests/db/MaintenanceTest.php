<?php
declare(strict_types=1);

dbtest('bakım: 30 günü dolan çöp silinir, 29 günlük kalır', function () {
    $u = mk_user();
    $a = put($u, null, 'eski.txt', 'e')['node'];
    $b = put($u, null, 'yeni.txt', 'y')['node'];
    node_trash($u, $a['id']);
    node_trash($u, $b['id']);
    db_exec('UPDATE nodes SET trashed_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 31 * 86400), $a['id']]);
    db_exec('UPDATE nodes SET trashed_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 29 * 86400), $b['id']]);
    assert_eq(1, trash_expire());
    assert_eq([$b['id']], array_column(trash_list($u), 'id'));
});

dbtest('bakım: GC yalnız sayacı sıfır ve 24 saatten eski blobları siler', function () {
    $u = mk_user();
    $a = put($u, null, 'a.txt', 'ortak')['node'];
    put($u, null, 'b.txt', 'ortak');
    $c = put($u, null, 'c.txt', 'tek')['node'];
    foreach ([$a, $c] as $n) {
        node_trash($u, $n['id']);
        node_purge($u, $n['id']);
    }
    $tek = hash('sha256', 'tek');
    assert_eq(0, blobs_gc(), '24 saat dolmadı');
    db_exec('UPDATE blobs SET released_at = ? WHERE sha256 = ?', [gmdate('Y-m-d H:i:s', time() - 25 * 3600), $tek]);
    @mkdir(dirname(derived_path($tek, 'thumb', 'jpg')), 0750, true);
    file_put_contents(derived_path($tek, 'thumb', 'jpg'), 'x');
    assert_eq(1, blobs_gc());
    assert_true(!is_file(blob_path($tek)));
    assert_true(!is_file(derived_path($tek, 'thumb', 'jpg')), 'türev de silindi');
    assert_true(is_file(blob_path(hash('sha256', 'ortak'))));
});

dbtest('bakım: bütünlük denetimi eksik ve bozuk blobları bulur', function () {
    $u = mk_user();
    put($u, null, 'a.txt', 'aaa');
    put($u, null, 'b.txt', 'bbb');
    put($u, null, 'c.txt', 'ccc');
    unlink(blob_path(hash('sha256', 'aaa')));
    file_put_contents(blob_path(hash('sha256', 'bbb')), 'bbX');
    $r = integrity_check(60);
    assert_eq([hash('sha256', 'aaa')], $r['missing']);
    assert_eq([hash('sha256', 'bbb')], $r['hash_mismatch']);
    assert_eq(3, $r['checked']);
    assert_true(db_val('SELECT verified_at FROM blobs WHERE sha256 = ?', [hash('sha256', 'ccc')]) !== null);
    $last = json_decode((string) site_setting('integrity.last'), true);
    assert_eq(1, count($last['missing']));
    assert_eq(false, $last['ok']);
});

dbtest('bakım: dışa aktarma klasör yapısını ve Türkçe adları korur, ikinci çalışmada atlar', function () {
    $u = mk_user();
    $d = folder_create($u, null, 'Belgeler');
    put($u, $d['id'], 'Kira Sözleşmesi.pdf', '%PDF');
    put($u, null, 'ödev.txt', 'ö');
    $tr = put($u, null, 'çöp.txt', 'x')['node'];
    node_trash($u, $tr['id']);
    $to = temp_dir('ofexp');
    $r = export_tree($u, null, $to);
    assert_eq(['copied' => 2, 'skipped' => 0, 'failed' => 0], $r);
    assert_eq('%PDF', file_get_contents("$to/Belgeler/Kira Sözleşmesi.pdf"));
    assert_true(is_file("$to/ödev.txt"));
    assert_true(!is_file("$to/çöp.txt"), 'çöp dışa aktarılmaz');
    assert_eq(['copied' => 0, 'skipped' => 2, 'failed' => 0], export_tree($u, null, $to));
});

dbtest('bakım: günlük çalıştırma hepsini çağırır', function () {
    mk_user();
    maintenance_run();
    assert_true(site_setting('integrity.last') !== null);
});
