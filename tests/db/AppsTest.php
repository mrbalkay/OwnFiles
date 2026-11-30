<?php
declare(strict_types=1);

dbtest('arama: day= o yerel günde oluşturulan ya da değiştirilen düğümler', function () {
    $u = mk_user();
    db_exec("UPDATE users SET timezone = 'Europe/Istanbul' WHERE id = ?", [$u]);
    $a = put($u, null, 'olusturulan.txt', '1')['node'];
    $b = put($u, null, 'degisen.txt', '2')['node'];
    $c = put($u, null, 'baska-gun.txt', '3')['node'];
    // Europe/Istanbul UTC+3: 2026-11-20 yerel günü = 2026-11-19 21:00 … 2026-11-20 21:00 UTC
    db_exec('UPDATE nodes SET created_at = ?, updated_at = ? WHERE id = ?', ['2026-11-19 22:00:00', '2026-11-25 10:00:00', $a['id']]);
    db_exec('UPDATE nodes SET created_at = ?, updated_at = ? WHERE id = ?', ['2026-11-01 10:00:00', '2026-11-20 20:59:00', $b['id']]);
    db_exec('UPDATE nodes SET created_at = ?, updated_at = ? WHERE id = ?', ['2026-11-19 20:59:00', '2026-11-20 21:00:00', $c['id']]);
    assert_eq(['degisen.txt', 'olusturulan.txt'], search_names($u, ['day' => '2026-11-20']));
    assert_eq(['degisen.txt'], search_names($u, ['day' => '2026-11-20', 'q' => 'deg']));
    assert_eq('422 validation_failed', api_code(fn() => call('GET', '/v1/search', $u, [], ['day' => '2026-13-01'])));
    assert_eq('422 validation_failed', api_code(fn() => call('GET', '/v1/search', $u, [], ['day' => 'dün'])));
});

dbtest('uygulamalar: varsayılan adresler, yönetici kaydı ve doğrulama', function () {
    $u = mk_user();
    $admin = user_find(user_create('appadmin@test.local', 'parola-12345', 'Yönetici', true));
    db_exec("DELETE FROM site_settings WHERE `key` LIKE 'apps.%'");
    site_setting_cache_clear();
    $apps = apps_list();
    assert_eq(['ownfiles', 'ownmemories', 'owncalendar'], array_column($apps, 'id'));
    assert_eq('https://balkays.taild9431e.ts.net:8444', $apps[0]['url']);
    assert_eq('https://balkays.taild9431e.ts.net', $apps[1]['url']);
    assert_eq('https://owncalendar.balkay.net', $apps[2]['url']);
    assert_eq('OwnMemories', $apps[1]['name']);

    $e = assert_throws(ApiError::class, fn() => apps_save(user_find($u), ['ownfiles_url' => 'https://x.example']));
    assert_eq(403, $e->status);
    $e = assert_throws(ValidationError::class, fn() => apps_save($admin, ['ownmemories_url' => 'javascript:alert(1)']));
    assert_eq('ownmemories_url', $e->field);
    assert_throws(ValidationError::class, fn() => apps_save($admin, ['owncalendar_url' => 'ftp://takvim.example']));

    apps_save($admin, ['ownfiles_url' => '', 'ownmemories_url' => ' https://foto.example/ ', 'owncalendar_url' => 'http://takvim.local:8080']);
    assert_eq('https://foto.example', apps_url('ownmemories'));
    assert_eq('http://takvim.local:8080', apps_url('owncalendar'));
    assert_eq('https://balkays.taild9431e.ts.net:8444', apps_url('ownfiles'), 'boş değer varsayılana döner');
    assert_eq('https://foto.example', site_setting('apps.ownmemories_url'));
});
