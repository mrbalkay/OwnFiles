<?php
declare(strict_types=1);

test('önizleme: tür tablosu', function () {
    assert_eq('office', preview_kind(mime_for('a.docx'), 'a.docx'));
    assert_eq('office', preview_kind(mime_for('a.xlsx'), 'a.xlsx'));
    assert_eq('office', preview_kind(mime_for('a.pptx'), 'a.pptx'));
    assert_eq('office', preview_kind(mime_for('a.odt'), 'a.odt'));
    assert_eq('text', preview_kind(mime_for('a.md'), 'a.md'));
    assert_eq('text', preview_kind(mime_for('a.csv'), 'a.csv'));
    assert_eq('text', preview_kind(mime_for('a.json'), 'a.json'));
    assert_eq('image', preview_kind(mime_for('IMG.HEIC'), 'IMG.HEIC'));
    assert_eq('video', preview_kind(mime_for('a.mov'), 'a.mov'));
    assert_eq('pdf', preview_kind('application/pdf', 'a.pdf'));
    assert_eq(null, preview_kind(mime_for('a.zip'), 'a.zip'));
    assert_eq(null, preview_kind(mime_for('a.svg'), 'a.svg'), 'SVG küçük resmi üretilmez');
});

dbtest('önizleme: araç yoksa iş atlanır, önizleme yok', function () {
    $u = mk_user();
    tools_override(['vipsthumbnail' => null, 'ffmpeg' => null, 'pdftoppm' => null, 'soffice' => null, 'gd' => false]);
    $n = put($u, null, 'a.pdf', "%PDF-1.4 bozuk")['node'];
    $job = db_row("SELECT * FROM jobs WHERE type = 'preview'");
    assert_true($job !== null, 'iş kuyruğa kondu');
    assert_eq('skipped', job_preview(json_decode($job['payload'], true)));
    assert_eq(false, node_json(node_get($u, $n['id']))['has_preview']);
});

dbtest('önizleme: PNG için küçük resim üretilir (vips veya GD)', function () {
    $u = mk_user();
    $im = imagecreatetruecolor(800, 600);
    imagefill($im, 0, 0, imagecolorallocate($im, 200, 100, 50));
    ob_start();
    imagepng($im);
    $png = (string) ob_get_clean();
    $n = put($u, null, 'resim.png', $png)['node'];
    $job = db_row("SELECT * FROM jobs WHERE type = 'preview'");
    assert_eq('done', job_preview(json_decode($job['payload'], true)));
    $thumb = derived_find(hash('sha256', $png), 'thumb');
    assert_true($thumb !== null && filesize($thumb) > 0);
    [$w, $h] = getimagesize($thumb);
    assert_true(max($w, $h) <= 360, "boyut {$w}×{$h}");
    assert_eq(true, node_json(node_get($u, $n['id']))['has_preview']);
    // aynı içerik ikinci kez kuyruğa konmaz
    db_exec('DELETE FROM jobs');
    put($u, null, 'resim2.png', $png);
    assert_eq(0, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type = 'preview'"));
});

dbtest('önizleme: Office belgesi PDF\'e çevrilir (soffice varsa)', function () {
    if (tools_detect(true)['soffice'] === null || tools_detect()['pdftoppm'] === null) {
        skip('soffice/pdftoppm yok');
    }
    $u = mk_user();
    $d = temp_dir();
    file_put_contents("$d/a.txt", "Merhaba OwnFiles");
    // Minimal ODT yerine soffice'in açabildiği düz metin RTF kullanılır
    $rtf = "{\\rtf1\\ansi Merhaba OwnFiles\\par}";
    putenv('OF_OFFICE_SANDBOX_OK=1');
    $n = put($u, null, 'belge.rtf', $rtf)['node'];
    $job = db_row("SELECT * FROM jobs WHERE type = 'office'");
    assert_eq('done', job_preview(json_decode($job['payload'], true)));
    $pdf = derived_find(hash('sha256', $rtf), 'pdf');
    assert_true($pdf !== null && str_starts_with((string) file_get_contents($pdf, false, null, 0, 5), '%PDF'));
    assert_true(derived_find(hash('sha256', $rtf), 'thumb') !== null);
    putenv('OF_OFFICE_SANDBOX_OK');
});

dbtest('önizleme: ağsız olmayan süreçte Office dönüşümü çalışmaz (geri dönüş yok)', function () {
    if (tools_detect(true)['soffice'] === null) {
        skip('soffice yok');
    }
    $u = mk_user();
    $rtf = "{\\rtf1\\ansi ağ testi\\par}";
    put($u, null, 'b.rtf', $rtf);
    $job = db_row("SELECT * FROM jobs WHERE type = 'office'");
    assert_eq('skipped', job_preview(json_decode($job['payload'], true)));
    assert_eq(null, derived_find(hash('sha256', $rtf), 'pdf'));
});
