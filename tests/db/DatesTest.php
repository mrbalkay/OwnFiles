<?php
declare(strict_types=1);

/* ---------------------------------------------------------------- örnek dosya üreticileri (gerçek biçimler) */

/** Exif IFD'li TIFF baytları: DateTimeOriginal (+ isteğe bağlı OffsetTimeOriginal). $le: II (Intel) / MM (Motorola). */
function sample_tiff_exif(string $dto, ?string $offset = null, bool $le = true): string
{
    $p16 = fn(int $v) => pack($le ? 'v' : 'n', $v);
    $p32 = fn(int $v) => pack($le ? 'V' : 'N', $v);
    $entries = [[0x9003, $dto . "\0"]];
    if ($offset !== null) {
        $entries[] = [0x9011, $offset . "\0"];
    }
    // IFD0 (8): 1 kayıt → Exif IFD; Exif IFD (26) ardından değerler
    $exifOff = 8 + 2 + 12 + 4;
    $dataOff = $exifOff + 2 + 12 * count($entries) + 4;
    $t = ($le ? 'II' : 'MM') . $p16(42) . $p32(8);
    $t .= $p16(1) . $p16(0x8769) . $p16(4) . $p32(1) . $p32($exifOff) . $p32(0);
    $t .= $p16(count($entries));
    $data = '';
    foreach ($entries as [$tag, $val]) {
        $len = strlen($val);
        if ($len <= 4) {
            $t .= $p16($tag) . $p16(2) . $p32($len) . str_pad($val, 4, "\0");
        } else {
            $t .= $p16($tag) . $p16(2) . $p32($len) . $p32($dataOff + strlen($data));
            $data .= $val;
        }
    }
    return $t . $p32(0) . $data;
}

/** GD ile JPEG + APP1 Exif bölümü. */
function sample_jpeg_exif(string $dto, ?string $offset = null): string
{
    $im = imagecreatetruecolor(64, 48);
    imagefill($im, 0, 0, imagecolorallocate($im, 30, 120, 200));
    ob_start();
    imagejpeg($im, null, 80);
    $jpg = (string) ob_get_clean();
    $app1 = "Exif\0\0" . sample_tiff_exif($dto, $offset);
    return substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpg, 2);
}

/** HEIC benzeri ISO-BMFF dosya: ftyp heic + Exif öğesi (Apple düzeni: 4 bayt ofset + "Exif\0\0" + MM TIFF). */
function sample_heic_exif(string $dto, string $offset): string
{
    $ftyp = pack('N', 24) . 'ftypheic' . pack('N', 0) . 'mif1heic';
    $exif = pack('N', 6) . "Exif\0\0" . sample_tiff_exif($dto, $offset, false);
    $mdat = pack('N', 8 + strlen($exif) + 64) . 'mdat' . str_repeat("\0", 64) . $exif;
    return $ftyp . $mdat;
}

/** ffmpeg ile creation_time etiketli MP4 (varsayılan: moov sonda). */
function sample_mp4(string $creation, string $vcodec = 'libx264', string $size = '320x240', float $sec = 1.0, array $extra = []): string
{
    $t = tools_detect(true);
    if (!$t['ffmpeg'] || !$t['ffprobe']) {
        skip('ffmpeg/ffprobe yok');
    }
    $out = temp_dir('ofmp4') . '/v.mp4';
    $argv = array_merge([$t['ffmpeg'], '-v', 'error', '-y', '-f', 'lavfi', '-i', "testsrc=size=$size:rate=25", '-f', 'lavfi', '-i', 'sine=frequency=440',
        '-t', (string) $sec, '-c:v', $vcodec, '-pix_fmt', 'yuv420p', '-c:a', 'aac'], $extra);
    if ($creation !== '') {
        $argv = array_merge($argv, ['-metadata', 'creation_time=' . $creation]);
    }
    $argv[] = $out;
    $r = tool_run($argv, 180);
    if ($r['code'] !== 0) {
        skip('ffmpeg örnek video üretemedi: ' . mb_substr($r['err'], 0, 200));
    }
    return (string) file_get_contents($out);
}

