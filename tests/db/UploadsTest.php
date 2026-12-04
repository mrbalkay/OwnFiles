<?php
declare(strict_types=1);

function mem_stream(string $s)
{
    $h = fopen('php://memory', 'w+b');
    fwrite($h, $s);
    rewind($h);
    return $h;
}

dbtest('yükleme: parçalı, devam, tamamla', function () {
    $u = mk_user();
    $s = upload_start($u, ['filename' => 'a.txt', 'size' => 10, 'sha256' => hash('sha256', '0123456789')], 'web');
    assert_eq(52428800, $s['chunk_size']);
    assert_eq(4, upload_chunk($s['id'], $u, 0, mem_stream('0123')));
    $e = assert_throws(ApiError::class, fn() => upload_chunk($s['id'], $u, 0, mem_stream('xx')));
    assert_eq('offset_mismatch', $e->errorCode);
    assert_eq(4, $e->extra['received']);
    assert_eq('409 incomplete', api_code(fn() => upload_complete($s['id'], $u)));
    assert_eq(4, upload_received($s['id'], $u));
    upload_chunk($s['id'], $u, 4, mem_stream('456789'));
    $r = upload_complete($s['id'], $u);
    assert_eq('created', $r['status']);
    assert_eq(10, $r['node']['size']);
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM uploads'));
    assert_eq('0123456789', file_get_contents(blob_path(hash('sha256', '0123456789'))));
});

dbtest('yükleme: özet tutmazsa 422 ve oturum silinir; başkasının oturumu 404', function () {
    $u = mk_user();
    $v = mk_user('b@test.local');
    $s = upload_start($u, ['filename' => 'a.txt', 'size' => 3, 'sha256' => hash('sha256', 'abc')], 'web');
    assert_eq('404 not_found', api_code(fn() => upload_chunk($s['id'], $v, 0, mem_stream('abd'))));
    upload_chunk($s['id'], $u, 0, mem_stream('abd'));
    assert_eq('422 checksum_mismatch', api_code(fn() => upload_complete($s['id'], $u)));
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM uploads'));
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM nodes'));
});

dbtest('yükleme: göreli yol klasörleri oluşturur; boş dosya', function () {
    $u = mk_user();
    $s = upload_start($u, ['filename' => 'b.txt', 'size' => 0, 'relative_path' => 'Tatil/Belgeler'], 'web');
    $r = upload_complete($s['id'], $u);
    $path = array_column(node_path($u, $r['node']['id']), 'name');
    assert_eq(['Tatil', 'Belgeler', 'b.txt'], $path);
    $e = assert_throws(ValidationError::class, fn() => upload_start($u, ['filename' => 'c.txt', 'size' => 1, 'relative_path' => 'a/b:c'], 'web'));
    assert_eq('relative_path', $e->field);
});

dbtest('yükleme: kendi içeriği varsa anında tamamlanır, başkasının içeriğiyle olmaz', function () {
    $u = mk_user();
    $v = mk_user('b@test.local');
    $sha = hash('sha256', 'gizli içerik');
    $s = upload_start($u, ['filename' => 'g.txt', 'size' => strlen('gizli içerik'), 'sha256' => $sha], 'web');
    upload_chunk($s['id'], $u, 0, mem_stream('gizli içerik'));
    upload_complete($s['id'], $u);
    $again = upload_start($u, ['filename' => 'kopya.txt', 'size' => strlen('gizli içerik'), 'sha256' => $sha], 'web');
    assert_eq(null, $again['id']);
    assert_eq('created', $again['complete']['status']);
    $other = upload_start($v, ['filename' => 'calinti.txt', 'size' => strlen('gizli içerik'), 'sha256' => $sha], 'web');
    assert_true(is_string($other['id']), 'başka kullanıcı içeriği göndermek zorunda');
});

dbtest('yükleme: kota aşımı 413 doğrulaması ve parça sınırı', function () {
    $u = mk_user('a@test.local', 5);
    $e = assert_throws(ValidationError::class, fn() => upload_start($u, ['filename' => 'x.bin', 'size' => 6], 'web'));
    assert_eq('quota_exceeded', $e->getMessage());
    $s = upload_start($u, ['filename' => 'y.bin', 'size' => 2], 'web');
    $e = assert_throws(ValidationError::class, fn() => upload_chunk($s['id'], $u, 0, mem_stream('abc')));
    assert_eq('chunk_too_large', $e->getMessage());
});

dbtest('yükleme geçmişi: tamamlanan, aynı içerik, özet hatası, iptal, süre aşımı', function () {
    $u = mk_user();
    $v = mk_user('b@test.local');
    $s = upload_start($u, ['filename' => 'a.txt', 'size' => 3], 'web');
    upload_chunk($s['id'], $u, 0, mem_stream('abc'));
    $done = upload_complete($s['id'], $u);
    // Aynı içerik (anında yükleme) → duplicate
    $i = upload_start($u, ['filename' => 'a.txt', 'size' => 3, 'sha256' => hash('sha256', 'abc')], 'ios');
    assert_eq(null, $i['id']);
    $bad = upload_start($u, ['filename' => 'b.txt', 'size' => 3, 'sha256' => hash('sha256', 'xyz')], 'web');
    upload_chunk($bad['id'], $u, 0, mem_stream('abd'));
    api_code(fn() => upload_complete($bad['id'], $u));
    $c = upload_start($u, ['filename' => 'c.txt', 'size' => 5, 'relative_path' => 'Klasör'], 'web');
    upload_chunk($c['id'], $u, 0, mem_stream('12'));
    $l = upload_list($u);
    assert_eq(1, count($l));
    assert_eq(2, $l[0]['received']);
    assert_eq('Klasör', $l[0]['relative_path']);
    assert_eq([], upload_list($v));
    assert_eq('404 not_found', api_code(fn() => upload_cancel($c['id'], $v)));
    upload_cancel($c['id'], $u);
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM uploads'));
    $e = upload_start($u, ['filename' => 'e.txt', 'size' => 5], 'web');
    db_exec('UPDATE uploads SET expires_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 5), $e['id']]);
    uploads_cleanup();
    $h = upload_history_list($u, []);
    assert_eq(['expired', 'canceled', 'failed', 'duplicate', 'done'], array_column($h['items'], 'status'));
    assert_eq($done['node']['id'], $h['items'][4]['node_id']);
    assert_eq('ios', $h['items'][3]['source']);
    assert_eq('checksum_mismatch', $h['items'][2]['error']);
    assert_eq('Klasör', $h['items'][1]['relative_path']);
    assert_eq([], upload_history_list($v, [])['items']);
    $f = upload_history_list($u, ['status' => 'done,duplicate']);
    assert_eq(2, count($f['items']));
    $p = upload_history_list($u, ['limit' => 2]);
    assert_eq(2, count($p['items']));
    assert_eq(['failed', 'duplicate'], array_column(upload_history_list($u, ['limit' => 2, 'before' => $p['next']])['items'], 'status'));
    upload_history_report($u, ['filename' => 'x.bin', 'size' => 9, 'status' => 'failed', 'error' => 'quota'], 'web');
    assert_throws(ValidationError::class, fn() => upload_history_report($u, ['filename' => 'x', 'status' => 'done'], 'web'));
    assert_eq('x.bin', upload_history_list($u, [])['items'][0]['filename']);
    assert_eq(6, upload_history_clear($u));
});
