<?php
declare(strict_types=1);

/* Profesyonel arayüz incelemesi: klasör tarihi, istemci tarihinin saat dilimi, video işlerinin ayrı işçisi. */

dbtest('pro inceleme: klasörün "date" alanı son değişikliğidir; sort=date klasörleri de buna göre sıralar', function () {
    $u = mk_user();
    $a = folder_create($u, null, 'Eski');
    $b = folder_create($u, null, 'Yeni');
    db_exec('UPDATE nodes SET created_at = ?, updated_at = ? WHERE id = ?', ['2020-01-01 00:00:00', '2026-01-01 00:00:00', $a['id']]);
    db_exec('UPDATE nodes SET created_at = ?, updated_at = ? WHERE id = ?', ['2025-01-01 00:00:00', '2025-01-02 00:00:00', $b['id']]);
    $nodes = call('GET', '/v1/nodes', $u, [], ['sort' => 'date', 'dir' => 'desc'])['json']['nodes'];
    assert_eq(['Eski', 'Yeni'], array_column($nodes, 'name'));
    assert_eq('2026-01-01T00:00:00Z', $nodes[0]['date']);
    assert_eq(null, $nodes[0]['date_source']);
});

dbtest('pro inceleme: ofsetsiz istemci tarihi yerel saat (Europe/Istanbul) sayılır', function () {
    assert_eq('2022-03-08 15:48:25', upload_clean_modified('2022-03-08T18:48:25'));
    assert_eq('2022-03-08 18:48:25', upload_clean_modified('2022-03-08T18:48:25Z'));
    assert_eq('2022-03-08 18:48:25', upload_clean_modified('1646765305000'));
    assert_eq(null, upload_clean_modified('0000-00-00T00:00:00'), 'boş EXIF benzeri değer yok sayılır');
    assert_eq(null, upload_clean_modified(gmdate('Y-m-d\TH:i:s\Z', time() + 5 * 86400)), 'gelecek yok sayılır');
});

dbtest('pro inceleme: video işçisi çalışıyorsa genel işçi uzun video işlerini almaz (önizlemeler beklemez)', function () {
    site_setting_set('video_worker_last_seen', '0');
    $types = job_types_general();
    assert_true(in_array('proxy', $types, true) && in_array('transcode', $types, true), 'video işçisi yokken genel işçi alır');
    site_setting_set('video_worker_last_seen', (string) time());
    $types = job_types_general();
    foreach (['proxy', 'transcode'] as $t) {
        assert_true(!in_array($t, $types, true), "$t genel işçide olmamalı");
    }
    assert_true(in_array('preview', $types, true) && in_array('meta', $types, true));
    assert_true(in_array('remux', $types, true), 'kısa remux genel işçide kalır');
    assert_eq(['proxy', 'transcode'], job_types_video());
    // uzun bir kodlama sürerken (son görülme eskidi) yine video işçisi sayılır
    site_setting_set('video_worker_last_seen', (string) (time() - 3600));
    $id = job_enqueue('proxy', ['sha256' => str_repeat('a', 64)], 8);
    $job = job_claim('video-h-1', job_types_video());
    assert_eq($id, (int) $job['id']);
    assert_true(!in_array('proxy', job_types_general(), true));
    job_complete($id);
    assert_true(in_array('proxy', job_types_general(), true));
    site_setting_set('video_worker_last_seen', '0');
});
