<?php
declare(strict_types=1);

function tmp_file_with(string $content): string
{
    $p = temp_dir('ofsrc') . '/f.bin';
    file_put_contents($p, $content);
    return $p;
}

dbtest('blob: aynı içerik iki kez konunca tek dosya, ref_count 2', function () {
    $sha = hash('sha256', 'merhaba');
    blob_put(tmp_file_with('merhaba'), $sha, false);
    blob_put(tmp_file_with('merhaba'), $sha, true);
    assert_true(is_file(blob_path($sha)));
    assert_eq('merhaba', file_get_contents(blob_path($sha)));
    assert_eq(2, (int) db_val('SELECT ref_count FROM blobs WHERE sha256 = ?', [$sha]));
    assert_eq(7, (int) db_val('SELECT size FROM blobs WHERE sha256 = ?', [$sha]));
    assert_eq(storage_root() . '/blobs/' . substr($sha, 0, 2) . '/' . substr($sha, 2, 2) . '/' . $sha, blob_path($sha));
});

dbtest('blob: özet tutmazsa reddedilir, diskte iz kalmaz', function () {
    $sha = hash('sha256', 'başka');
    $e = assert_throws(ValidationError::class, fn() => blob_put(tmp_file_with('merhaba'), $sha, false));
    assert_eq('checksum_mismatch', $e->getMessage());
    assert_eq('sha256', $e->field);
    assert_true(!is_file(blob_path($sha)));
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM blobs'));
});

dbtest('blob: release sayacı düşürür, dosyayı silmez', function () {
    $sha = hash('sha256', 'x');
    blob_put(tmp_file_with('x'), $sha, false);
    blob_ref($sha);
    blob_release($sha);
    assert_eq(1, (int) db_val('SELECT ref_count FROM blobs WHERE sha256 = ?', [$sha]));
    blob_release($sha);
    assert_eq(0, (int) db_val('SELECT ref_count FROM blobs WHERE sha256 = ?', [$sha]));
    assert_true(db_val('SELECT released_at FROM blobs WHERE sha256 = ?', [$sha]) !== null);
    assert_true(is_file(blob_path($sha)));
});

dbtest('blob: kaybolmuş dosya yeniden konunca geri yazılır', function () {
    $sha = hash('sha256', 'y');
    blob_put(tmp_file_with('y'), $sha, false);
    unlink(blob_path($sha));
    blob_put(tmp_file_with('y'), $sha, false);
    assert_true(is_file(blob_path($sha)));
});
