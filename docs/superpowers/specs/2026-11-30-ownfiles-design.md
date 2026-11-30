# OwnFiles — Tasarım Belgesi

Hazırlayan: Mehmet BALKAY
Tarih: 2026-11-30 · Durum: Onay bekliyor

## 1. Amaç ve neden

Google Drive'ın yerini tutan, tamamen size ait, istediğiniz yönde geliştirebileceğiniz kişisel dosya
deposu. OwnCalendar ve OwnMemories'in kardeş uygulamasıdır: aynı aile adı, aynı teknoloji (saf PHP + MySQL,
SwiftUI), aynı sunucu, aynı yedekleme sistemi.

Öncelikler (sahibin sözleriyle): **en iyi kullanışlılık, sorunsuzluk ve güvenlik; dosyaların yedeklenmesi
ve bir sorunda hızlı geri dönüş.**

## 2. Aşamalar

| Aşama | Kapsam |
|---|---|
| **1 (bu belge)** | Sunucu + web arayüzü + yönetim paneli + yedekleme entegrasyonu |
| 2 | iPhone uygulaması: gezme, arama, önizleme, paylaşma (WhatsApp için dosyanın kendisi; bağlantı). Gerekirse sonra iOS "Dosyalar" entegrasyonu (File Provider) |
| 3 | Windows eşitleme uygulaması (önce yansıtma, sonra Google Drive gibi "akış" modu) |
| 4 | Google Drive (Takeout) içe aktarma — en son |

Aşama 1'in sunucusu 2–4'ün ihtiyaçlarını baştan karşılar (değişiklik akışı, sürümler, Windows uyumlu adlar),
böylece sonraki aşamalarda sunucu yeniden yazılmaz.

## 3. Hedefler, kapsam dışı ve olmaması gerekenler

**Hedefler (Aşama 1)**
- Web'de klasörlerde gezme, liste/ızgara görünümü, sürükle-bırak ile dosya **ve klasör** yükleme (parçalı,
  kaldığı yerden devam), yeni klasör, yeniden adlandırma, taşıma, kopyalama, yıldızlama, son kullanılanlar.
