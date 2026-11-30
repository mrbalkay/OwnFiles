# OwnFiles — Mimari Sözleşme

Hazırlayan: Mehmet BALKAY

Bu belge web/iOS/Windows istemcileri ile sunucu (saf PHP + MySQL) arasındaki **bağlayıcı sözleşmedir**.
Alan adları, JSON şekilleri ve URL'ler burada yazıldığı gibi uygulanır. Tasarım: `docs/superpowers/specs/2026-11-30-ownfiles-design.md`.

- Erişim: `https://<makine>.<tailnet>.ts.net:8444` (Tailscale serve → `127.0.0.1:8092`). Paylaşım bağlantıları:
  `https://<makine>.<tailnet>.ts.net:10000/f/<token>` (Tailscale Funnel → `127.0.0.1:8093`, yalnız `/f/`).
- Sunucu: PHP 8.1+ (framework/Composer yok), MySQL 5.7+/8.0 veya MariaDB 10.4+, PDO. Zamanlar UTC, JSON'da ISO-8601 `Z`.
- Diller: Türkçe (varsayılan) + İngilizce.

## 1. Depo yapısı

```
web/                  document root
  setup.php           ilk kurulum sihirbazı (kurulumdan sonra 404)
  login.php logout.php index.php cron.php (web cron: ?key=)
  app/                web uygulaması (oturum gerekli)
  admin/              yönetim paneli (is_admin)
  api/index.php       REST API ön denetleyicisi
  f/                  bağlantıyla paylaşım sayfası (ayrı vhost'tan da sunulur)
  includes/           çekirdek (web'den erişim kapalı)
    core.php          kütüphaneleri yükler (yan etkisiz)
    names.php         ad kuralları, karşılaştırma anahtarı
    storage.php       SHA-256 blob deposu, türev yolları
    nodes.php         klasör ağacı, çöp, değişiklik akışı, kota
    files.php         dosya yazma, sürümler, budama, MIME
    uploads.php       parçalı yükleme
    serve.php         güvenli dosya sunumu (Range)
    zip.php           klasörü zip olarak indirme
    previews.php      önizleme işleri (vips, ffmpeg, pdftoppm, soffice)
    shares.php        bağlantıyla paylaşım
    maintenance.php   günlük bakım, bütünlük denetimi, GC
    api.php           yönlendirici ve uç işleyicileri
  install/schema.sql  şema · install/migrations/NNN_*.sql
  lang/{tr,en}/*.php  çeviriler
bin/                  worker.php · cron.php · export.php
server/               Ubuntu kurulumu, Apache/systemd birimleri, Tailscale paylaşım kurulumu
tests/                php tests/run.php
```

## 2. Depolama

`config('storage.path')` (varsayılan `/srv/ownfiles`, web kökü dışında):

