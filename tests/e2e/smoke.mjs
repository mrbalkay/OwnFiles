// OwnFiles uçtan uca duman testi:  BASE=http://127.0.0.1:8099 USER=… PASS=… node tests/e2e/smoke.mjs
// Giriş → klasör → yükleme → yeniden adlandırma → önizleme → çöp/geri al → paylaşım bağlantısı (oturumsuz pencere).
// Drive eşdeğerliği: kişiyle paylaşma + ikinci kullanıcının "Benimle paylaşılanlar"da görüp düzenleyen olarak yüklemesi,
// yorum, metin belgesi, arama filtresi, depolama, ayrıntılar, klavye kısayolları yardımı, 390 px mobilde taşma yok.
// İkinci kullanıcı: USER2_EMAIL / USER2_PASS (varsayılan ayse@test.local). Giriş hız sınırı: çalıştırmalar arasında rate_limits temizlenmeli.
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');
import { writeFileSync, mkdirSync } from 'node:fs';

const BASE = process.env.BASE || 'http://127.0.0.1:8099';
const OUT = process.env.OUT || 'tests/e2e/screens';
mkdirSync(OUT, { recursive: true });
const errors = [];
const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 }, permissions: ['clipboard-read', 'clipboard-write'] });
const page = await ctx.newPage();
let expectFailedRequests = false; // kasıtlı başarısız istek adımında tarayıcının "Failed to load resource" kaydı hata sayılmaz
page.on('console', (m) => { if (m.type() === 'error' && !(expectFailedRequests && m.text().startsWith('Failed to load resource'))) errors.push(m.text()); });
page.on('pageerror', (e) => errors.push(e.message));
const step = (s) => console.log('· ' + s);

