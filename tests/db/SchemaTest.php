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