| Yol | İçerik |
|---|---|
| `blobs/aa/bb/<sha256>` | İçerik. Özete göre tek kopya (`blobs.ref_count` = kullanan sürüm sayısı); asla değiştirilmez. Sayaç 0 olup 24 saat geçince GC siler |
| `derived/thumb/aa/<sha256>.webp\|jpg` | 360 px küçük resim (yeniden üretilebilir, yedeğe girmez) |
| `derived/pdf/aa/<sha256>.pdf` | Office belgesinin PDF hali |
| `uploads/<id>.part` | Yarım yüklemeler (48 saat) |
| `tmp/` `logs/` `sessions/` | Geçici dosyalar (zip'ler 1 saat), günlükler, PHP oturumları |

Blob yazımı: kaynak özeti her zaman yeniden hesaplanır → `tmp/`'ye kopya → `fsync` → `rename`.

## 3. Veritabanı (özet — kesin hali `web/install/schema.sql`)

- `users` (quota_bytes NULL = sınırsız; used_bytes = tüm sürümler + çöp), `api_tokens` (platform `ios`/`windows`), `site_settings`, `rate_limits`, `audit_log`, `jobs`, `uploads`
- `blobs` — sha256 PK, size, ref_count, released_at, verified_at
- `nodes` — id (UUID), user_id, parent_id (NULL = kök), kind `folder`/`file`, name, name_key (NFC + harf katlama, `İ`→`i`),
  current_version_id, size, mime, is_starred, trashed_at, trashed_root (kullanıcının çöpe attığı kök mü), version (iyimser kilit).
  `live_key` (üretilmiş sütun) ile **aynı klasörde çöpte olmayan iki düğüm aynı ada sahip olamaz** (büyük/küçük harf ve NFC/NFD duyarsız).
- `file_versions` — id, node_id, blob_sha256, size, created_at, created_by, source (`web`/`ios`/`windows`/`app`/`restore`/`import`)
- `changes` — seq (artan), user_id, node_id, op `create|update|rename|move|trash|restore|delete`, at
- `shares` — token_hash (sha256), password_hash, expires_at, allow_download, revoked_at, access_count

### Ad kuralları (Windows uyumlu)
`\ / : * ? " < > |` ve denetim karakterleri yok; sonda nokta/boşluk yok; boş, `.`, `..` yok; `CON PRN AUX NUL COM1-9 LPT1-9`
(uzantılı hali dahil) yok; NFC sonrası ≤ 255 bayt. Geçersiz ad → 422 `validation_failed` `field=name`.

### Sürümler, çöp
- Aynı ada yazmak (`on_conflict=version`) yeni sürüm oluşturur; içerik aynıysa `unchanged`.
- Saklama: son `versions.keep_days` (30) günün tümü + her zaman en yeni `versions.keep_min` (10). Geri yükleme yeni sürüm oluşturur.
- Çöp 30 gün. Klasör çöpe gidince alt öğeleri aynı `trashed_at` ile gider, geri yüklenince birlikte döner. Üst klasör yoksa/çöpteyse köke döner.
  Ad çakışırsa `ad (geri yüklendi).uz`.

## 4. REST API (`/api/v1/...`)

- JSON gövde; hata: HTTP durum + `{"error":{"code":"...","message":"...", ...ek}}`.
- Kimlik: `Authorization: Bearer <token>` (iOS/Windows) **veya** oturum çerezi `of_sid` + `X-CSRF-Token` (web; GET dışı).
- Hata kodları: 401 `unauthorized`/`invalid_token`, 404 `not_found` (başkasının düğümü de), 405 `method_not_allowed`,
  409 `name_exists` (+`node_id`) / `version_conflict` (+`node`) / `offset_mismatch` (+`received`) / `incomplete` / `not_in_trash`,
  410 `content_missing`, 413 `quota_exceeded` / `zip_too_large`, 422 `validation_failed` (+`field`) / `checksum_mismatch`, 429 `rate_limited`.

### Node nesnesi
```json
{"id":"uuid","parent_id":"uuid|null","kind":"file","name":"Kira Sözleşmesi.pdf","size":123456,"mime":"application/pdf",
 "is_starred":false,"trashed_at":null,"created_at":"2026-11-30T10:00:00Z","updated_at":"2026-11-30T10:00:00Z",
 "version":3,"has_preview":true}
```
### Version nesnesi
`{"id":12,"size":123,"created_at":"…Z","source":"web","is_current":true}`

### Uçlar

| Metot | Yol | Gövde / sorgu | Yanıt |
|---|---|---|---|
| GET | `ping` | – | `{ok,version,schema}` |
| POST | `auth/login` | `{email,password,device_name,platform:"ios"\|"windows"}` | `{token,user}` (10 deneme/15 dk) |
| POST | `auth/logout` | – | `{ok}` |
| GET | `me` | – | `{user}` |
| GET | `nodes` | `parent=<id\|root>`, `sort=name\|size\|updated`, `dir=asc\|desc` | `{folder:{id,name,path:[{id,name}]}\|null, nodes:[Node]}` — klasörler önce |
| POST | `folders` | `{parent_id?,name}` | 201 `{node}` |
| GET | `nodes/{id}` | – | `{node, path}` (çöpteki de) |
| PATCH | `nodes/{id}` | `{name?, parent_id?, is_starred?, if_version?}` | `{node}` — `parent_id` anahtarı varsa taşır (null = kök) |
| DELETE | `nodes/{id}` | – | `{ok}` — çöpe taşır |
| POST | `nodes/copy` · `nodes/move` | `{ids:[…≤1000], parent_id}` | `{done:[Node], failed:[{id,code}]}` — kopya adı çakışırsa `ad (kopya).uz` |
| POST | `nodes/trash` · `nodes/restore` · `nodes/purge` | `{ids}` | `{done, failed}` — purge yalnız çöpteki kök |
| POST | `trash/empty` | – | `{purged}` |
| GET | `nodes/{id}/content` | `inline=1` | dosya; satır içi yalnız güvenli türler (§5) |
| GET | `nodes/{id}/thumb` | – | görüntü; yoksa 202 + SVG yer tutucu |
| GET | `nodes/{id}/pdf` | – | Office belgesinin PDF'i; hazırlanıyorsa 202 `{status:"pending"}`; araç yoksa 404 `no_preview` |
| GET | `nodes/{id}/versions` | – | `{versions:[Version]}` yeni önce |
| POST | `nodes/{id}/versions/{vid}/restore` | – | `{node}` |
| GET | `nodes/{id}/versions/{vid}/content` | – | o sürümün içeriği (ek olarak) |
| GET | `search` | `q` (≤ 200), `limit≤200` | `{nodes}` — ad içinde, büyük/küçük harf ve aksan duyarsız, çöp hariç |
| GET | `starred` · `recent` · `trash` | – | `{nodes}` (`recent`: son değişen 100 dosya; `trash`: yalnız kökler) |
| GET | `usage` | – | `{used_bytes, quota_bytes, trash_bytes, versions_bytes}` |
| GET | `changes` | `cursor` (0 = baştan), `limit≤5000` | `{changes:[{seq,node_id,op,at,node\|null}], cursor, more}` — eşitleme istemcileri için |
| POST | `zip` | `{ids}` | `{download:"zip/<token>", name, size}` (toplam ≤ `zip.max_bytes`, 4 GB) |
| GET | `zip/{token}` | `name=` | zip (1 saat geçerli, yalnız oluşturan kullanıcı) |
| POST | `uploads` | `{filename, size, parent_id?, sha256?, relative_path?, on_conflict?:"version"\|"keep_both"\|"fail", target_node_id?, if_version?}` | 201 `{id, chunk_size:52428800, received:0}` — kullanıcının kendi dosyalarında aynı `sha256`+boyut varsa 200 `{id:null, complete:{status,node}}` (içerik gönderilmez) |
| PUT | `uploads/{id}?offset=N[&complete=1]` | ham bayt (≤ 50 MB) veya `Content-Range` | `{received}` (+`complete`) |
| GET | `uploads/{id}` | – | `{received}` |
| POST | `uploads/{id}/complete` | – | `{status:"created"\|"versioned"\|"unchanged"\|"renamed"\|"conflict_copy", node}` |

`relative_path` (`Tatil/Belgeler`) klasör yüklemesi içindir: eksik klasörler oluşturulur. `target_node_id`+`if_version` eşitleme
istemcileri içindir: sürüm tutmazsa dosya ezilmez, `ad (çakışan kopya YYYY-MM-DD HH.MM).uz` oluşur.

## 5. Dosya sunumu güvenliği

- Satır içi yalnız: resimler (SVG hariç), PDF, video, ses ve düz metin türleri (`text/plain; charset=utf-8` olarak). Diğer her şey
  `Content-Disposition: attachment` ve `application/octet-stream`.
- Her dosya yanıtında `X-Content-Type-Options: nosniff`, `Content-Security-Policy: sandbox; default-src 'none'; …`,
  `Cache-Control: private`, `Referrer-Policy: no-referrer`. Range (206) ve ETag desteklenir.

## 6. İş kuyruğu ve bakım

- `preview` — küçük resim (vips → GD; ffmpeg; pdftoppm). İçerik başına bir kez; araç yoksa `skipped`.
- `office` — Office → PDF (soffice, 120 sn). Yalnız ağsız işçi (`ownfiles-office.service`, `PrivateNetwork=yes`) alır; genel işçi ve
  cron almaz. Ağsız olmayan süreçte dönüşüm hiç çalışmaz (geri dönüş yok).
- Tüketiciler: `bin/worker.php` (systemd `ownfiles-worker`), `bin/cron.php` (systemd timer, dakikalık).
- Günlük bakım: çöpte 30 günü dolanlar, sürüm budama, yarım yüklemeler, eski zip'ler, blob GC, bütünlük denetimi (§7).