- Önizleme: resim, PDF, video, ses, metin/kod, Office belgeleri (sunucuda PDF'e çevrilerek).
- Dosya adına göre arama.
- Çöp kutusu (30 gün) ve dosya sürümleri; tek tıkla geri alma.
- Bağlantıyla paylaşma (Tailscale kullanmayanlar için): süre sınırı, isteğe bağlı parola, iptal.
- Klasörü zip olarak indirme.
- Kota ve kullanım göstergesi; yönetim paneli (kullanıcılar, kota, işler, sistem, yedek durumu).
- Gece yedeklemesi OwnMemories'in yedek sistemiyle, aynı hedeflere.

**Kapsam dışı (Aşama 1)**
- iOS, Windows, Takeout içe aktarma (sonraki aşamalar).
- OwnFiles kullanıcıları arasında klasör paylaşımı (aile içi ortak klasör) — sonra değerlendirilir; veri
  modeli buna engel olmayacak şekilde kurulur.
- Belge içeriğinde tam metin arama, çevrimiçi belge düzenleme.
- Herkese açık kayıt (kullanıcıları yalnız yönetici oluşturur). Docker, Composer, framework.

**Olmaması gerekenler (çalışsa bile başarısızlık sayılır)**
- Bir dosyanın sessizce kaybolması veya bozulması; yedeğin fark edilmeden durması.
- Yüklenen bir HTML/SVG dosyasının uygulama adresinde çalışabilmesi (XSS).
- Paylaşım bağlantısının tahmin edilebilmesi veya iptal edildikten sonra çalışması.
- Uygulamanın Tailscale dışından (paylaşım portu hariç) erişilebilir olması.

## 4. Kısıtlar

- **Sunucu:** OwnMemories ile aynı makine — Ubuntu Server 24.04, Apache 2.4, PHP 8.3, MySQL 8.0.
  Dış araçlar: `libvips`, `ffmpeg`, `poppler-utils` (`pdftoppm`), `libreoffice-core` (Office → PDF, isteğe
  bağlı; yoksa Office önizlemesi "indir" olur).
- **Disk:** Yeni 1 TB disk `/srv` altında: `/srv/ownmemories` ve `/srv/ownfiles`.
- **Erişim:** Tailscale. OwnMemories makinenin `https://<makine>.<tailnet>.ts.net` (443) adresini kullanıyor;
  OwnFiles ayrı HTTPS portunda: `tailscale serve --bg --https=8444 http://127.0.0.1:8092`.
  Paylaşım bağlantıları: Funnel yalnızca 443/8443/10000 portlarını açabilir; OwnMemories 8443'ü kullanıyor,
  OwnFiles paylaşımı **10000**: `tailscale funnel --bg --https=10000 http://127.0.0.1:8093`.
  Uygulamanın kendisi internete hiç açılmaz.
- Parçalı yükleme (50 MB parça) Cloudflare olmasa da korunur: kesinti sonrası devam ve PHP bellek sınırı için.
- **Dil:** Türkçe varsayılan + İngilizce (`t()` / `lang/` düzeni).

## 5. Değerlendirilen yaklaşımlar

| Seçenek | Sonuç |
|---|---|
| **A. İçerik deposu (blob) + veritabanında klasör ağacı** | **Seçildi (sahibin kararı, 2026-11-30).** Aynı içerik bir kez saklanır; taşıma/yeniden adlandırma anlık; sürümler ve çöp kolay; eşitleme için değişiklik akışına doğal uyar; OwnMemories kodu (parçalı yükleme, Range sunumu, yedek) yeniden kullanılır. Eksisi: diskte dosya adları görünmez → `bin/export.php` ile klasör yapısıyla dışa aktarma sağlanır. |
| B. Diskte gerçek klasör yapısı | Elendi: sürüm, çöp, yineleme ve özellikle Windows eşitlemesi kırılgan; sunucuda ve istemcide eşzamanlı değişiklikte çakışma. |
| C. Hazır proje (Nextcloud, Seafile) | Elendi: OwnMemories'i yazma nedeniyle çelişir (size ait ve geliştirilebilir olmalı). |

## 6. Sistem yapısı

```
iPhone (Aşama 2)   Tarayıcı (/app/)   Windows (Aşama 3)
        \               |               /
   https://<makine>.<tailnet>.ts.net:8444   (Tailscale serve → 127.0.0.1:8092)
                        |
        Apache vhost "ownfiles" + PHP 8.3
        ├── web/ (document root): setup.php, login, /app/, /admin/, /api/v1/
        ├── bin/worker.php  (systemd ownfiles-worker: önizleme, Office→PDF, zip)
        ├── bin/cron.php    (systemd timer: çöp/sürüm temizliği, bütünlük denetimi)
        ├── bin/export.php  (CLI: klasör yapısıyla dışa aktarma)
        ├── MySQL veritabanı "ownfiles" (kullanıcı "ownfiles", OwnMemories'ten ayrı)
        └── /srv/ownfiles/ (web kökü dışında)

Bağlantıyla paylaşım: https://<makine>.<tailnet>.ts.net:10000/f/<token>
   (Tailscale Funnel → 127.0.0.1:8093, yalnız /f/ sunan ayrı vhost)
```

Depo düzeni OwnMemories ile aynı: `web/`, `web/includes/`, `web/install/schema.sql` + `migrations/`,
`web/lang/{tr,en}`, `bin/`, `server/`, `docs/ARCHITECTURE.md` (bağlayıcı API sözleşmesi), `tests/`
(`php tests/run.php`). Kod önekleri `of_` (OwnMemories'te `om_`).

## 7. Depolama

`config('storage.path')` = `/srv/ownfiles`:

| Yol | İçerik |
|---|---|
| `blobs/aa/bb/<sha256>` | Dosya içerikleri. İçerik özetine göre tek kopya (`blobs.ref_count`); **asla değiştirilmez**, yalnız hiçbir sürüm kullanmıyorsa silinir |
| `derived/thumb/…`, `derived/pdf/…` | Küçük resimler, Office'in PDF hali (yeniden üretilebilir, yedeğe girmez) |
| `uploads/<id>.part` | Yarım yüklemeler (48 saat) |
| `tmp/` `logs/` `sessions/` | Geçici dosyalar, günlükler, PHP oturumları |

- Özet **SHA-256** (OwnMemories'teki SHA-1 yerine): SHA-1'de çakışma üretmek pratikte mümkün; içerik adresli
  depoda bir dosyanın başka bir dosyanın yerine geçmesi kabul edilemez.
- Tek kopya tüm kullanıcılar arasındadır ama "bu dosya var mı" sorusu yalnız kullanıcının kendi dosyalarına
  yanıt verir (başka kullanıcının dosyası hakkında bilgi sızmaz).
- Blob önce `tmp/`'ye yazılır, özeti doğrulanır, `fsync` + `rename` ile yerine konur (yarım dosya oluşmaz).

## 8. Veri modeli (özet; kesin hali `schema.sql`)

- `users`, `api_tokens`, `site_settings`, `rate_limits`, `audit_log`, `jobs`, `uploads` — OwnMemories deseni.
  `users`: quota_bytes (NULL = sınırsız), used_bytes.
- `blobs` — sha256 PK, size, ref_count, created_at.
- `nodes` — id (UUID), user_id, parent_id (NULL = kök), kind (`folder`/`file`), name, name_key (karşılaştırma
  anahtarı: Unicode NFC + büyük/küçük harf katlanmış), current_version_id, size, mime, is_starred, trashed_at,
  trashed_root (kullanıcının çöpe attığı düğüm mü, yoksa üst klasörüyle mi gitti), created_at, updated_at,
  version (iyimser kilit).
  Aynı klasörde çöpte olmayan iki düğüm aynı `name_key`'e sahip olamaz (Windows ve macOS büyük/küçük harf
  duyarsız olduğu için baştan böyle).
- `file_versions` — id, node_id, blob_sha256, size, created_at, created_by, source (`web`/`ios`/`windows`/`import`).
- `changes` — seq (BIGINT artan), user_id, node_id, op (`create`/`update`/`move`/`rename`/`trash`/`restore`/
  `delete`), at. Eşitleme istemcileri `GET changes?cursor=` ile kaldığı yerden okur (Aşama 2–3); kalıcı
  silmeler de burada iz bırakır.
- `shares` — id, user_id, node_id, token_hash (sha256; düz token yalnız oluşturulurken bir kez gösterilir),
  password_hash (isteğe bağlı), expires_at, allow_download, revoked_at, last_access_at, access_count.

**Ad kuralları (Windows uyumlu, baştan zorunlu):** `\ / : * ? " < > |` ve denetim karakterleri yok; sonda
nokta/boşluk yok; `CON`, `PRN`, `AUX`, `NUL`, `COM1–9`, `LPT1–9` yok; en çok 255 bayt; NFC'ye çevrilir.

**Kota:** Tüm sürümler ve çöpteki dosyalar kullanıcının kotasından düşer (gerçek disk kullanımını yansıtır);
tek kopya kazancı kullanıcıya değil sunucuya yazılır.

## 9. Geri dönüş katmanları (hızdan yavaşa)

1. **Geri al:** Silme, taşıma ve yeniden adlandırma sonrası arayüzde 10 sn "Geri al".
2. **Çöp kutusu:** 30 gün; klasör tek parça geri gelir (aynı adlı yeni düğüm varsa "ad (geri yüklendi)").
3. **Sürümler:** Bir dosyanın üzerine yazılınca eski hali sürüm olur. Saklama: son 30 günün tüm sürümleri +
   her zaman en son 10 sürüm (ayarlanabilir). Sürüm geri yükleme yeni bir sürüm oluşturur (hiçbir şey ezilmez).
4. **Gece yedeği (restic, OwnMemories hedefleri):** Tek dosya, klasör veya tamamı geri yüklenebilir
   (`server/restore.sh`, bkz. §10).
5. **Dışa aktarma:** `bin/export.php --user … --to /mnt/…` → yedekten bağımsız, klasör yapısıyla düz kopya.

Kalıcı silme yalnız çöpten, onayla ve yalnız sahibine; `deleted` değişikliği ve denetim kaydı bırakır.

## 10. Yedekleme (OwnMemories sistemi ile)

Ayrı bir yedek sistemi yazılmaz; OwnMemories'in yedek sistemi (restic, hedefler, panel, kapalı bilgisayar
için yakalama yedeği, geri yükleme testi) **OwnFiles'ı da kapsayacak** şekilde genişletilir. Bunun için
OwnMemories deposunda küçük bir değişiklik gerekir:

- `/etc/ownmemories/backup.env`'e isteğe bağlı `BACKUP_EXTRA_APPS="ownfiles:/var/www/ownfiles/web/config/config.php"`.
- `backup.sh` her ek uygulama için: config'i okur (aynı `setpriv` güvenlik kuralıyla), veritabanını
  `backup-staging/db/ownfiles.sql` olarak döker, `<storage>/blobs`'u yollara ekler, aynı "diskte blobların
  çoğu yoksa yedekleme" korumasını uygular. Tek restic snapshot'ı iki uygulamayı tutarlı biçimde içerir.
- `MANIFEST.json`'a uygulama başına şema sürümü ve blob sayısı yazılır.
- `restore.sh` uygulama seçer (`--app ownfiles`), tek dosya/klasör geri yükleme için `--path` kabul eder.
- OwnFiles yönetim panelinde **salt okunur** yedek durumu (aynı durum dosyası); yönetim ve "Şimdi yedekle"
  OwnMemories panelinde kalır.

## 11. Güvenlik

- Yalnız Tailscale ağından erişim; Apache vhost'ları yalnız `127.0.0.1`'de dinler.
- Parolalar `password_hash` (Argon2id varsa); giriş hız sınırı (10 deneme/15 dk); oturum çerezi
  `Secure; HttpOnly; SameSite=Lax`; GET dışı isteklerde CSRF; iOS/Windows için Bearer token (sha256 saklanır).
- **Dosya sunumu:** `X-Content-Type-Options: nosniff`; yalnız güvenli türler satır içi (resim [SVG hariç],
  PDF, video, ses, düz metin `text/plain` olarak); HTML, SVG, XML ve diğer her şey `Content-Disposition:
  attachment`. Önizleme yanıtlarında `Content-Security-Policy: sandbox; default-src 'none'`.
  Uygulama sayfalarında sıkı CSP, `X-Frame-Options: DENY`.
- Paylaşım token'ı 128 bit rastgele, veritabanında yalnız özeti; parola korumalı paylaşımda hız sınırı;
  süresi dolan/iptal edilen bağlantı 404. Paylaşım vhost'u yalnız `/f/` sunar, uygulamaya ve API'ye erişemez.
- Tüm kimlikler UUID; başkasının düğümü 404. Denetim kaydı: giriş, paylaşım oluşturma/iptal, kalıcı silme,
  yönetici işlemleri.
- Office → PDF dönüşümü ayrı kullanıcı/zaman aşımı ile, ağsız çalışır (kötü niyetli belgeye karşı).

## 12. Sorunsuzluk

- Her yazma işlemi tek veritabanı işleminde; blob yazımı atomik (§7); çökme sonrası yarım kayıt kalmaz.
- Gece **bütünlük denetimi** (cron): veritabanındaki her blob diskte mi, boyutu doğru mu; her gece bir dilimin
  SHA-256'sı yeniden hesaplanır (tüm depo ayda bir turlanır). Sorun yönetim panelinde kırmızı görünür.
- Yetim blob temizliği yalnız `ref_count = 0` ve 24 saatten eski olanlarda (yarışa karşı).
- Eşzamanlı düzenleme: güncellemelerde `version` (If-Match); çakışmada 409 → arayüz "ikisini de tut" önerir,
  yeni dosya "ad (çakışan kopya 2026-11-30 14.05)" olur.
- Yönetim → Sistem: disk doluluğu (uyarı %85), işçi çalışıyor mu, araçlar kurulu mu, son bütünlük denetimi.

## 13. Web arayüzü

OwnMemories'teki saf JS (`web/assets/app/`) ve pastel tema; mobil genişlikte de çalışır (telefonda iOS
uygulaması gelene kadar tarayıcıdan kullanılabilir).