/** En küçük geçerli PDF (Info sözlüğünde CreationDate). */
function sample_pdf(string $creation): string
{
    $objs = [
        "<< /Type /Catalog /Pages 2 0 R >>",
        "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >>",
        "<< /Producer (OwnFiles test) /CreationDate ($creation) >>",
    ];
    $pdf = "%PDF-1.4\n";
    $offs = [];
    foreach ($objs as $i => $o) {
        $offs[] = strlen($pdf);
        $pdf .= ($i + 1) . " 0 obj\n$o\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    foreach ($offs as $o) {
        $pdf .= sprintf("%010d 00000 n \n", $o);
    }
    return $pdf . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R /Info 4 0 R >>\nstartxref\n$xref\n%%EOF\n";
}

/** DOCX (zip) + docProps/core.xml dcterms:created. */
function sample_docx(string $created): string
{
    if (!class_exists('ZipArchive')) {
        skip('ZipArchive yok');
    }
    $p = temp_dir('ofdocx') . '/a.docx';
    $z = new ZipArchive();
    $z->open($p, ZipArchive::CREATE);
    $z->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $z->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>');
    $z->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
        . ' xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
        . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $created . '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">2024-01-01T00:00:00Z</dcterms:modified></cp:coreProperties>');
    $z->close();
    return (string) file_get_contents($p);
}

function run_meta_jobs(): int
{
    $n = 0;
    foreach (db_all("SELECT * FROM jobs WHERE type = 'meta' AND status = 'queued' ORDER BY id") as $j) {
        db_exec("UPDATE jobs SET status = 'done' WHERE id = ?", [$j['id']]);
        job_meta(json_decode($j['payload'], true));
        $n++;
    }
    return $n;
}

function node_date_of(int $u, string $id): array
{
    $j = node_json(node_get($u, $id));
    return [$j['date'], $j['date_source']];
}

/* ---------------------------------------------------------------- birim */

test('tarih: dosya adı kalıpları (yerel saat Europe/Istanbul → UTC)', function () {
    assert_eq('2022-03-08 15:48:25', cdate_from_filename('FILE220308-184825-024315.MP4'), 'araç kamerası');
    assert_eq('2022-03-08 15:48:25', cdate_from_filename('IMG_20220308_184825.jpg'));
    assert_eq('2022-03-08 15:48:25', cdate_from_filename('PXL_20220308_184825123.mp4'));
    assert_eq('2022-03-08 15:48:25', cdate_from_filename('2022-03-08 18.48.25.jpg'), 'Dropbox kamera yüklemesi');
    assert_eq('2022-03-08 15:48:25', cdate_from_filename('Screenshot_2022-03-08-18-48-25.png'));
    assert_eq('2022-03-08 09:00:00', cdate_from_filename('VID-20220308-WA0001.mp4'), 'yalnız tarih → yerel öğlen');
    assert_eq('2022-03-08 09:00:00', cdate_from_filename('Fatura 2022-03-08.pdf'));
    assert_eq(null, cdate_from_filename('Kira Sözleşmesi.pdf'));
    assert_eq(null, cdate_from_filename('IMG_1234.HEIC'));
    assert_eq(null, cdate_from_filename('rapor-20221399.pdf'), 'geçersiz ay/gün');
    assert_eq(null, cdate_from_filename('1970-01-01.txt'), '1990 öncesi ad tarihi kabul edilmez');
});

test('tarih: EXIF/ISO/PDF dizeleri, ofset ve makul aralık', function () {
    assert_eq('2022-03-08 15:48:25', cdate_from_exif_string('2022:03:08 18:48:25'), 'ofsetsiz → yerel');
    assert_eq('2022-03-08 18:48:25', cdate_from_exif_string('2022:03:08 18:48:25', '+00:00'));
    assert_eq('2022-03-08 23:48:25', cdate_from_exif_string('2022:03:08 18:48:25', '-05:00'));
    assert_eq(null, cdate_from_exif_string('0000:00:00 00:00:00'));
    assert_eq(null, cdate_from_exif_string('1970:01:01 00:00:00', '+00:00'), '1971 öncesi boş sayılır');
    assert_eq(null, cdate_from_exif_string(gmdate('Y', time() + 3 * 365 * 86400) . ':01:01 00:00:00'), 'gelecek');
    assert_eq('2021-07-04 10:20:30', cdate_from_iso('2021-07-04T10:20:30.000000Z'));
    assert_eq('2021-07-04 07:20:30', cdate_from_iso('2021-07-04T10:20:30+0300'), 'QuickTime creationdate');
    assert_eq('2020-01-15 05:30:00', cdate_from_pdf_string("D:20200115083000+03'00'"));
    assert_eq('2020-01-15 08:30:00', cdate_from_pdf_string('D:20200115083000Z'));
    assert_eq('2020-01-15 05:30:00', cdate_from_pdf_string('D:20200115083000'), 'ofsetsiz → yerel');
    assert_eq('2020-01-14 21:00:00', cdate_from_pdf_string('D:20200115'));
});