async function login(p, email, pass) {
  await p.goto(BASE + '/login.php');
  await p.fill('#email', email);
  await p.fill('#password', pass);
  await p.click('button[type=submit]');
  await p.waitForURL(/\/app\//);
  await p.waitForSelector('.view-head');
}
await login(page, process.env.USER_EMAIL || 'mehmet@test.local', process.env.USER_PASS || 'parola-12345');
step('giriş');

const folder = 'E2E Klasör ' + Date.now();
await page.click('#newBtn');
await page.click('.menu button:has-text("Yeni klasör")');
await page.fill('.modal input', folder);
await page.click('.modal button[type=submit]');
await page.click(`.row:has-text("${folder}")`, { clickCount: 2 });
await page.waitForSelector(`.crumbs :text("${folder}")`);
step('klasör oluşturuldu ve açıldı');

writeFileSync('/tmp/ofe2e-not.txt', 'Merhaba OwnFiles — Türkçe içerik ğüşiöç\n'.repeat(20));
await page.setInputFiles('#fileInput', '/tmp/ofe2e-not.txt');
await page.waitForSelector('.row:has-text("ofe2e-not.txt")', { timeout: 15000 });
step('dosya yüklendi');

await page.click('.row:has-text("ofe2e-not.txt")', { button: 'right' });
await page.click('.menu button:has-text("Yeniden adlandır")');
await page.fill('.modal input', 'Ödev Notları.txt');
await page.click('.modal button[type=submit]');
await page.waitForSelector('.row:has-text("Ödev Notları.txt")');
step('yeniden adlandırıldı');

await page.dblclick('.row:has-text("Ödev Notları.txt")');
await page.waitForSelector('.viewer pre:has-text("Türkçe içerik")');
await page.screenshot({ path: OUT + '/viewer.png' });
await page.click('.viewer .v-print');
await page.waitForFunction(() => [...document.querySelectorAll('iframe.print-frame')].some((f) => f.contentDocument?.querySelector('pre')?.textContent.includes('Türkçe içerik')));
await page.keyboard.press('Escape');
await page.waitForSelector('.viewer', { state: 'detached' });
step('önizleme ve metin yazdırma');

await page.click('.row:has-text("Ödev Notları.txt")');
await page.keyboard.press('Delete');
await page.waitForSelector('.toast button:has-text("Geri al")');
await page.waitForSelector('.row:has-text("Ödev Notları.txt")', { state: 'detached' });
await page.click('.toast button:has-text("Geri al")');
await page.waitForSelector('.row:has-text("Ödev Notları.txt")');
step('çöpe atıldı ve geri alındı');

await page.click('.row:has-text("Ödev Notları.txt") .more');
await page.click('.menu button:has-text("Paylaş")');
await page.click('.modal button:has-text("Bağlantı oluştur")');
const url = await page.inputValue('.modal .linkbox input');
await page.screenshot({ path: OUT + '/share-dialog.png' });
await page.keyboard.press('Escape');
step('paylaşım bağlantısı: ' + url);

const anon = await browser.newContext();
const sp = await anon.newPage();
await sp.goto(url);
await sp.waitForSelector('pre:has-text("Türkçe içerik")');
await sp.screenshot({ path: OUT + '/share-page.png' });
step('bağlantı oturumsuz açıldı');

/* ------------------------------------------------ Drive eşdeğerliği */
const shot = (p, name) => p.screenshot({ path: `${OUT}/drive-${name}.png` });
const noOverflow = (p) => p.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
const overflowAt = [];

// Kişiyle paylaşma (W1): klasörü ikinci kullanıcıyla düzenleyen olarak paylaş.
const U2 = process.env.USER2_EMAIL || 'ayse@test.local';
await page.click('.crumbs a:has-text("Dosyalarım")');
await page.waitForSelector(`.row:has-text("${folder}")`);
await page.click(`.row:has-text("${folder}")`, { button: 'right' });
await page.click('.menu button:has-text("Paylaş")');
await page.fill('.share-dlg .people-add input', U2);
await page.selectOption('.share-dlg .people-add select', 'editor');
await page.click('.share-dlg .people-add button[type=submit]');
await page.waitForSelector(`.share-dlg .members li:has-text("${U2}")`);
await page.waitForSelector('.share-dlg h3:has-text("Genel erişim")');
await shot(page, 'share-dialog');
await page.click('.share-dlg button:has-text("Bitti")');
await page.waitForSelector(`.row:has-text("${folder}") .shared-badge`);
step('klasör ikinci kullanıcıyla (düzenleyen) paylaşıldı');

// İkinci kullanıcı: Benimle paylaşılanlar → klasörü aç → yükle.
const ctx2 = await browser.newContext({ viewport: { width: 1280, height: 800 } });
const p2 = await ctx2.newPage();
p2.on('console', (m) => { if (m.type() === 'error') errors.push('[u2] ' + m.text()); });
p2.on('pageerror', (e) => errors.push('[u2] ' + e.message));
await login(p2, U2, process.env.USER2_PASS || 'parola-12345');
await p2.click('.nav-item:has-text("Benimle paylaşılanlar")');
await p2.waitForSelector(`.list.with-owner .row:has-text("${folder}") .c-owner:has-text("Mehmet")`);
await shot(p2, 'shared-with-me');
await p2.dblclick(`.row:has-text("${folder}")`);
await p2.waitForSelector('.crumbs a:has-text("Benimle paylaşılanlar")');
await p2.waitForSelector('.head-actions button:has-text("Yükle")');
writeFileSync('/tmp/ofe2e-ayse.txt', 'Ayşe yükledi\n');
await p2.setInputFiles('#fileInput', '/tmp/ofe2e-ayse.txt');
await p2.waitForSelector('.row:has-text("ofe2e-ayse.txt")', { timeout: 15000 });
step('ikinci kullanıcı paylaşılanı gördü ve düzenleyen olarak yükledi');

// Düzenleyen, sahibin ağacında çöpe attığını "Geri al" ile geri yükler.
await p2.click('.row:has-text("ofe2e-ayse.txt")');
await p2.keyboard.press('Delete');
await p2.waitForSelector('.row:has-text("ofe2e-ayse.txt")', { state: 'detached' });
await p2.click('.toast button:has-text("Geri al")');
await p2.waitForSelector('.toast:has-text("geri yüklendi")');
await p2.waitForSelector('.row:has-text("ofe2e-ayse.txt")');
await p2.keyboard.press('Escape');
step('düzenleyen çöpe attığını geri aldı');

// Yorum (W3): ikinci kullanıcı dosyaya yorum yazar; sahip görür.
await p2.dblclick('.row:has-text("ofe2e-ayse.txt")');
await p2.waitForSelector('.viewer pre:has-text("Ayşe yükledi")');
await p2.click('.viewer .v-comments');
await p2.fill('.viewer-side .c-form textarea', 'Lütfen kontrol eder misin? <b>kalın değil</b>');
await p2.click('.viewer-side .c-form button[type=submit]');
await p2.waitForSelector('.viewer-side .comment .c-body:has-text("<b>kalın değil</b>")');
await shot(p2, 'comments');
await p2.keyboard.press('Escape');
await page.dblclick(`.row:has-text("${folder}")`);
await page.waitForSelector('.row:has-text("ofe2e-ayse.txt")');
await page.click('.row:has-text("ofe2e-ayse.txt") .more');
await page.click('.menu button:has-text("Yorumlar")');
await page.waitForSelector('.viewer-side .comment:has-text("Lütfen kontrol")');
await page.keyboard.press('Escape');
step('yorum yazıldı ve sahip gördü');

// Ayrıntılar / Etkinlik paneli (W2).
await page.click('.row:has-text("ofe2e-ayse.txt")');
await page.click('#selbar .sb-info');
await page.waitForSelector('.details .pd-name:has-text("ofe2e-ayse.txt")');
await page.click('.details .ptab:has-text("Etkinlik")');
await page.waitForSelector('.details .act li:has-text("Ayşe")');
await shot(page, 'details-activity');
await page.click('.details-head button[aria-label="Kapat"]');
await page.waitForSelector('#details', { state: 'hidden' });
step('ayrıntılar ve etkinlik paneli');

// Metin belgesi (W9): oluştur, yaz, otomatik kayıt, yeniden açınca içerik.
await page.click('#newBtn');
await page.click('.menu button:has-text("Metin belgesi")');
await page.fill('.modal input', 'Toplantı Notları.txt');
await page.click('.modal button[type=submit]');
await page.waitForSelector('.editor .ed-text');
await page.fill('.editor .ed-text', 'Gündem:\n1. Bütçe\n2. Takvim');
await page.waitForSelector('.ed-status:has-text("Tüm değişiklikler kaydedildi")', { timeout: 10000 });
await page.waitForFunction(() => document.querySelector('.ed-status')?.classList.contains('ok'));
await shot(page, 'text-editor');
await page.click('.ed-head button[aria-label="Geri"]');
await page.waitForSelector('.row:has-text("Toplantı Notları.txt")');
await page.click('.row:has-text("Toplantı Notları.txt")', { button: 'right' });
await page.click('.menu button:has-text("Düzenle")');
await page.waitForFunction(() => document.querySelector('.editor .ed-text')?.value.includes('2. Takvim'));
await page.click('.ed-head button[aria-label="Geri"]');
await page.waitForSelector('.row:has-text("Toplantı Notları.txt")');
step('metin belgesi oluşturuldu, kaydedildi, yeniden açıldı');

// Kayıt sürerken yazıp hemen "Geri": sürmekte olan kayıt beklenir, son değişiklik de kaydedilir.
await page.click('.row:has-text("Toplantı Notları.txt")', { button: 'right' });
await page.click('.menu button:has-text("Düzenle")');
await page.waitForFunction(() => document.querySelector('.editor .ed-text')?.value.includes('2. Takvim'));
await page.route('**/api/v1/nodes/*/text', async (r) => { if (r.request().method() === 'PUT') await new Promise((ok) => setTimeout(ok, 1500)); await r.continue(); });
await page.type('.editor .ed-text', '\n3. Yavaş');
await page.waitForSelector('.ed-status:has-text("Kaydediliyor")', { timeout: 10000 });
await page.type('.editor .ed-text', '\n4. Son satır');
await page.click('.ed-head button[aria-label="Geri"]');
await page.waitForSelector('.row:has-text("Toplantı Notları.txt")', { timeout: 15000 });
await page.unroute('**/api/v1/nodes/*/text');
const saved = await page.evaluate(async () => {
  const id = [...document.querySelectorAll('.row')].find((r) => r.textContent.includes('Toplantı Notları.txt')).dataset.id;
  return (await (await fetch('/api/v1/nodes/' + id + '/text', { credentials: 'same-origin' })).json()).content;
});
if (!saved.includes('4. Son satır')) throw new Error('kayıt sürerken yazılan son değişiklik kayboldu: ' + JSON.stringify(saved));
step('kayıt sürerken ayrılınca son değişiklik de kaydedildi');

// Kayıt başarısızken kenar çubuğundan ayrılmak: onay sorulur; "İptal" düzenleyicide tutar, adres geri alınır.
await page.click('.row:has-text("Toplantı Notları.txt")', { button: 'right' });
await page.click('.menu button:has-text("Düzenle")');
await page.waitForFunction(() => document.querySelector('.editor .ed-text')?.value.includes('4. Son satır'));
const editHash = await page.evaluate(() => location.hash);
expectFailedRequests = true;
await page.route('**/api/v1/nodes/*/text', (r) => r.request().method() === 'PUT' ? r.fulfill({ status: 503, contentType: 'application/json', body: '{"error":{"code":"unavailable","message":"x"}}' }) : r.continue());
await page.type('.editor .ed-text', '\n5. Kaydedilemeyen');
await page.click('.nav-item:has-text("Ana sayfa")');
await page.waitForSelector('.modal:has-text("kaydedilemedi")');
await page.click('.modal button:has-text("Vazgeç")');
await page.waitForFunction((h) => location.hash === h, editHash);
if (!(await page.locator('.editor .ed-text').count())) throw new Error('iptalden sonra düzenleyici kapandı');
await page.unroute('**/api/v1/nodes/*/text');
await page.waitForSelector('.ed-status:has-text("Tüm değişiklikler kaydedildi")', { timeout: 10000 });
expectFailedRequests = false;
await page.click('.ed-head button[aria-label="Geri"]');
await page.waitForSelector('.row:has-text("Toplantı Notları.txt")');
step('kaydedilemeyen değişiklikte ayrılmadan önce onay soruldu');

// Arama: öneri listesi + filtre çipleri (W6).
await page.click('#searchInput');
await page.fill('#searchInput', 'Toplantı');
await page.waitForSelector('#suggest .sug-item:has-text("Toplantı Notları.txt")');
await shot(page, 'search-suggest');
await page.keyboard.press('Enter');
await page.waitForSelector('.chips');
await page.waitForSelector('.row:has-text("Toplantı Notları.txt")');
await page.click('.chip-main:has-text("Tür")');
await page.click('.menu button:has-text("Klasörler")');
await page.waitForSelector('.empty h2:has-text("Sonuç bulunamadı")');
await page.click('.chip.on .chip-main');
await page.click('.menu button:has-text("Belgeler")');
await page.waitForSelector('.row:has-text("Toplantı Notları.txt")');
await page.click('.chip-main:has-text("Değiştirilme")');
await page.click('.menu button:has-text("Bugün")');
await page.waitForSelector('.chip.on:has-text("Bugün")');
await page.waitForSelector('.row:has-text("Toplantı Notları.txt")');
await shot(page, 'search-filters');
step('arama önerileri ve filtreler');

// Depolama (W7).
await page.click('.nav-item:has-text("Depolama")');
await page.waitForSelector('.storage-card .st-bar');
await page.waitForSelector('.list .row:has-text("Ödev Notları.txt") .c-size');
await shot(page, 'storage');
step('depolama sayfası');

// Ana sayfa (W8).
await page.click('.nav-item:has-text("Ana sayfa")');
await page.waitForSelector('.view-head:has-text("Ana sayfa")');
await page.waitForSelector('.sec-title');
await shot(page, 'home');
step('ana sayfa');

// Klavye kısayolları (W11): "?" yardım, "/" arama.
await page.click('.nav-item:has-text("Dosyalarım")');
await page.waitForSelector(`.row:has-text("${folder}")`);
await page.locator('#view').focus();
await page.keyboard.press('?');
await page.waitForSelector('.kb-help kbd:has-text("Shift")');
await shot(page, 'keyboard-help');
await page.keyboard.press('Escape');
await page.waitForSelector('.kb-help', { state: 'detached' });
await page.keyboard.press('/');
if (!(await page.evaluate(() => document.activeElement?.id === 'searchInput'))) throw new Error('"/" arama kutusuna odaklanmadı');
await page.keyboard.press('Escape');
step('klavye kısayolları');

// Kısayol (W4): klasöre kökte kısayol; açınca hedef klasör açılır.
await page.click(`.row:has-text("${folder}")`, { button: 'right' });
await page.click('.menu button:has-text("Kısayol ekle")');
await page.click('.modal button:has-text("Buraya ekle")');
await page.waitForSelector(`.row:has-text("${folder} (2)") .sc-badge`);
await page.dblclick(`.row:has-text("${folder} (2)")`);
await page.waitForSelector(`.crumbs a:has-text("${folder}")`);
step('kısayol eklendi ve hedefi açıldı');

// Kopyasını oluştur (W13), Bağlantıyı kopyala (W14), Yeni sürüm yükle (W12).
await page.click('.row:has-text("Ödev Notları.txt")', { button: 'right' });
await page.click('.menu button:has-text("Kopyasını oluştur")');
await page.waitForSelector('.row:has-text("Ödev Notları (kopya).txt")');
await page.click('.row:has-text("Ödev Notları.txt") >> nth=0', { button: 'right' });
await page.click('.menu button:has-text("Bağlantıyı kopyala")');
await page.waitForSelector('.toast:has-text("Bağlantı oluşturuldu ve kopyalandı")');
const clip = await page.evaluate(() => navigator.clipboard.readText());
if (!clip.startsWith(BASE + '/f/')) throw new Error('panoda bağlantı yok: ' + clip);
await page.click('.row:has-text("Ödev Notları.txt") >> nth=0', { button: 'right' });
await page.click('.menu button:has-text("Sürümler")');
writeFileSync('/tmp/ofe2e-v2.txt', 'İkinci sürüm\n');
await page.setInputFiles('.modal .nv-input', '/tmp/ofe2e-v2.txt');
await page.waitForFunction(() => document.querySelectorAll('.modal .vlist li').length >= 2, null, { timeout: 15000 });
await shot(page, 'versions');
await page.keyboard.press('Escape');
step('kopyası, bağlantı panoda, yeni sürüm');

// Önizleyici (W10): resimde yakınlaştırma.
writeFileSync('/tmp/ofe2e-resim.png', Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64'));
await page.setInputFiles('#fileInput', '/tmp/ofe2e-resim.png');
await page.waitForSelector('.row:has-text("ofe2e-resim.png")', { timeout: 15000 });
await page.dblclick('.row:has-text("ofe2e-resim.png")');
await page.waitForSelector('.viewer img.zoomable');
await page.click('.viewer button[aria-label="Yakınlaştır"]');
await page.waitForSelector('.viewer .zoom-level:has-text("125%")');
await page.waitForSelector('.viewer .v-print');
await page.click('.viewer .v-print');
await page.waitForFunction(() => [...document.querySelectorAll('iframe.print-frame')].some((f) => { const i = f.contentDocument?.querySelector('img'); return i && i.complete && i.naturalWidth > 0; }));
await page.keyboard.press('Escape');
step('önizleyicide yakınlaştırma ve resim yazdırma');

// Alan seçimi (W11): boş alandan sürükleyerek birden çok satır seç.
await page.keyboard.press('Escape');
const lb = await page.locator('.list').boundingBox();
await page.mouse.move(lb.x + 420, lb.y + lb.height + 40);
await page.mouse.down();
await page.mouse.move(lb.x + 420, lb.y + lb.height - 60, { steps: 4 });
await page.mouse.move(lb.x + 420, lb.y + 60, { steps: 6 });
await page.mouse.up();
const selCount = await page.locator('.row.selected').count();
if (selCount < 2) throw new Error('alan seçimi çalışmadı: ' + selCount);
await page.keyboard.press('Escape');
step('alan seçimi: ' + selCount + ' öğe');

// Klasör rengi (W5).
await page.click('.crumbs a:has-text("Dosyalarım")');
await page.click(`.row:has-text("${folder}") >> nth=0`, { button: 'right' });
await page.click('.menu button:has-text("Klasör rengi")');
await page.click('.modal .swatch[title="#16a765"]');
await page.waitForFunction((f) => [...document.querySelectorAll('.row')].some((r) => r.textContent.includes(f) && r.querySelector('.ficon')?.style.color === 'rgb(22, 167, 101)'), folder);
step('klasör rengi');

// Rol kısıtı: görüntüleyene düşürülen kullanıcı yükleme/yeniden adlandırma görmez.
await page.click(`.row:has-text("${folder}") >> nth=0`, { button: 'right' });
await page.click('.menu button:has-text("Paylaş")');
await page.selectOption(`.share-dlg .members li:has-text("${U2}") select`, 'viewer');
await page.waitForSelector('.toast:has-text("Erişim güncellendi")');
await page.keyboard.press('Escape');
await p2.reload();
await p2.waitForSelector('.view-head .role-tag:has-text("Görüntüleyen")');
if (await p2.locator('.head-actions button:has-text("Yükle")').count()) throw new Error('görüntüleyen yükle düğmesini görüyor');
await p2.click('.row:has-text("ofe2e-ayse.txt")', { button: 'right' });
await p2.waitForSelector('.menu button:has-text("Kopyala")');
if (await p2.locator('.menu button:has-text("Yeniden adlandır"), .menu button:has-text("Çöpe at")').count()) throw new Error('görüntüleyen düzenleme işlemlerini görüyor');
await p2.keyboard.press('Escape');
step('görüntüleyen rolünde düzenleme işlemleri gizli');
await page.keyboard.press('Escape'); // seçimi kaldır
await page.waitForSelector('#selbar', { state: 'hidden' });

await page.screenshot({ path: OUT + '/desktop.png' });
await page.click('#viewToggle');
await page.screenshot({ path: OUT + '/desktop-grid.png' });
await shot(page, 'grid');
await page.click('#viewToggle');
const mobile = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
await mobile.addCookies(await ctx.cookies());
const mp = await mobile.newPage();
mp.on('pageerror', (e) => errors.push('[mobil] ' + e.message));
for (const [hash, sel, name] of [
  ['#/files', '.view-head', 'mobile-files'],
  ['#/home', '.view-head', 'mobile-home'],
  ['#/search?q=Notlar&type=document', '.chips', 'mobile-search'],
  ['#/storage', '.storage-card', 'mobile-storage'],
  ['#/shared', '.view-head', 'mobile-shared'],
]) {
  await mp.goto(BASE + '/app/' + hash);
  await mp.waitForSelector(sel);
  await mp.waitForTimeout(300);
  await shot(mp, name);
  if (!(await noOverflow(mp))) overflowAt.push(hash);
}
await mp.goto(BASE + '/app/#/files');
await mp.waitForSelector('.view-head');
await mp.screenshot({ path: OUT + '/mobile.png' });
const mobileShare = await mobile.newPage();
await mobileShare.goto(BASE + '/app/#/files');
await mobileShare.waitForSelector(`.row:has-text("${folder}")`);
await mobileShare.click(`.row:has-text("${folder}") .more`);
await mobileShare.click('.menu button:has-text("Paylaş")');
await mobileShare.waitForSelector('.share-dlg .members li');
await shot(mobileShare, 'mobile-share');
if (!(await noOverflow(mobileShare))) overflowAt.push('paylaş penceresi');
const m2 = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
await m2.addCookies(await ctx2.cookies());
const mp2 = await m2.newPage();
await mp2.goto(BASE + '/app/#/shared');
await mp2.waitForSelector(`.row:has-text("${folder}")`);
await shot(mp2, 'mobile-shared-with-me');
if (!(await noOverflow(mp2))) overflowAt.push('#/shared (u2)');
const overflow = overflowAt.length > 0 || (await mp.evaluate(() => innerWidth > 390));
step('mobil, yatay taşma: ' + (overflow ? overflowAt.join(', ') : 'yok'));

await browser.close();
if (errors.length) { console.error('Konsol hataları:\n' + errors.join('\n')); process.exit(1); }
if (overflow) { console.error('Mobilde yatay taşma var'); process.exit(1); }
console.log('TAMAM');
