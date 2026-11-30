<?php
declare(strict_types=1);

dbtest('zip: klasör yapısı korunur, başkasının düğümü 404, sınır', function () {
    $u = mk_user();
    $b = folder_create($u, null, 'Belgeler');
    $sub = folder_create($u, $b['id'], 'Boş');
    put($u, $b['id'], 'a.pdf', 'pdf-içerik');
    $x = put($u, null, 'ödev.txt', 'ö')['node'];
    $z = zip_build($u, [$b['id'], $x['id']]);
    $zip = new ZipArchive();
    assert_true($zip->open($z['path']) === true);
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    sort($names);
    assert_eq(['Belgeler/', 'Belgeler/Boş/', 'Belgeler/a.pdf', 'ödev.txt'], $names);
    assert_eq('pdf-içerik', $zip->getFromName('Belgeler/a.pdf'));
    $zip->close();
    assert_eq('Belgeler.zip', zip_build($u, [$b['id']])['name']);
    assert_true(str_starts_with(basename(zip_path_for($u, $z['token'])), 'zip-'));
    $v = mk_user('b@test.local');
    assert_eq('404 not_found', api_code(fn() => zip_build($v, [$b['id']])));
    assert_eq('404 not_found', api_code(fn() => zip_path_for($v, $z['token'])));
    site_setting_set('zip.max_bytes', '5');
    assert_eq('413 zip_too_large', api_code(fn() => zip_build($u, [$b['id']])));
});
