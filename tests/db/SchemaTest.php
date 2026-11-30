<?php
declare(strict_types=1);

dbtest('şema: tüm tablolar kurulu ve sürüm yazılı', function () {
    $tables = db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['users', 'api_tokens', 'blobs', 'nodes', 'file_versions', 'changes', 'shares', 'jobs', 'uploads', 'site_settings', 'rate_limits', 'audit_log'] as $t) {
        assert_true(in_array($t, $tables, true), "tablo yok: $t");
    }
    assert_eq((string) SCHEMA_VERSION, site_setting('schema_version'));
});

dbtest('şema: aynı klasörde çöpte olmayan iki düğüm aynı ad anahtarını alamaz', function () {
    $ins = fn(string $id, ?string $trashed) => db_exec(
        "INSERT INTO nodes (id, user_id, parent_id, kind, name, name_key, trashed_at, created_at, updated_at) VALUES (?, 1, NULL, 'folder', 'A', 'a', ?, ?, ?)",
        [$id, $trashed, now_utc(), now_utc()]
    );
    $ins(uuid4(), null);
    assert_throws(PDOException::class, fn() => $ins(uuid4(), null));
    $ins(uuid4(), now_utc()); // çöpteki aynı ad serbest
    $ins(uuid4(), now_utc());
    assert_eq(3, (int) db_val('SELECT COUNT(*) FROM nodes'));
});

dbtest('şema 2: Drive tabloları ve sütunları kurulu', function () {
    assert_true(SCHEMA_VERSION >= 2);
    $tables = db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['node_members', 'node_comments', 'node_activity', 'node_stars'] as $t) {
        assert_true(in_array($t, $tables, true), "tablo yok: $t");
    }
    $cols = db()->query('SHOW COLUMNS FROM nodes')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['color', 'description', 'shortcut_target_id', 'created_by'] as $c) {
        assert_true(in_array($c, $cols, true), "nodes sütunu yok: $c");
    }
    $kind = db_row("SHOW COLUMNS FROM nodes LIKE 'kind'")['Type'];
    assert_true(str_contains($kind, 'shortcut'), 'kind shortcut içermeli');
    assert_true(in_array('created_by', db()->query('SHOW COLUMNS FROM shares')->fetchAll(PDO::FETCH_COLUMN), true));
});

dbtest('şema 2: 002 migrasyonu güncel şemada tekrar çalıştırılabilir', function () {
    site_setting_set('schema_version', '1');
    site_setting_cache_clear();
    assert_eq(SCHEMA_VERSION, migrations_run());
    site_setting_cache_clear();
    assert_eq((string) SCHEMA_VERSION, site_setting('schema_version'));
});

dbtest('şema 2: migrasyon etkinlik geçmişini değişiklik akışından doldurur', function () {
    $u = mk_user();
    $a = folder_create($u, null, 'A');
    node_rename($u, $a['id'], 'B', null);
    db_exec('INSERT INTO changes (user_id, node_id, op, at) VALUES (?, ?, ?, ?)', [$u, uuid4(), 'delete', now_utc()]);
    db_exec('DELETE FROM node_activity');
    site_setting_set('schema_version', '1');
    site_setting_cache_clear();
    migrations_run();
    $rows = db_all('SELECT node_id, user_id, action FROM node_activity ORDER BY id');
    assert_eq([[$a['id'], $u, 'create'], [$a['id'], $u, 'rename']], array_map(fn($r) => [$r['node_id'], (int) $r['user_id'], $r['action']], $rows));
});
