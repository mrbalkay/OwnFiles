<?php
declare(strict_types=1);

test('ad: geçersiz adlar reddedilir', function () {
    foreach (['', '.', '..', 'a/b', 'a\\b', 'a:b', 'a*b', 'a?b', 'a"b', 'a<b', 'a>b', 'a|b', "a\x01b", 'ad.', 'ad ', 'CON', 'con.txt', 'LPT9.log', 'nul', str_repeat('a', 256)] as $bad) {
        $e = assert_throws(ValidationError::class, fn() => name_clean($bad), 'kabul edildi: ' . json_encode($bad));
        assert_eq('name', $e->field);
    }
});

test('ad: geçerli adlar NFC olarak döner', function () {
    assert_eq('Ödev.pdf', name_clean('Ödev.pdf'));
    assert_eq('CONSOLE.txt', name_clean('CONSOLE.txt'));
    assert_eq(' baştaki boşluk.txt', name_clean(' baştaki boşluk.txt'));
    assert_eq('Ödev.pdf', name_clean("O\u{0308}dev.pdf"));
    assert_eq(255, strlen(name_clean(str_repeat('a', 255))));
});

test('ad: karşılaştırma anahtarı büyük/küçük harf, NFD/NFC ve Türkçe İ duyarsız', function () {
    assert_eq(name_key('Ödev.pdf'), name_key("o\u{0308}dev.PDF"));
    assert_eq(name_key('İSTANBUL'), name_key('istanbul'));
    assert_eq(name_key('Fatura'), name_key('fatura'));
    assert_true(name_key('a.txt') !== name_key('b.txt'));
});

test('ad: çakışma varyantı uzantıdan önce eklenir', function () {
    assert_eq('rapor (geri yüklendi).pdf', name_conflict_variant('rapor.pdf', 'geri yüklendi'));
    assert_eq('Notlar (geri yüklendi)', name_conflict_variant('Notlar', 'geri yüklendi'));
    assert_eq('.env (2)', name_conflict_variant('.env', '2'));
    assert_eq('arsiv.tar (2).gz', name_conflict_variant('arsiv.tar.gz', '2'));
});
