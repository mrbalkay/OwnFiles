<?php
declare(strict_types=1);

/** İçeriği depoya koyar (çağıranın referansı) ve file_put'u çağırır. */
function put(int $u, ?string $parent, string $name, string $content, string $onConflict = 'version', ?string $target = null, ?int $ifVersion = null): array
{
    $sha = hash('sha256', $content);
    $p = temp_dir('ofsrc') . '/c';
    file_put_contents($p, $content);
    quota_check($u, strlen($content));
    blob_put($p, $sha, true);
    return file_put($u, $parent, $name, $sha, strlen($content), 'web', $onConflict, $target, $ifVersion);
}

dbtest('dosya: oluştur, aynı ada farklı içerik yeni sürüm, aynı içerik değişmez', function () {
    $u = mk_user();
    $r1 = put($u, null, 'not.txt', 'bir');
    assert_eq('created', $r1['status']);
    assert_eq('text/plain', $r1['node']['mime']);
    $r2 = put($u, null, 'NOT.txt', 'ikiii');
    assert_eq('versioned', $r2['status']);
    assert_eq($r1['node']['id'], $r2['node']['id']);
    assert_eq(5, $r2['node']['size']);
    assert_eq(2, count(file_versions($u, $r1['node']['id'])));
    assert_eq(8, (int) db_val('SELECT used_bytes FROM users WHERE id = ?', [$u]), 'kota iki sürümü sayar');
    $r3 = put($u, null, 'not.txt', 'ikiii');
    assert_eq('unchanged', $r3['status']);
    assert_eq(2, count(file_versions($u, $r1['node']['id'])));
    assert_eq(1, (int) db_val('SELECT ref_count FROM blobs WHERE sha256 = ?', [hash('sha256', 'ikiii')]), 'değişmeyende referans bırakıldı');
    assert_eq(8, (int) db_val('SELECT used_bytes FROM users WHERE id = ?', [$u]));
});

dbtest('dosya: ikisini de tut, başarısız ol, klasörle çakışma', function () {
    $u = mk_user();
    put($u, null, 'rapor.pdf', 'a');
    assert_eq('rapor (2).pdf', put($u, null, 'rapor.pdf', 'b', 'keep_both')['node']['name']);
    assert_eq('rapor (3).pdf', put($u, null, 'rapor.pdf', 'c', 'keep_both')['node']['name']);
    assert_eq('renamed', put($u, null, 'rapor.pdf', 'd', 'keep_both')['status']);
    assert_eq('409 name_exists', api_code(fn() => put($u, null, 'rapor.pdf', 'e', 'fail')));
    folder_create($u, null, 'Klasör');
    assert_eq('409 name_exists', api_code(fn() => put($u, null, 'klasör', 'f')));
    assert_eq(0, (int) db_val('SELECT ref_count FROM blobs WHERE sha256 = ?', [hash('sha256', 'e')]), 'başarısızda referans bırakıldı');
});

dbtest('dosya: eski sürüm numarasıyla yazılınca çakışan kopya oluşur', function () {
    $u = mk_user();
    $n = put($u, null, 'butce.xlsx', 'v1')['node'];
    put($u, null, 'butce.xlsx', 'v2', 'version', $n['id'], $n['version']);
    $r = put($u, null, 'butce.xlsx', 'v3', 'version', $n['id'], $n['version']);
    assert_eq('conflict_copy', $r['status']);
    assert_true(str_starts_with($r['node']['name'], 'butce (çakışan kopya '), $r['node']['name']);
    assert_true(str_ends_with($r['node']['name'], ').xlsx'));
});

dbtest('dosya: sürüm geri yükleme yeni sürüm oluşturur', function () {
    $u = mk_user();
    $n = put($u, null, 'a.txt', 'eski')['node'];
    put($u, null, 'a.txt', 'yeni');
    $vers = file_versions($u, $n['id']);
    assert_eq(true, $vers[0]['is_current']);
    $old = end($vers);
    $r = version_restore($u, $n['id'], $old['id']);
    assert_eq(3, count(file_versions($u, $n['id'])));
    assert_eq(4, $r['size']);
    assert_eq('404 not_found', api_code(fn() => version_restore($u, $n['id'], 999999)));
});

dbtest('dosya: sürüm budama (30 gün + son 10)', function () {
    $u = mk_user();
    $n = put($u, null, 'log.txt', 'v0')['node'];
    for ($i = 1; $i <= 12; $i++) {
        put($u, null, 'log.txt', "v$i");
    }
    // 13 sürüm: en eski 11'i 31 gün önceye, son 2'si 5 gün önceye
    $ids = array_column(db_all('SELECT id FROM file_versions WHERE node_id = ? ORDER BY id', [$n['id']]), 'id');
    foreach ($ids as $k => $id) {
        db_exec('UPDATE file_versions SET created_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - ($k < 11 ? 31 : 5) * 86400 + $k), $id]);
    }
    $removed = versions_prune($u);
    assert_eq(3, $removed);
    $left = array_column(db_all('SELECT id FROM file_versions WHERE node_id = ? ORDER BY id', [$n['id']]), 'id');
    assert_eq(array_slice($ids, 3), $left, 'en yeni 10 kaldı');
    assert_eq(0, (int) db_val('SELECT ref_count FROM blobs WHERE sha256 = ?', [hash('sha256', 'v0')]));
});

dbtest('dosya: paylaşılan içerik — biri kalıcı silinince diğerinin blobu kalır', function () {
    $u = mk_user();
    $a = put($u, null, 'a.txt', 'ortak')['node'];
    put($u, null, 'b.txt', 'ortak');
    node_trash($u, $a['id']);
    node_purge($u, $a['id']);
    $sha = hash('sha256', 'ortak');
    assert_eq(1, (int) db_val('SELECT ref_count FROM blobs WHERE sha256 = ?', [$sha]));
    assert_true(is_file(blob_path($sha)));
});

test('dosya: mime tablosu', function () {
    assert_eq('application/pdf', mime_for('x.PDF'));
    assert_eq('application/vnd.openxmlformats-officedocument.wordprocessingml.document', mime_for('a.docx'));
    assert_eq('image/heic', mime_for('IMG_1.HEIC'));
    assert_eq('text/markdown', mime_for('README.md'));
    assert_eq('application/octet-stream', mime_for('bilinmez.xyz'));
    assert_eq('image/png', mime_for('bilinmez', 'image/png'));
});