test('tarih: yerleşik TIFF/EXIF ayrıştırıcı (II ve MM, HEIC içinde)', function () {
    assert_eq('2019-08-10 09:15:00', cdate_from_tiff(sample_tiff_exif('2019:08:10 12:15:00', '+03:00')));
    assert_eq('2019-08-10 12:15:00', cdate_from_tiff(sample_tiff_exif('2019:08:10 12:15:00', '+00:00', false)));
    assert_eq(null, cdate_from_tiff('bozuk veri'));
    $p = temp_dir('ofheic') . '/a.heic';
    file_put_contents($p, sample_heic_exif('2018:12:31 23:30:00', '+01:00'));
    assert_eq('2018-12-31 22:30:00', cdate_scan_exif($p));
});

/* ---------------------------------------------------------------- veritabanı */

dbtest('tarih: JPEG EXIF — yükleme önce yükleme tarihini, meta işinden sonra çekim tarihini gösterir; kopya önbelleği kullanır', function () {
    $u = mk_user();
    $jpg = sample_jpeg_exif('2021:05:20 14:00:00', '+03:00');
    $sha = hash('sha256', $jpg);
    $n = put($u, null, 'foto.jpg', $jpg)['node'];
    assert_eq('upload', $n['date_source']);
    assert_eq($n['created_at'], $n['date']);
    assert_eq(1, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type = 'meta' AND status = 'queued'"));
    assert_eq(1, run_meta_jobs());
    assert_eq(['2021-05-20T11:00:00Z', 'exif'], node_date_of($u, $n['id']));
    assert_eq('exif', db_val('SELECT source FROM content_meta WHERE sha256 = ?', [$sha]));
    // aynı içerik başka adla / kopya: iş konmaz, tarih hemen gelir
    $n2 = put($u, null, 'baska.jpg', $jpg)['node'];
    assert_eq(['2021-05-20T11:00:00Z', 'exif'], [$n2['date'], $n2['date_source']]);
    $c = node_copy($u, $n['id'], null);
    assert_eq(['2021-05-20T11:00:00Z', 'exif'], node_date_of($u, $c['id']));
    assert_eq(0, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type = 'meta' AND status = 'queued'"));
    // EXIF ofsetsiz → yerel saat
    $j2 = sample_jpeg_exif('2021:05:20 14:00:00');
    $n3 = put($u, null, 'ofsetsiz.jpg', $j2)['node'];
    run_meta_jobs();
    assert_eq('2021-05-20T11:00:00Z', node_date_of($u, $n3['id'])[0]);
});

dbtest('tarih: exiftool ve PHP exif yoksa da (yerleşik ayrıştırıcı) HEIC tarihi okunur', function () {
    $u = mk_user();
    tools_override(['exiftool' => null, 'ffprobe' => null]);
    $n = put($u, null, 'IMG_0001.HEIC', sample_heic_exif('2018:12:31 23:30:00', '+01:00'))['node'];
    run_meta_jobs();
    assert_eq(['2018-12-31T22:30:00Z', 'exif'], node_date_of($u, $n['id']));
});

dbtest('tarih: video creation_time (moov sonda MP4), PDF CreationDate, DOCX dcterms:created', function () {
    $u = mk_user();
    $v = put($u, null, 'klip.mp4', sample_mp4('2021-07-04T10:20:30Z'))['node'];
    $p = put($u, null, 'belge.pdf', sample_pdf("D:20200115083000+03'00'"))['node'];
    $d = put($u, null, 'yazi.docx', sample_docx('2019-05-01T09:00:00Z'))['node'];
    tools_override(['pdfinfo' => null]); // dosyadan okuma yolu
    run_meta_jobs();
    tools_override(null);
    assert_eq(['2021-07-04T10:20:30Z', 'video'], node_date_of($u, $v['id']));
    assert_eq(['2020-01-15T05:30:00Z', 'pdf'], node_date_of($u, $p['id']));
    assert_eq(['2019-05-01T09:00:00Z', 'office'], node_date_of($u, $d['id']));
    // pdfinfo varsa o da aynı sonucu verir
    if (tools_detect(true)['pdfinfo']) {
        $f = temp_dir('ofpdf') . '/a.pdf';
        file_put_contents($f, sample_pdf("D:20200115083000+03'00'"));
        assert_eq('2020-01-15 05:30:00', cdate_extract_pdf($f));
    }
});

dbtest('tarih: içerikte tarih yoksa ad → istemci tarihi → yükleme; öncelik sırası', function () {
    $u = mk_user();
    // ad tarihi hemen (iş beklemeden)
    $a = put($u, null, 'FILE220308-184825-024315.txt', 'x')['node'];
    assert_eq(['2022-03-08T15:48:25Z', 'filename'], [$a['date'], $a['date_source']]);
    assert_eq(0, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type = 'meta'"), 'metin dosyası için içerik işi yok');
    // istemci tarihi (uploads API modified_at)
    $r = call('POST', '/v1/uploads', $u, ['filename' => 'not.txt', 'size' => 3, 'modified_at' => '2017-02-03T04:05:06Z']);
    $id = $r['json']['id'];
    upload_chunk($id, $u, 0, fopen('data://text/plain,abc', 'rb'));
    $done = call('POST', "/v1/uploads/$id/complete", $u)['json'];
    assert_eq(['2017-02-03T04:05:06Z', 'client'], [$done['node']['date'], $done['node']['date_source']]);
    // milisaniye (File.lastModified) de kabul edilir; anında yükleme yolunda da işlenir
    $r = call('POST', '/v1/uploads', $u, ['filename' => 'ayni.txt', 'size' => 3, 'sha256' => hash('sha256', 'abc'), 'modified_at' => 1486094706000]);
    assert_eq(null, $r['json']['id']);
    assert_eq(['2017-02-03T04:05:06Z', 'client'], [$r['json']['complete']['node']['date'], $r['json']['complete']['node']['date_source']]);
    assert_eq('422 validation_failed', api_code(fn() => call('POST', '/v1/uploads', $u, ['filename' => 'b.txt', 'size' => 1, 'modified_at' => 'dün'])));
    // gelecek tarih yok sayılır → yükleme tarihi
    $r = call('POST', '/v1/uploads', $u, ['filename' => 'gelecek.txt', 'size' => 3, 'sha256' => hash('sha256', 'abc'), 'modified_at' => '2999-01-01T00:00:00Z']);
    assert_eq('upload', $r['json']['complete']['node']['date_source']);
    // içerik tarihi istemci tarihinden ve addan önce gelir
    $jpg = sample_jpeg_exif('2010:10:10 10:10:10', '+00:00');
    $r = call('POST', '/v1/uploads', $u, ['filename' => 'IMG_20220308_184825.jpg', 'size' => strlen($jpg), 'modified_at' => '2017-02-03T04:05:06Z']);
    $id = $r['json']['id'];
    upload_chunk($id, $u, 0, fopen('data://application/octet-stream;base64,' . base64_encode($jpg), 'rb'));
    $node = call('POST', "/v1/uploads/$id/complete", $u)['json']['node'];
    assert_eq('filename', $node['date_source'], 'iş bitmeden ad tarihi');
    run_meta_jobs();
    assert_eq(['2010-10-10T10:10:10Z', 'exif'], node_date_of($u, $node['id']));
    // yeniden adlandırma ad tarihini günceller
    $n = put($u, null, 'adsiz.txt', 'q')['node'];
    assert_eq('upload', $n['date_source']);
    $ren = node_json(node_rename($u, $n['id'], 'IMG_20200101_120000.txt', null));
    assert_eq(['2020-01-01T09:00:00Z', 'filename'], [$ren['date'], $ren['date_source']]);
});

dbtest('tarih: sort=date dosyanın kendi tarihine göre sıralar; klasörler önce', function () {
    $u = mk_user();
    folder_create($u, null, 'Klasör');
    $new = put($u, null, 'yeni.txt', '1')['node'];
    put($u, null, 'IMG_20150101_100000.txt', '2');
    put($u, null, 'IMG_20180101_100000.txt', '3');
    $names = array_column(call('GET', '/v1/nodes', $u, [], ['sort' => 'date', 'dir' => 'desc'])['json']['nodes'], 'name');
    assert_eq(['Klasör', 'yeni.txt', 'IMG_20180101_100000.txt', 'IMG_20150101_100000.txt'], $names);
    $names = array_column(call('GET', '/v1/nodes', $u, [], ['sort' => 'date', 'dir' => 'asc'])['json']['nodes'], 'name');
    assert_eq(['Klasör', 'IMG_20150101_100000.txt', 'IMG_20180101_100000.txt', 'yeni.txt'], $names);
    // arama: day= dosyanın kendi gününü de bulur
    db_exec("UPDATE users SET timezone = 'Europe/Istanbul' WHERE id = ?", [$u]);
    assert_eq(['IMG_20180101_100000.txt'], array_column(call('GET', '/v1/search', $u, [], ['day' => '2018-01-01'])['json']['nodes'], 'name'));
    assert_true($new['date'] !== null);
});

dbtest('tarih: geri doldurma (backfill) eski dosyaların tarihini hesaplar ve iş koyar; deneme modu değiştirmez', function () {
    $u = mk_user();
    $jpg = sample_jpeg_exif('2012:06:01 08:00:00', '+03:00');
    $a = put($u, null, 'eski.jpg', $jpg)['node'];
    $b = put($u, null, 'IMG_20160505_101010.txt', 't')['node'];
    // şema 5 öncesi gibi: tarih yok, iş yok
    db_exec('UPDATE nodes SET content_date = NULL, content_date_source = NULL');
    db_exec('DELETE FROM jobs');
    assert_eq(null, node_date_of($u, $b['id'])[1]);
    $dry = dates_backfill(true);
    assert_eq(['files' => 2, 'resolved' => 2, 'queued' => 1, 'pending' => 0], $dry);
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM jobs'));
    assert_eq(null, db_val('SELECT content_date_source FROM nodes WHERE id = ?', [$b['id']]));
    $r = dates_backfill();
    assert_eq(['files' => 2, 'resolved' => 2, 'queued' => 1, 'pending' => 0], $r);
    assert_eq('filename', node_date_of($u, $b['id'])[1]);
    run_meta_jobs();
    assert_eq(['2012-06-01T05:00:00Z', 'exif'], node_date_of($u, $a['id']));
    assert_eq(['files' => 2, 'resolved' => 0, 'queued' => 0, 'pending' => 0], dates_backfill());
    // yönetici "önizlemeleri yeniden üret" de tarih işlerini koyar
    db_exec('DELETE FROM content_meta');
    db_exec('DELETE FROM jobs');
    admin_rerender_all();
    assert_eq(1, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type = 'meta'"));
});

dbtest('tarih: blob GC içerik üst verisini siler; şema 5 migrasyonu tekrar çalıştırılabilir', function () {
    $u = mk_user();
    $jpg = sample_jpeg_exif('2012:06:01 08:00:00', '+03:00');
    $sha = hash('sha256', $jpg);
    $n = put($u, null, 'a.jpg', $jpg)['node'];
    run_meta_jobs();
    node_trash($u, $n['id']);
    node_purge($u, $n['id']);
    db_exec('UPDATE blobs SET released_at = ? WHERE sha256 = ?', [gmdate('Y-m-d H:i:s', time() - 25 * 3600), $sha]);
    assert_eq(1, blobs_gc());
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM content_meta'));
    assert_true(SCHEMA_VERSION >= 5);
    $cols = db()->query('SHOW COLUMNS FROM nodes')->fetchAll(PDO::FETCH_COLUMN);
    assert_true(in_array('content_date', $cols, true) && in_array('content_date_source', $cols, true));
    assert_true(in_array('client_modified_at', db()->query('SHOW COLUMNS FROM file_versions')->fetchAll(PDO::FETCH_COLUMN), true));
    site_setting_set('schema_version', '4');
    site_setting_cache_clear();
    assert_eq(SCHEMA_VERSION, migrations_run());
});

dbtest('tarih: işçi/cron şema 5 sonrası geri doldurmayı bir kez kendiliğinden yapar', function () {
    $u = mk_user();
    $b = put($u, null, 'IMG_20160505_101010.txt', 't')['node'];
    db_exec('UPDATE nodes SET content_date = NULL, content_date_source = NULL');
    site_setting_set('maintenance_last', (string) time()); // günlük bakım bugün yapılmış olsun
    maintenance_daily();
    assert_eq('filename', db_val('SELECT content_date_source FROM nodes WHERE id = ?', [$b['id']]));
    db_exec('UPDATE nodes SET content_date = NULL, content_date_source = NULL');
    maintenance_daily();
    assert_eq(null, db_val('SELECT content_date_source FROM nodes WHERE id = ?', [$b['id']]), 'ikinci kez çalışmaz');
});
