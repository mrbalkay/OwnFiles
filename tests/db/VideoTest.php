<?php
declare(strict_types=1);

/** ffmpeg ile küçük deneme klibi üretir (içerik baytları). $vcodec: libx265 | libx264 | mpeg4 */
function video_clip(string $vcodec, string $size = '320x240', string $acodec = 'aac'): string
{
    $t = tools_detect(true);
    if (!$t['ffmpeg'] || !$t['ffprobe']) {
        skip('ffmpeg/ffprobe yok');
    }
    $out = temp_dir('ofvid') . '/clip.mp4';
    $argv = [$t['ffmpeg'], '-v', 'error', '-y', '-f', 'lavfi', '-i', "testsrc=size=$size:rate=10", '-f', 'lavfi', '-i', 'sine=frequency=440', '-t', '1', '-c:v', $vcodec];
    if ($vcodec === 'libx265') {
        $argv = array_merge($argv, ['-x265-params', 'log-level=error', '-tag:v', 'hvc1']);
    }
    $argv = array_merge($argv, ['-pix_fmt', 'yuv420p', '-c:a', $acodec, $out]);
    $r = tool_run($argv, 120);
    if ($r['code'] !== 0 && $vcodec === 'libx265') {
        return video_clip('mpeg4', $size, $acodec); // libx265 yoksa da tarayıcıların oynatamadığı bir kodek
    }
    assert_eq(0, $r['code'], 'klip üretilemedi: ' . $r['err']);
    return (string) file_get_contents($out);
}

function video_run_jobs(string $type): void
{
    foreach (db_all("SELECT * FROM jobs WHERE type = ? AND status = 'queued'", [$type]) as $j) {
        $fn = job_handlers()[$type];
        db_exec("UPDATE jobs SET status = 'done' WHERE id = ?", [$j['id']]);
        $fn(json_decode($j['payload'], true));
    }
}

test('video: tarayıcıda oynatılabilirlik tablosu', function () {
    $p = fn(string $c, string $v, ?string $a, string $pix = 'yuv420p') => ['container' => $c, 'vcodec' => $v, 'acodec' => $a, 'pix_fmt' => $pix];
    assert_eq(true, video_playable($p('mp4', 'h264', 'aac')));
    assert_eq(true, video_playable($p('mp4', 'h264', null)), 'sessiz video');
    assert_eq(true, video_playable($p('mp4', 'h264', 'mp3', 'yuvj420p')));
    assert_eq(false, video_playable($p('mp4', 'hevc', 'aac')), 'HEVC');
    assert_eq(false, video_playable($p('mp4', 'h264', 'pcm_s16le')), 'PCM ses (araç kameraları)');
    assert_eq(false, video_playable($p('mp4', 'h264', 'aac', 'yuv420p10le')), '10 bit H.264');
    assert_eq(false, video_playable($p('mp4', 'mpeg4', 'aac')));
    assert_eq(true, video_playable($p('webm', 'vp9', 'opus')));
    assert_eq(true, video_playable($p('webm', 'av1', 'vorbis')));
    assert_eq(true, video_playable($p('webm', 'vp8', null)));
    assert_eq(false, video_playable($p('webm', 'h264', 'aac')), 'MKV içinde H.264');
    assert_eq(false, video_playable($p('avi', 'h264', 'mp3')));
    assert_eq(false, video_playable($p('mp4', '', null)), 'video akışı yok');
    assert_eq('video/mp4', video_serve_mime(['container' => 'mp4']), 'MOV da MP4 olarak sunulur (Firefox video/quicktime oynatmaz)');
    assert_eq('video/webm', video_serve_mime(['container' => 'webm']));
});

