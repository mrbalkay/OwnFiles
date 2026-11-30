// OwnFiles uçtan uca duman testi:  BASE=http://127.0.0.1:8099 USER=… PASS=… node tests/e2e/smoke.mjs
// Giriş → klasör → yükleme → yeniden adlandırma → önizleme → çöp/geri al → paylaşım bağlantısı (oturumsuz pencere).
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');
import { writeFileSync, mkdirSync } from 'node:fs';

const BASE = process.env.BASE || 'http://127.0.0.1:8099';
const OUT = process.env.OUT || 'tests/e2e/screens';
mkdirSync(OUT, { recursive: true });
const errors = [];
const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
const page = await ctx.newPage();
page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
page.on('pageerror', (e) => errors.push(e.message));
const step = (s) => console.log('· ' + s);

await page.goto(BASE + '/login.php');
await page.fill('#email', process.env.USER_EMAIL || 'mehmet@test.local');
await page.fill('#password', process.env.USER_PASS || 'parola-12345');
await page.click('button[type=submit]');
await page.waitForURL(/\/app\//);
await page.waitForSelector('.view-head');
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
await page.keyboard.press('Escape');
step('önizleme');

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

await page.screenshot({ path: OUT + '/desktop.png' });
await page.click('#viewToggle');
await page.screenshot({ path: OUT + '/desktop-grid.png' });
const mobile = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
await mobile.addCookies(await ctx.cookies());
const mp = await mobile.newPage();
await mp.goto(BASE + '/app/#/files');
await mp.waitForSelector('.view-head');
await mp.screenshot({ path: OUT + '/mobile.png' });
const overflow = await mp.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth || innerWidth > 390);
step('mobil, yatay taşma: ' + overflow);

await browser.close();
if (errors.length) { console.error('Konsol hataları:\n' + errors.join('\n')); process.exit(1); }
if (overflow) { console.error('Mobilde yatay taşma var'); process.exit(1); }
console.log('TAMAM');