```
┌ OwnFiles ─────────────── [ Ara…            ] ── Mehmet ▾ ┐
│ ▸ Dosyalarım   │ Dosyalarım › Belgeler › 2026            │
│ ★ Yıldızlı     │ [+ Yeni ▾] [⇪ Yükle]        ☰ ▦  Ad ▾   │
│ ⏱ Son          │ 📁 Faturalar              —     3 Kas   │
│ 🔗 Paylaşılan  │ 📄 kira-sozlesmesi.pdf    2,1 MB 28 Eki │
│ 🗑 Çöp         │ 📊 butce.xlsx            84 KB  2 Kas   │
│ ▓▓▓░░ 312 GB   │                                         │
└────────────────┴─────────────────────────────────────────┘
```

Sağ tık / üç nokta menüsü: Aç, İndir, Paylaş, Yeniden adlandır, Taşı, Kopyala, Yıldızla, Sürümler, Çöpe at.

## 14. Doğrulama

PHP testleri (TDD; `php tests/run.php`, veritabanı testleri `OF_TEST_DB_*`): ad kuralları, ağaç işlemleri
(döngüsel taşıma reddi, ad çakışması), sürüm saklama, çöp/geri yükleme, kota, paylaşım erişimi, dosya sunumu
başlıkları, parçalı yükleme, yetki (başkasının düğümü). GitHub Actions'ta PHP iş akışı (OwnMemories `php.yml`).

## 15. Uygulayıcıya bırakılanlar

Uç noktaların tam listesi ve JSON şekilleri (`docs/ARCHITECTURE.md`'de sözleşme olarak yazılır), ekran
ayrıntıları, Office dönüşüm aracının ayarları, sürüm saklama varsayılanlarının ince ayarı.

## Uygulayıcının kendi kararları (sahibe bildirildi)

SHA-256; Windows uyumlu ad kuralları; tek yedek sistemi (OwnMemories'te genişletme); paylaşım portu 10000;
kota tüm sürümleri sayar; sürüm saklama 30 gün + son 10; büyük/küçük harf duyarsız ad benzersizliği.
