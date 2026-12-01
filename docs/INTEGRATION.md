# OwnFiles — Uygulamalar Arası Bağlantı ve QR ile Eşleştirme

Hazırlayan: Mehmet BALKAY

Bu belge OwnFiles, OwnMemories ve OwnCalendar arasında **ortak sözleşmedir**; üç depoda da aynı kurallar uygulanır.
OwnFiles'a özgü ayrıntılar her bölümün sonunda "OwnFiles'ta" başlığıyla verilir.

## 1. Web adresleri

Her uygulamanın web adresi yöneticinin ayarıdır (`site_settings`), boşsa varsayılan kullanılır. Yalnız `http`/`https` mutlak
adres kabul edilir (kullanıcı adı, sorgu, `#` yok; sondaki `/` atılır).

| Ayar | Varsayılan |
|---|---|
| `apps.ownfiles_url` | `https://balkays.taild9431e.ts.net:8444` |
| `apps.ownmemories_url` | `https://balkays.taild9431e.ts.net` |
| `apps.owncalendar_url` | `https://owncalendar.balkay.net` |

**OwnFiles'ta:** Yönetim → **Uygulamalar** (`/admin/apps.php`, `web/includes/apps.php`). Web uygulaması adresleri
`window.OF.apps` (`[{id, name, url, scheme, current}]`) olarak alır.

## 2. Web derin bağlantıları

| Uygulama | Bağlantı | Açılan |
|---|---|---|
| OwnMemories | `/app/#/day/YYYY-MM-DD` · `/app/#/asset/<uuid>` | o günün fotoğrafları · tek öğe |
| OwnFiles | `/app/#/files/<uuid>` | klasör; dosyaysa klasörü açılır, dosya seçilir ve önizlenir (klasörüne erişim yoksa "Benimle paylaşılanlar" üzerinde) |
| OwnFiles | `/app/#/day/YYYY-MM-DD` | o **yerel günde** (kullanıcının saat dilimi) oluşturulan ya da değiştirilen dosyalar — arama, `day` süzgeci |
| OwnFiles | `/app/#/search?q=…` | arama |
| OwnCalendar | `/app/#/day/YYYY-MM-DD` | takvimde o gün |

**OwnFiles'ta:** `GET /api/v1/search?day=YYYY-MM-DD` (geçersiz tarih 422 `field=day`); diğer süzgeçlerle birleşir.

## 3. iOS şemaları

Her uygulama kendi şemasını `CFBundleURLSchemes` ile tanımlar, diğer ikisini `LSApplicationQueriesSchemes`'e yazar
(`canOpenURL` için).

| Şema | Bağlantılar |
|---|---|
| `ownmemories://` | `day/YYYY-MM-DD`, `asset/<uuid>`, `pair?server=…&code=…` |
| `ownfiles://` | `folder/<uuid>`, `file/<uuid>`, `day/YYYY-MM-DD`, `search?q=…`, `pair?server=…&code=…` |
| `owncalendar://` | `day/YYYY-MM-DD`, `pair?server=…&code=…` |

**OwnFiles'ta:** `ios/OwnFiles/Info.plist`; ayrıştırma `ios/Core/Sources/OwnFilesCore/AppLinks.swift` (testli),
yönlendirme `ios/OwnFiles/Services/LinkRouter.swift` (`onOpenURL`). Oturum yokken klasör/dosya/gün/arama bağlantısı
"Bağlantıyı açmak için önce oturum açın" uyarısı verir.

## 4. Arayüz

1. **Uygulama geçişi** — Web: üst çubukta 3×3 noktalı **Uygulamalar** düğmesi → üç uygulamanın menüsü (geçerli olan
   "Buradasınız" ile işaretli, diğerleri yeni sekmede `<adres>/app/`). iOS: **Uygulamalar** bölümü (OwnFiles'ta Hesap
   sayfasında); diğerlerini şemasıyla açar, `canOpenURL` false ise "`<Uygulama>` yüklü değil — TestFlight'tan yükleyin".