test('video: ffmpeg argümanları kabuksuz, düşük öncelikli, 1920 sınırlı', function () {
    tools_override(['nice' => '/usr/bin/nice']);
    $a = video_transcode_argv('/usr/bin/ffmpeg', '/depo/blobs/ab/x', '/depo/derived/video/ab/x.mp4.tmp');
    tools_override(null);
    assert_eq(['/usr/bin/nice', '-n', '19', '/usr/bin/ffmpeg'], array_slice($a, 0, 4));
    $s = implode(' ', $a);
    foreach (['-c:v libx264', '-preset veryfast', '-crf 23', '-pix_fmt yuv420p', '-c:a aac', '-b:a 128k', '-movflags +faststart', '-i /depo/blobs/ab/x'] as $need) {
        assert_true(str_contains($s, $need), "eksik: $need");
    }
    assert_true(str_contains($s, '1920'), 'ölçek sınırı');
    assert_eq('/depo/derived/video/ab/x.mp4.tmp', end($a));
});

dbtest('video: HEVC → yoklama, 720p akış kopyası işi, 202, kopya sunulur; original istenince web kopyası', function () {
    $u = mk_user();
    $clip = video_clip('libx265');
    $sha = hash('sha256', $clip);
    $n = put($u, null, 'FILE220308-184825-024315.MP4', $clip)['node'];
    assert_eq('video/mp4', $n['mime']);
    video_run_jobs('preview');
    assert_true(derived_find($sha, 'thumb') !== null, 'küçük resim');
    $probe = db_row('SELECT * FROM video_probes WHERE sha256 = ?', [$sha]);
    assert_true($probe !== null, 'yoklama saklandı');
    assert_eq(0, (int) $probe['playable']);
    assert_eq(1, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type = 'proxy' AND status = 'queued'"));
    assert_eq(0, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type IN ('transcode','remux')"), 'tam web kopyası kendiliğinden üretilmez');
    // dönüşüm bitmeden: 202
    $r = call('GET', "/v1/nodes/{$n['id']}/video", $u);
    assert_eq(202, $r['status']);
    assert_eq('transcoding', $r['json']['status']);
    assert_eq(1, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type = 'proxy' AND status IN ('queued','running')"), 'iş ikinci kez konmaz');
    assert_eq('pending', call('GET', "/v1/nodes/{$n['id']}/video/info", $u)['json']['proxy']);
    video_run_jobs('proxy');
    $px = video_proxy_path($sha);
    assert_true(is_file($px) && str_ends_with($px, '/video/' . substr($sha, 0, 2) . '/' . $sha . '-720.mp4'));
    assert_eq([], glob(dirname($px) . '/*.tmp*') ?: [], 'geçici dosya kalmadı');
    $out = video_probe($px);
    assert_eq('h264', $out['vcodec']);
    assert_eq('aac', $out['acodec']);
    assert_eq(true, video_playable($out));
    assert_eq(true, mp4_moov_first($px), 'faststart: moov başta');
    $r = call('GET', "/v1/nodes/{$n['id']}/video", $u);
    assert_eq(200, $r['status']);
    assert_eq($px, $r['file']['path']);
    assert_eq('video/mp4', $r['file']['mime']);
    assert_eq(true, $r['file']['inline']);
    assert_eq('proxy', $r['file']['headers']['X-Video-Variant']);
    // original: oynatılamayan videoda tam çözünürlüklü web kopyası (istenince üretilir)
    $r = call('GET', "/v1/nodes/{$n['id']}/video", $u, [], ['quality' => 'original']);
    assert_eq(202, $r['status']);
    assert_eq(1, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type = 'transcode' AND status = 'queued'"));
    video_run_jobs('transcode');
    $web = derived_find($sha, 'video');
    assert_true($web !== null && str_ends_with($web, '/' . $sha . '.mp4'));
    $r = call('GET', "/v1/nodes/{$n['id']}/video", $u, [], ['quality' => 'original']);
    assert_eq([200, $web, 'web'], [$r['status'], $r['file']['path'], $r['file']['headers']['X-Video-Variant']]);
    assert_eq($px, call('GET', "/v1/nodes/{$n['id']}/video", $u, [], ['quality' => 'auto'])['file']['path'], 'auto hâlâ akış kopyası');
    assert_eq('422 validation_failed', api_code(fn() => call('GET', "/v1/nodes/{$n['id']}/video", $u, [], ['quality' => '4k'])));
    $info = call('GET', "/v1/nodes/{$n['id']}/video/info", $u)['json'];
    assert_eq(['proxy', 'web', 'ready', false], [$info['auto'], $info['original'], $info['proxy'], $info['playable']]);
    // içerik (indirme) hâlâ orijinal
    assert_eq(blob_path($sha), call('GET', "/v1/nodes/{$n['id']}/content", $u)['file']['path']);
    // erişimi olmayan 404
    $other = mk_user('b@test.local');
    assert_eq(404, assert_throws(ApiError::class, fn() => call('GET', "/v1/nodes/{$n['id']}/video", $other))->status);
    assert_eq(404, assert_throws(ApiError::class, fn() => call('GET', "/v1/nodes/{$n['id']}/video/info", $other))->status);
    // yeniden yoklanmaz
    db_exec("UPDATE video_probes SET probed_at = '2000-01-01 00:00:00'");
    video_probe_get($sha);
    assert_eq('2000-01-01 00:00:00', db_val('SELECT probed_at FROM video_probes'));
});

dbtest('video: küçük H.264 (moov sonda) yeniden kodlanmaz; kayıpsız +faststart kopyası sunulur', function () {
    $u = mk_user();
    $clip = video_clip('libx264');
    $sha = hash('sha256', $clip);
    $n = put($u, null, 'klip.mov', $clip)['node'];
    assert_eq(false, mp4_moov_first(blob_path($sha)), 'ffmpeg varsayılanı: moov sonda');
    video_run_jobs('preview');
    assert_eq(1, (int) db_val('SELECT playable FROM video_probes WHERE sha256 = ?', [$sha]));
    assert_eq(0, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type IN ('transcode','proxy')"), '320x240 düşük bit hızı: akış kopyası gereksiz');
    assert_eq(1, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type = 'remux'"));
    // remux bitmeden: orijinal
    $r = call('GET', "/v1/nodes/{$n['id']}/video", $u);
    assert_eq([200, blob_path($sha), 'original'], [$r['status'], $r['file']['path'], $r['file']['headers']['X-Video-Variant']]);
    assert_eq('video/mp4', $r['file']['mime'], 'MOV (H.264) video/mp4 olarak sunulur');
    video_run_jobs('remux');
    $fs = video_faststart_path($sha);
    assert_eq(true, mp4_moov_first($fs));
    $a = video_probe(blob_path($sha));
    $b = video_probe($fs);
    assert_eq([$a['vcodec'], $a['acodec'], $a['width'], $a['height']], [$b['vcodec'], $b['acodec'], $b['width'], $b['height']], 'kayıpsız: akışlar aynı');
    assert_true(abs((float) $a['duration'] - (float) $b['duration']) < 0.1);
    foreach (['auto', 'original'] as $qq) {
        $r = call('GET', "/v1/nodes/{$n['id']}/video", $u, [], ['quality' => $qq]);
        assert_eq([$fs, 'faststart'], [$r['file']['path'], $r['file']['headers']['X-Video-Variant']], $qq);
    }
    $info = call('GET', "/v1/nodes/{$n['id']}/video/info", $u)['json'];
    assert_eq(['faststart', 'faststart', 'not_needed', true, 320, 240], [$info['auto'], $info['original'], $info['proxy'], $info['playable'], $info['width'], $info['height']]);
    assert_eq('skipped', job_transcode(['sha256' => $sha]), 'oynatılabilir videoda dönüştürme işi bir şey yapmaz');
    assert_eq('skipped', job_video_proxy(['sha256' => $sha]), 'küçük videoda akış kopyası üretilmez');
    assert_eq(null, derived_find($sha, 'video'));
    // video olmayan dosya: 404
    $t = put($u, null, 'a.txt', 'metin')['node'];
    assert_eq(404, assert_throws(ApiError::class, fn() => call('GET', "/v1/nodes/{$t['id']}/video", $u))->status);
});

dbtest('video: büyük/yüksek bit hızlı H.264 → 720p akış kopyası (yatay ve dikey) + faststart; auto kopyayı, original faststart\'ı verir', function () {
    $u = mk_user();
    foreach ([['1920x1080', 1280, 720], ['1080x1920', 720, 1280]] as [$size, $ew, $eh]) {
        $clip = sample_mp4('2021-07-04T10:20:30Z', 'libx264', $size, 1.0, ['-b:v', '8M']);
        $sha = hash('sha256', $clip);
        $n = put($u, null, "klip-$size.mp4", $clip)['node'];
        video_run_jobs('preview');
        assert_eq(1, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type = 'proxy' AND payload LIKE ?", ['%' . $sha . '%']), $size);
        assert_eq(1, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type = 'remux' AND payload LIKE ?", ['%' . $sha . '%']), $size);
        assert_eq(blob_path($sha), call('GET', "/v1/nodes/{$n['id']}/video", $u)['file']['path'], 'kopyalar hazır değilken oynatılabilir orijinal (202 değil)');
        video_run_jobs('remux');
        video_run_jobs('proxy');
        $p = video_probe(video_proxy_path($sha));
        assert_eq([$ew, $eh], [(int) $p['width'], (int) $p['height']], $size);
        assert_eq(true, mp4_moov_first(video_proxy_path($sha)));
        assert_true(filesize(video_proxy_path($sha)) < strlen($clip), 'kopya orijinalden küçük');
        assert_eq('proxy', call('GET', "/v1/nodes/{$n['id']}/video", $u)['file']['headers']['X-Video-Variant']);
        assert_eq('faststart', call('GET', "/v1/nodes/{$n['id']}/video", $u, [], ['quality' => 'original'])['file']['headers']['X-Video-Variant']);
    }
});

dbtest('video: yoklanmamış video istekte yoklanır; ffmpeg yoksa 409', function () {
    $u = mk_user();
    $clip = video_clip('libx265');
    $n = put($u, null, 'eski.mp4', $clip)['node'];
    db_exec('DELETE FROM jobs');
    tools_override(['ffmpeg' => null]);
    $r = call('GET', "/v1/nodes/{$n['id']}/video", $u);
    assert_eq(409, $r['status']);
    assert_eq('unsupported', $r['json']['status']);
    assert_eq(1, (int) db_val('SELECT COUNT(*) FROM video_probes'), 'istekte yoklandı ve saklandı');
    assert_eq(0, (int) db_val("SELECT COUNT(*) FROM jobs WHERE type IN ('transcode','proxy')"));
    tools_override(null);
    assert_eq(202, call('GET', "/v1/nodes/{$n['id']}/video", $u)['status']);
});

dbtest('video: büyük video uzun kenarı 1920 olacak şekilde küçültülür', function () {
    $u = mk_user();
    $clip = video_clip('mpeg4', '2501x1001');
    $sha = hash('sha256', $clip);
    put($u, null, 'genis.mp4', $clip);
    assert_eq('done', job_transcode(['sha256' => $sha]));
    $p = video_probe(derived_find($sha, 'video'));
    assert_eq(1920, (int) $p['width']);
    assert_eq(0, ((int) $p['height']) % 2);
    assert_true(abs((int) $p['height'] - 768) <= 2, 'oran korunur: ' . $p['height']);
});

dbtest('video: yönetici yeniden üretimi ve CLI mevcut videoları kuyruğa koyar', function () {
    $u = mk_user();
    $hevc = video_clip('libx265');
    $h264 = video_clip('libx264');
    put($u, null, 'a.mp4', $hevc);
    put($u, null, 'b.mp4', $h264);
    video_run_jobs('preview');
    db_exec('DELETE FROM jobs');
    db_exec('DELETE FROM video_probes');
    $dry = videos_queue_missing(true);
    assert_eq(['videos' => 2, 'queued' => 2, 'pending' => 0, 'playable' => 1, 'ready' => 0, 'unsupported' => 0], $dry, 'HEVC: proxy; H.264: remux');
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM jobs'), 'deneme modunda iş konmaz');
    admin_rerender_all(); // küçük resimler var; akış işleri (+ tarih işleri)
    assert_eq(['proxy', 'remux'], db()->query("SELECT type FROM jobs WHERE type IN ('proxy','remux','transcode') ORDER BY type")->fetchAll(PDO::FETCH_COLUMN));
    $again = videos_queue_missing();
    assert_eq([0, 2], [$again['queued'], $again['pending']], 'zaten kuyrukta');
    video_run_jobs('proxy');
    video_run_jobs('remux');
    assert_eq(2, videos_queue_missing(true)['ready']);
});

dbtest('video: blob GC web kopyasını ve yoklamayı siler', function () {
    $u = mk_user();
    $clip = video_clip('libx265');
    $sha = hash('sha256', $clip);
    $n = put($u, null, 'a.mp4', $clip)['node'];
    video_run_jobs('preview');
    video_run_jobs('proxy');
    assert_eq('done', job_transcode(['sha256' => $sha]));
    assert_true(derived_find($sha, 'video') !== null);
    assert_true(is_file(video_proxy_path($sha)));
    node_trash($u, $n['id']);
    node_purge($u, $n['id']);
    db_exec('UPDATE blobs SET released_at = ? WHERE sha256 = ?', [gmdate('Y-m-d H:i:s', time() - 25 * 3600), $sha]);
    assert_eq(1, blobs_gc());
    assert_true(!is_file(derived_path($sha, 'video', 'mp4')));
    assert_true(!is_file(video_proxy_path($sha)), 'akış kopyası da silinir');
    assert_eq(0, (int) db_val('SELECT COUNT(*) FROM video_probes'));
});

dbtest('video: uzun süren dönüştürme/akış işleri 30 dakikada bayat sayılmaz', function () {
    $old = gmdate('Y-m-d H:i:s', time() - 2400);
    foreach (['transcode', 'proxy', 'remux', 'preview'] as $type) {
        db_exec("INSERT INTO jobs (type, payload, status, priority, run_after, locked_by, locked_at, attempts, created_at, updated_at) VALUES (?, '{}', 'running', 5, ?, 'w', ?, 1, ?, ?)", [$type, $old, $old, $old, $old]);
    }
    job_claim('x', ['noop']);
    assert_eq(['running'], db()->query("SELECT DISTINCT status FROM jobs WHERE type IN ('transcode','proxy','remux')")->fetchAll(PDO::FETCH_COLUMN));
    assert_eq('queued', db_val("SELECT status FROM jobs WHERE type = 'preview'"));
});

dbtest('şema 4: video_probes kurulu; 004 migrasyonu tekrar çalıştırılabilir', function () {
    assert_true(SCHEMA_VERSION >= 4);
    $cols = db()->query('SHOW COLUMNS FROM video_probes')->fetchAll(PDO::FETCH_COLUMN);
    assert_eq(['sha256', 'container', 'vcodec', 'acodec', 'pix_fmt', 'width', 'height', 'duration', 'playable', 'probed_at'], $cols);
    site_setting_set('schema_version', '3');
    site_setting_cache_clear();
    assert_eq(SCHEMA_VERSION, migrations_run());
});

dbtest('video: paylaşım sayfası auto kaliteyi kullanır (akış kopyası, yoksa oynatılabilir orijinal)', function () {
    $u = mk_user();
    $clip = video_clip('libx265');
    $sha = hash('sha256', $clip);
    $n = put($u, null, 'a.mp4', $clip)['node'];
    $row = node_get($u, $n['id']);
    assert_eq('original', share_video_pick($row)['variant'], 'henüz yoklanmamış: orijinal denenir (yoklamaz)');
    video_run_jobs('preview');
    assert_eq(null, share_video_pick($row), 'HEVC: kopya hazır değil');
    video_run_jobs('proxy');
    assert_eq(['proxy', video_proxy_path($sha)], [share_video_pick($row)['variant'], share_video_pick($row)['path']]);
    $h = put($u, null, 'b.mp4', video_clip('libx264'))['node'];
    video_run_jobs('preview');
    assert_eq('original', share_video_pick(node_get($u, $h['id']))['variant']);
});
