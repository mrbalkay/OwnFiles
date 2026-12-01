<?php
declare(strict_types=1);

function search_names(int $u, array $q): array
{
    $names = array_column(call('GET', '/v1/search', $u, [], $q)['json']['nodes'], 'name');
    sort($names);
    return $names;
}

function set_updated(string $id, int $agoSec): void
{
    db_exec('UPDATE nodes SET updated_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - $agoSec), $id]);
}

/** Dosyanın kendi tarihi (tarih filtreleri bunu kullanır). */
function set_content_date(string $id, string $utc): void
{
    db_exec("UPDATE nodes SET content_date = ?, content_date_source = 'exif' WHERE id = ?", [$utc, $id]);
}

dbtest('arama: tür filtreleri', function () {
    $u = mk_user();
    foreach (['a.pdf', 'b.docx', 'n.txt', 'c.xlsx', 'k.csv', 'd.pptx', 'e.jpg', 'f.mp4', 'g.mp3', 'h.zip'] as $n) {
        put($u, null, $n, "içerik $n");
    }
    $dir = folder_create($u, null, 'Klasör');
    shortcut_create($u, $dir['id'], null);
    $expect = [
        'pdf' => ['a.pdf'], 'document' => ['b.docx', 'n.txt'], 'spreadsheet' => ['c.xlsx', 'k.csv'], 'presentation' => ['d.pptx'],
        'image' => ['e.jpg'], 'video' => ['f.mp4'], 'audio' => ['g.mp3'], 'archive' => ['h.zip'], 'folder' => ['Klasör'], 'shortcut' => ['Klasör (2)'],
    ];
    foreach ($expect as $type => $names) {
        assert_eq($names, search_names($u, ['type' => $type]), "tür $type");
    }
    assert_eq(['a.pdf'], search_names($u, ['type' => 'pdf', 'q' => 'a']));
    assert_eq([], search_names($u, ['type' => 'pdf', 'q' => 'zzz']));
    assert_eq([], search_names($u, []), 'filtre ve sorgu yoksa boş');
    assert_eq('422 validation_failed', api_code(fn() => call('GET', '/v1/search', $u, [], ['type' => 'exe'])));
});

dbtest('arama: tarih filtreleri dosyanın kendi tarihini kullanır', function () {
    $u = mk_user();
    db_exec("UPDATE users SET timezone = 'UTC' WHERE id = ?", [$u]);
    $now = put($u, null, 'simdi.txt', '1')['node'];
    $d3 = put($u, null, 'uc-gun.txt', '2')['node'];
    $d20 = put($u, null, 'yirmi-gun.txt', '3')['node'];
    $old = put($u, null, 'gecen-yil.txt', '4')['node'];
    set_content_date($d3['id'], gmdate('Y-m-d H:i:s', time() - 3 * 86400));
    set_content_date($d20['id'], gmdate('Y-m-d H:i:s', time() - 20 * 86400));
    $ly = (int) gmdate('Y') - 1;
    set_content_date($old['id'], "$ly-06-15 12:00:00");
    set_updated($old['id'], 0); // yeni kopyalanmış ama eski tarihli dosya: tarih filtresi updated_at'e bakmaz
    assert_eq(['simdi.txt'], search_names($u, ['modified' => 'today']));
    assert_eq(['simdi.txt', 'uc-gun.txt'], search_names($u, ['modified' => '7d']));
    assert_eq(['simdi.txt', 'uc-gun.txt', 'yirmi-gun.txt'], search_names($u, ['modified' => '30d']));
    assert_eq(['gecen-yil.txt'], search_names($u, ['modified' => 'last_year']));
    assert_true(!in_array('gecen-yil.txt', search_names($u, ['modified' => 'this_year']), true));
    assert_eq(['gecen-yil.txt'], search_names($u, ['after' => "$ly-06-01", 'before' => "$ly-06-15"]), 'before günü dahil');
    assert_eq([], search_names($u, ['after' => "$ly-06-16", 'before' => "$ly-06-30"]));
    assert_eq('422 validation_failed', api_code(fn() => call('GET', '/v1/search', $u, [], ['modified' => 'dün'])));
    assert_eq('422 validation_failed', api_code(fn() => call('GET', '/v1/search', $u, [], ['after' => 'bozuk'])));
});

dbtest('arama: sahip, yıldızlı, klasör içinde; paylaşılanlar dahil, yabancı göremez', function () {
    [$a, $b, $c, $f] = share_fixture();
    $sub = folder_create($a, $f['id'], 'Alt');
    put($a, $sub['id'], 'rapor-a.txt', 'a');
    put($a, null, 'rapor-gizli.txt', 'g');
    put($b, null, 'rapor-b.txt', 'b');
    add_member($a, $f['id'], 'b@test.local', 'viewer');
    assert_eq(['rapor-a.txt', 'rapor-b.txt'], search_names($b, ['q' => 'rapor']), 'kendi + paylaşılan');
    assert_eq(['rapor-b.txt'], search_names($b, ['q' => 'rapor', 'owner' => 'me']));
    assert_eq(['rapor-a.txt'], search_names($b, ['q' => 'rapor', 'owner' => 'others']));
    $shared = call('GET', '/v1/search', $b, [], ['q' => 'rapor-a'])['json']['nodes'][0];
    assert_eq(['viewer', $a], [$shared['access'], $shared['owner']['id']]);
    assert_eq([], search_names($c, ['q' => 'rapor']));
    assert_eq(['Alt', 'rapor-a.txt'], search_names($b, ['in' => $f['id']]), 'klasör içinde (alt klasörler dahil), q olmadan');
    assert_eq(['Alt', 'rapor-a.txt'], search_names($a, ['in' => $f['id'], 'q' => '']), 'sahip: klasör içindeki her şey');
    assert_eq('404 not_found', api_code(fn() => call('GET', '/v1/search', $c, [], ['in' => $f['id']])));
    $ra = db_val("SELECT id FROM nodes WHERE name = 'rapor-a.txt'");
    call('PATCH', "/v1/nodes/$ra", $b, ['is_starred' => true]);
    node_set_starred($a, db_val("SELECT id FROM nodes WHERE name = 'rapor-gizli.txt'"), true);
    assert_eq(['rapor-a.txt'], search_names($b, ['starred' => '1']));
    assert_eq(['rapor-gizli.txt'], search_names($a, ['starred' => '1']));
    assert_eq('422 validation_failed', api_code(fn() => call('GET', '/v1/search', $b, [], ['owner' => 'x'])));
    node_trash($a, $sub['id']);
    assert_eq([], search_names($b, ['q' => 'rapor-a']), 'çöptekiler hariç');
});
