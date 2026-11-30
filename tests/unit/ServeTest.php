<?php
declare(strict_types=1);

test('test_serve_range_206', function () {
    assert_eq(['status' => 200, 'start' => 0, 'end' => 999, 'length' => 1000, 'total' => 1000], serve_plan(1000, null));
    assert_eq(['status' => 206, 'start' => 100, 'end' => 199, 'length' => 100, 'total' => 1000], serve_plan(1000, 'bytes=100-199'));
    assert_eq(['status' => 206, 'start' => 900, 'end' => 999, 'length' => 100, 'total' => 1000], serve_plan(1000, 'bytes=-100'));
    assert_eq(['status' => 206, 'start' => 500, 'end' => 999, 'length' => 500, 'total' => 1000], serve_plan(1000, 'bytes=500-'));
    assert_eq(416, serve_plan(1000, 'bytes=2000-3000')['status']);
    assert_eq(200, serve_plan(1000, 'bytes=0-1,5-6')['status'], 'çoklu aralık desteklenmez → tamamı');
    $d = temp_dir();
    file_put_contents("$d/f.bin", str_repeat('0123456789', 100));
    ob_start();
    serve_stream("$d/f.bin", 100, 109);
    assert_eq('0123456789', ob_get_clean());
});

test('sunum: tehlikeli türler her zaman ek olarak iner', function () {
    foreach (['text/html', 'image/svg+xml', 'application/xml', 'application/javascript', 'application/octet-stream', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'] as $mime) {
        $h = serve_headers($mime, 'x', true);
        assert_true(str_starts_with($h['Content-Disposition'], 'attachment'), $mime);
        assert_true(!in_array($h['Content-Type'], ['text/html', 'image/svg+xml'], true), $mime);
    }
});

test('sunum: güvenli türler satır içi; metin text/plain', function () {
    assert_true(str_starts_with(serve_headers('application/pdf', 'a.pdf', true)['Content-Disposition'], 'inline'));
    assert_true(str_starts_with(serve_headers('image/png', 'a.png', true)['Content-Disposition'], 'inline'));
    assert_true(str_starts_with(serve_headers('video/mp4', 'a.mp4', true)['Content-Disposition'], 'inline'));
    assert_true(str_starts_with(serve_headers('application/pdf', 'a.pdf', false)['Content-Disposition'], 'attachment'), 'istenmezse ek');
    $h = serve_headers('text/markdown', 'a.md', true);
    assert_eq('text/plain; charset=utf-8', $h['Content-Type']);
    assert_true(str_starts_with($h['Content-Disposition'], 'inline'));
    assert_eq('text/plain; charset=utf-8', serve_headers('application/json', 'a.json', true)['Content-Type']);
});

test('sunum: her yanıtta nosniff, sandbox CSP, private önbellek, Türkçe ad', function () {
    $h = serve_headers('application/pdf', 'Kira Sözleşmesi.pdf', false);
    assert_eq('nosniff', $h['X-Content-Type-Options']);
    assert_true(str_contains($h['Content-Security-Policy'], 'sandbox'), 'ek olarak inen PDF de sandbox');
    assert_true(!str_contains(serve_headers('application/pdf', 'a.pdf', true)['Content-Security-Policy'], 'sandbox'), 'satır içi PDF görüntüleyici çalışsın');
    assert_true(str_contains(serve_headers('image/png', 'a.png', true)['Content-Security-Policy'], 'sandbox'));
    assert_true(str_contains(serve_headers('text/html', 'a.html', true)['Content-Security-Policy'], 'sandbox'));
    assert_true(str_contains($h['Content-Security-Policy'], "default-src 'none'"));
    assert_true(str_starts_with($h['Cache-Control'], 'private'));
    assert_true(str_contains($h['Content-Disposition'], "filename*=UTF-8''Kira%20S%C3%B6zle%C5%9Fmesi.pdf"));
    assert_true(str_contains($h['Content-Disposition'], 'filename="Kira_S_zle_mesi.pdf"') || str_contains($h['Content-Disposition'], 'filename="Kira Sozlesmesi.pdf"'));
});