2. **Bağlamsal bağlantılar**
   - OwnCalendar gün görünümü ve etkinlik ayrıntısı: "Bu günün fotoğrafları" → OwnMemories günü, "Bu günün dosyaları" → OwnFiles günü.
   - OwnFiles dosya ayrıntıları (web) / dosya işlemleri menüsü (iOS): **Takvimde aç** → OwnCalendar günü,
     **O günün fotoğrafları** → OwnMemories günü. Gün = dosyanın **kendi tarihi** (`date`: çekim/kayıt/oluşturma tarihi; ARCHITECTURE §3.1), kullanıcının saat diliminde.
   - OwnMemories tarafı kendi deposunda tanımlıdır.

## 5. QR ile eşleştirme

Amaç: iPhone uygulamasında parola yazmadan, web'de oturum açık hesapla giriş yapmak.

### Sunucu

Tablo `pair_codes` (migrasyon `003_pair.sql`):

| Sütun | |
|---|---|
| `id` | |
| `user_id` | kodu üreten kullanıcı |
| `code_hash` | `CHAR(64)` — kodun sha256'sı; düz kod saklanmaz |
| `created_at`, `expires_at` | oluşturma + **5 dakika** |
| `used_at` | NULL = kullanılmadı |
| `device_name` | kullanan cihaz |

| Metot | Yol | Kimlik | Yanıt |
|---|---|---|---|
| POST | `auth/pair-codes` | yalnız **web oturumu + CSRF** (Bearer token 403 `forbidden`, girişsiz 401) | 201 `{code, expires_at, payload}` |
| POST | `auth/pair` | yok; **IP başına 15 dk'da 10** deneme (`REMOTE_ADDR`), aşılırsa 429 `rate_limited` | `{token, user}` — `auth/login` ile aynı |

- `code`: 128 bit rastgele, 22 karakter base64url. `payload`: `<şema>://pair?server=<rawurlencode(uygulama adresi)>&code=<code>`
  (`ownfiles` / `ownmemories` / `owncalendar`).
- Yeni kod üretmek kullanıcının kullanılmamış eski kodlarını geçersiz kılar. Üretim ve kullanım denetim kaydına yazılır
  (`pair_code_create`, `pair_code_use`).
- `auth/pair` gövdesi `{code, device_name, platform:"ios"}`. Kod var, kullanılmamış, süresi dolmamış ve kullanıcı etkin
  olmalı; kullanım atomik işaretlenir (`UPDATE … WHERE used_at IS NULL`, etkilenen satır sayısı denetlenir). Aksi her durumda
  401 `invalid_code`. Başarılıysa `device_name` adıyla `ios` token'ı üretilir.

**OwnFiles'ta:** `web/includes/pair.php`, sunucu adresi: `apps.ownfiles_url` ayarı, yoksa `config app.url`, yoksa varsayılan.
Bir günden eski kodları günlük bakım siler. Testler `tests/db/PairTest.php`.

### Web

Hesap menüsünde (OwnFiles'ta kenar çubuğunun altında) **Mobil uygulamayı bağla** → QR kodlu pencere (SVG, bağımlılıksız
üreteç `assets/app/qr.js`), 5 dakikalık geri sayım, **Yeni kod** düğmesi ve kısa yönerge ("iPhone'da `<Uygulama>` → QR kodu
okut, ya da Kamera ile okutun"). Kod metni büyük gösterilmez; yalnız QR'ın içindedir.

### iOS

- Giriş ekranında **QR kodu okut** → kamera (VisionKit `DataScannerViewController` destekleniyorsa, değilse
  `AVCaptureMetadataOutput`) → yük ayrıştırılır → sunucu adresi ayarlanır → `POST auth/pair` (`device_name` = cihaz adı,
  `platform` = `ios`) → token normal girişteki gibi saklanır.
- Sistem Kamerası ile okutulunca uygulama `…://pair` bağlantısıyla açılır; `onOpenURL` aynı akışı çalıştırır
  (oturum zaten açıksa önce çıkış yapılması istenir).
- `NSCameraUsageDescription` Türkçe. Hata metinleri: "Kodun süresi dolmuş, web'de yeni kod üretin" (`invalid_code`),
  "Sunucuya ulaşılamıyor" (ağ hatası).
