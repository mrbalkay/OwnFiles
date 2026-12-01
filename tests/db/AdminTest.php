<?php
declare(strict_types=1);

dbtest('yönetim: yönetici olmayan 403, kullanıcı oluşturma ve kota', function () {
    $u = mk_user();
    $admin = user_find(user_create('admin@test.local', 'parola-12345', 'Yönetici', true));
    $e = assert_throws(ApiError::class, fn() => admin_create_user(user_find($u), ['email' => 'x@test.local', 'password' => 'parola-12345', 'name' => 'X']));
    assert_eq(403, $e->status);
    $id = admin_create_user($admin, ['email' => 'es@test.local', 'password' => 'parola-12345', 'name' => 'Eş', 'quota_gb' => '1,5']);
    assert_eq((int) round(1.5 * 1024 ** 3), (int) user_find($id)['quota_bytes']);
    admin_update_user($admin, $id, ['status' => 'suspended']);
    assert_eq(null, user_verify_password('es@test.local', 'parola-12345'));
    $ov = admin_overview();
    assert_eq(3, count($ov['users']));
    assert_true(array_key_exists('used_pct', $ov['disk']));
});

dbtest('yönetim: önizlemeleri yeniden üret yalnız eksikler için iş koyar', function () {
    $u = mk_user();
    put($u, null, 'a.pdf', '%PDF-x');
    put($u, null, 'b.txt', 'metin');
    db_exec('DELETE FROM jobs');
    assert_eq(2, admin_rerender_all(), 'PDF küçük resmi + PDF tarihi (meta); metin dosyası için iş yok');
});

function backup_file_with(array $data): string
{
    $f = temp_dir('ofbk') . '/status.json';
    file_put_contents($f, json_encode($data));
    $cfg = config_all();
    $cfg['backup']['status_file'] = $f;
    config_all($cfg);
    return $f;
}

dbtest('yedek durumu: renkler ve OwnFiles dahil mi', function () {
    $now = time();
    $cfg = config_all();
    $cfg['backup']['status_file'] = '/yok/status.json';
    config_all($cfg);
    assert_eq('unconfigured', backup_status($now)['level']);
    $t = fn(int $hoursAgo, string $st = 'ok') => ['id' => 'a', 'label' => 'NAS', 'enabled' => true, 'last_status' => $st, 'last_success_at' => gmdate('c', $now - $hoursAgo * 3600)];
    backup_file_with(['apps' => ['ownmemories', 'ownfiles'], 'targets' => [$t(5)]]);
    assert_eq(['ok', true], [backup_status($now)['level'], backup_status($now)['included']]);
    backup_file_with(['apps' => ['ownmemories', 'ownfiles'], 'targets' => [$t(36)]]);
    assert_eq('warn', backup_status($now)['level']);
    backup_file_with(['apps' => ['ownmemories', 'ownfiles'], 'targets' => [$t(50)]]);
    assert_eq('error', backup_status($now)['level']);
    backup_file_with(['apps' => ['ownmemories', 'ownfiles'], 'targets' => [$t(5), $t(80, 'failed')]]);
    assert_eq(['warn', 'target_failed'], [backup_status($now)['level'], backup_status($now)['reason']]);
    backup_file_with(['targets' => [$t(5)]]);
    assert_eq(['warn', 'not_included', false], [backup_status($now)['level'], backup_status($now)['reason'], backup_status($now)['included']]);
});
