# OwnFiles — Mimari Sözleşme

Hazırlayan: Mehmet BALKAY

Bu belge web/iOS/Windows istemcileri ile sunucu (saf PHP + MySQL) arasındaki **bağlayıcı sözleşmedir**.
Alan adları, JSON şekilleri ve URL'ler burada yazıldığı gibi uygulanır. Tasarım: `docs/superpowers/specs/2026-11-30-ownfiles-design.md`.
Kardeş uygulamalarla (OwnMemories, OwnCalendar) bağlantılar ve QR ile mobil eşleştirme: `docs/INTEGRATION.md`.

- Erişim: `https://<makine>.<tailnet>.ts.net:8444` (Tailscale serve → `127.0.0.1:8092`). Paylaşım bağlantıları:
  `https://<makine>.<tailnet>.ts.net:10000/f/<token>` (Tailscale Funnel → `127.0.0.1:8093`, yalnız `/f/`).
- Sunucu: PHP 8.1+ (framework/Composer yok), MySQL 5.7+/8.0 veya MariaDB 10.4+, PDO. Zamanlar UTC, JSON'da ISO-8601 `Z`.
- Diller: Türkçe (varsayılan) + İngilizce.

## 1. Depo yapısı

```
web/                  document root
  setup.php           ilk kurulum sihirbazı (kurulumdan sonra 404)
  login.php logout.php index.php cron.php (web cron: ?key=)
  app/                web uygulaması (oturum gerekli); arayüz assets/app/*.js (ES modülleri, çerçevesiz):
                      main.js (yönlendirme, listeler, seçim, kısayollar), dialogs.js (paylaş, sürümler, renk, klavye yardımı),
                      panel.js (ayrıntılar/etkinlik/yorumlar), preview.js (görüntüleyici), editor.js (metin belgesi),
                      upload.js (parçalı yükleme kuyruğu), integrate.js (uygulama geçişi, uygulamalar arası bağlantılar,
                      QR ile eşleştirme), qr.js (bağımlılıksız QR üreteci), api.js, util.js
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
    dates.php         dosyanın kendi tarihi: EXIF/HEIC, video creation_time, PDF, Office, dosya adı, istemci tarihi (meta işi)
    video.php         hızlı video: ffprobe yoklaması, 720p akış kopyası (proxy), +faststart kopyası (remux),
                      H.264 web kopyası (transcode), nodes/{id}/video?quality=
    shares.php        bağlantıyla paylaşım
    apps.php          kardeş uygulamaların web adresleri (docs/INTEGRATION.md)
    pair.php          QR ile mobil eşleştirme kodları
    drive.php         Drive eşdeğerliği: üyeler, yorumlar, etkinlik, kısayollar, arama, depolama, ana sayfa, metin belgesi
    maintenance.php   günlük bakım, bütünlük denetimi, GC
    api.php           yönlendirici ve uç işleyicileri
  install/schema.sql  şema · install/migrations/NNN_*.sql
  lang/{tr,en}/*.php  çeviriler
bin/                  worker.php · cron.php · export.php · transcode-videos.php · backfill-dates.php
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
| `derived/video/aa/<sha256>-720.mp4` | Videonun 720p H.264/AAC **akış kopyası** (§6 `proxy`; "auto" kalite) |
| `derived/video/aa/<sha256>-fs.mp4` | Oynatılabilir ama moov atomu sonda olan MP4/MOV'un kayıpsız `+faststart` kopyası (§6 `remux`; "original" kalite) |
| `derived/video/aa/<sha256>.mp4` | Tarayıcıda oynatılamayan videonun tam çözünürlüklü H.264/AAC web kopyası (§6 `transcode`; yalnız "original" istenince) |
| `uploads/<id>.part` | Yarım yüklemeler (48 saat) |
| `tmp/` `logs/` `sessions/` | Geçici dosyalar (zip'ler 1 saat), günlükler, PHP oturumları |

Blob yazımı: kaynak özeti her zaman yeniden hesaplanır → `tmp/`'ye kopya → `fsync` → `rename`.

## 3. Veritabanı (özet — kesin hali `web/install/schema.sql`)

- `users` (quota_bytes NULL = sınırsız; used_bytes = tüm sürümler + çöp), `api_tokens` (platform `ios`/`windows`), `site_settings`, `rate_limits`, `audit_log`, `jobs`, `uploads`
- `upload_history` (şema 6) — biten her yükleme (web + iOS/Windows): `done`/`duplicate`/`failed`/`canceled`/`expired`, node_id, parent_id, relative_path, hata; 90 günden eskiler bakımda silinir. Web "Yüklemeler" sayfası (`#/uploads`) okur
- `video_probes` (şema 4) — sha256 PK; ffprobe sonucu: container (`mp4` = MP4/MOV/M4V, `webm` = WebM/MKV, diğer), vcodec, acodec,
  pix_fmt, width, height, duration, playable, probed_at. İçeriğe bağlıdır, bir kez yoklanır; blob GC siler
- `content_meta` (şema 5) — sha256 PK; içerikten okunan tarih: taken_at (UTC, NULL = dosyada tarih yok), source
  (`exif`/`video`/`pdf`/`office`), extracted_at. İçeriğe bağlıdır (kopyalar ve aynı içerikli sürümler paylaşır); blob GC siler
- `pair_codes` (şema 3) — QR ile eşleştirme: user_id, code_hash (sha256), created_at, expires_at (+5 dk), used_at, device_name (docs/INTEGRATION.md §5)
- `blobs` — sha256 PK, size, ref_count, released_at, verified_at
- `nodes` — id (UUID), user_id (**sahip**), parent_id (NULL = kök), kind `folder`/`file`/`shortcut`, name, name_key (NFC + harf katlama, `İ`→`i`),
  current_version_id, size, mime, is_starred (sahibin yıldızı), trashed_at, trashed_root (kullanıcının çöpe attığı kök mü),
  color (klasör rengi), description (≤ 1000), shortcut_target_id (kısayolun hedefi), created_by (oluşturan; paylaşılan ağaçta
  düzenleyen olabilir), version (iyimser kilit), content_date + content_date_source (şema 5; dosyanın kendi tarihi, §3.1).
  `live_key` (üretilmiş sütun) ile **aynı klasörde çöpte olmayan iki düğüm aynı ada sahip olamaz** (büyük/küçük harf ve NFC/NFD duyarsız).
- `file_versions` — id, node_id, blob_sha256, size, created_at, created_by, source (`web`/`ios`/`windows`/`app`/`restore`/`import`),
  client_modified_at (şema 5; istemcinin bildirdiği özgün değiştirilme zamanı — `uploads.modified_at`'ten)
- `changes` — seq (artan), user_id, node_id, op `create|update|rename|move|trash|restore|delete`, at
- `shares` — user_id (düğümün sahibi), created_by (oluşturan: sahip ya da düzenleyen), token_hash (sha256), password_hash, expires_at,
  allow_download, revoked_at, access_count. Bağlantıyı sahip her zaman, oluşturan düzenleyen yalnız düğümde düzenleyen rolü
  sürdükçe görür ve yönetir (`GET/PATCH/DELETE shares`); rolünü kaybedince bağlantı listesinden düşer, değiştirme 404.
- `node_members` — (node_id, user_id) PK, role `viewer`/`commenter`/`editor`, created_by, created_at — kişilerle paylaşım
- `node_comments` — id, node_id, user_id, body (düz metin ≤ 4000), created_at
- `node_activity` — id, node_id, user_id (yapan), action, detail, at — etkinlik paneli ve Ana sayfa önerileri
  (şema 2'ye geçişte `changes`'tan doldurulur; `update` → `edit`)
- `node_stars` — (user_id, node_id) — sahip olmayanların kişisel yıldızları

### 3.1 Dosyanın kendi tarihi (şema 5)
Listeler, sıralama (`sort=date`) ve tarih filtreleri dosyanın kopyalandığı/yüklendiği günü değil **kendi tarihini** kullanır:
`nodes.content_date` (UTC) ve kaynağı `content_date_source`, öncelik sırasıyla:

| Kaynak | Nereden |
|---|---|
| `exif` | Fotoğraf EXIF DateTimeOriginal (+OffsetTimeOriginal; yoksa DateTimeDigitized). HEIC dahil: exiftool (varsa) → PHP exif (JPEG/TIFF) → yerleşik TIFF/EXIF ayrıştırıcı (dosyada `Exif\0\0` arar) → ffprobe etiketleri |
| `video` | ffprobe: `com.apple.quicktime.creationdate` → format/akış `creation_time` |
| `pdf` | `/CreationDate` (pdfinfo varsa o; yoksa dosyanın ilk/son 2 MB'ı; XMP `xmp:CreateDate`) |
| `office` | OOXML `docProps/core.xml` `dcterms:created`; ODF `meta.xml` `meta:creation-date` |
| `filename` | Ad kalıpları: `FILE220308-184825` (araç kamerası), `IMG_20220308_184825`, `PXL_…`, `2022-03-08 18.48.25`, `Screenshot_2022-03-08-18-48-25`; yalnız tarih (`VID-20220308-WA0001`, `2022-03-08`) → yerel öğlen |
| `client` | Yüklemede istemcinin bildirdiği `modified_at` (web: `File.lastModified`; iOS: dosyanın tarihi / PHAsset creationDate) |
| `upload` | Güncel sürümün yüklendiği an |

- Saat dilimi olmayan tarihler yerel saat sayılır: `config('dates.timezone')`, varsayılan `Europe/Istanbul`. 1971 öncesi ve
  gelecekteki (yarından sonra) değerler yok sayılır.
- Ad/istemci/yükleme tarihi dosya yazılırken hemen hesaplanır; içerikten okuma `meta` işiyle yapılır (§6) ve bitince aynı
  içeriği kullanan tüm düğümler güncellenir. Yeniden adlandırma ad tarihini yeniden hesaplar; kopya kaynağın tarihini taşır.
  Tarih değişimi `version`/`updated_at`/değişiklik akışını değiştirmez (`updated_at` etkinlik zamanı olarak kalır: `recent`).
- Var olan dosyalar: şema 5'e geçince işçi/cron bir kez kendiliğinden doldurur (`site_settings.media_backfill_version`);
  elle `php bin/backfill-dates.php [--dry-run]`; Yönetim → "Önizlemeleri yeniden üret" de eksik `meta` işlerini koyar.

### Erişim (kişilerle paylaşım)
- Bir düğüme erişim = sahibi olmak **ya da** düğümün kendisine veya bir üst klasörüne üyelik; birden çok üyelikte en yüksek rol.
  Roller: `viewer` < `commenter` < `editor` < `owner`. Erişimi olmayana her uçta **404**, rolü yetmeyene **403 `forbidden`**.
- Görüntüleyen: listeleme, içerik/küçük resim/PDF, sürümleri görme, zip, etkinlik, yorumları okuma, kopyalama (kendi alanına),
  kısayol ekleme (kendi klasörüne), kişisel yıldız. Yorumcu: + yorum yazma. Düzenleyen: + klasör oluşturma, yükleme/yeni sürüm,
  yeniden adlandırma, paylaşılan ağaç **içinde** taşıma, çöpe atma, sürüm geri yükleme, metin kaydetme, renk/açıklama,
  bağlantı oluşturma, üye ekleme/değiştirme/çıkarma, **kendi çöpe attığı** öğeyi geri yükleme (yalnız rolü sürüyorsa ve üst
  klasör çöpte değilse; "Geri al" bunun için). Yalnız sahip: çöpü görme, başkasının çöpe attığını geri yükleme, kalıcı silme.
- Paylaşılan ağaçta düzenleyenin oluşturduğu düğümün sahibi ağacın sahibidir; kota sahibin kotasıdır, `created_by` ayrıca
  saklanır; ağaç kilidi sahibin kullanıcı satırıdır. Başka sahibin klasörüne taşıma 422 `validation_failed` `field=parent_id`,
  sahip olmayanın köke taşıması 403. Sahiplik devri yok.
- Çöpe atılan düğüm sahibin çöpüne gider; sahip olmayanlar için çöpteki düğüm 404'tür.
- Bağlantıyla paylaşımda kısayollar ziyaretçiye gösterilmez.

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
- Hata kodları: 401 `unauthorized`/`invalid_token`, 403 `forbidden` (erişim var, rol yetmiyor), 404 `not_found` (başkasının düğümü de)
  / `user_not_found`, 405 `method_not_allowed`,
  409 `name_exists` (+`node_id`) / `version_conflict` (+`node`) / `offset_mismatch` (+`received`) / `incomplete` / `not_in_trash`,
  410 `content_missing`, 413 `quota_exceeded` / `zip_too_large`, 422 `validation_failed` (+`field`) / `checksum_mismatch` / `not_text`, 429 `rate_limited`.

### Node nesnesi
```json
{"id":"uuid","parent_id":"uuid|null","kind":"file","name":"Kira Sözleşmesi.pdf","size":123456,"mime":"application/pdf",
 "is_starred":false,"trashed_at":null,"created_at":"2026-11-30T10:00:00Z","updated_at":"2026-11-30T10:00:00Z",
 "date":"2022-03-08T15:48:25Z","date_source":"exif",
 "version":3,"has_preview":true,
 "owner":{"id":1,"name":"Ayşe"},"access":"owner","shared":false,"color":null,"description":null,
 "shortcut_target_id":null,"comment_count":0}
```
- `date`: dosyanın kendi tarihi (`content_date`; yoksa `created_at`), ISO `Z`. İstemciler listede "Tarih" olarak bunu gösterir;
  yükleme tarihi (`created_at`) ayrıntılar panelindedir. `date_source`: `exif`/`video`/`pdf`/`office`/`filename`/`client`/`upload`
  ya da null (klasör, kısayol, henüz hesaplanmamış).
- `access`: isteği yapanın rolü (`owner`/`editor`/`commenter`/`viewer`). `shared`: düğümün kendisine en az bir üye eklenmiş mi.
  `is_starred`: isteği yapanın yıldızı (sahip olmayan için kişisel). `kind:"shortcut"` için `shortcut_target_id` hedefi
  gösterir; istemci hedefi açar (`GET nodes/{target}`), hedef silinmiş/erişilemezse 404 → "bulunamadı".
- `color`: `#ac725e #f83a22 #ff7537 #fad165 #16a765 #7bd148 #42d692 #9fe1e7 #4986e7 #9a9cff #cd74e6 #c2c2c2` ya da null (yalnız klasör).

### Version nesnesi
`{"id":12,"size":123,"created_at":"…Z","source":"web","is_current":true}`

### Uçlar

| Metot | Yol | Gövde / sorgu | Yanıt |
|---|---|---|---|
| GET | `ping` | – | `{ok,version,schema}` |
| POST | `auth/login` | `{email,password,device_name,platform:"ios"\|"windows"}` | `{token,user}` (10 deneme/15 dk) |
| POST | `auth/pair-codes` | – (yalnız web oturumu + CSRF) | 201 `{code, expires_at, payload}` — docs/INTEGRATION.md §5 |
| POST | `auth/pair` | `{code,device_name,platform:"ios"}` (girişsiz) | `{token,user}` (IP başına 10 deneme/15 dk); geçersiz/süresi dolmuş/kullanılmış kod 401 `invalid_code` |
| POST | `auth/logout` | – | `{ok}` |
| GET | `me` | – | `{user}` |
| GET | `nodes` | `parent=<id\|root>`, `sort=name\|size\|updated\|date`, `dir=asc\|desc` | `{folder:{id,name,path:[{id,name}]}\|null, nodes:[Node]}` — klasörler önce |
| POST | `folders` | `{parent_id?,name}` | 201 `{node}` |
| GET | `nodes/{id}` | – | `{node, path}` (çöpteki de) |
| PATCH | `nodes/{id}` | `{name?, parent_id?, is_starred?, color?, description?, if_version?}` | `{node}` — `parent_id` anahtarı varsa taşır (null = kök); `color`/`description` null ya da "" temizler |
| DELETE | `nodes/{id}` | – | `{ok}` — çöpe taşır |
| POST | `nodes/copy` · `nodes/move` | `{ids:[…≤1000], parent_id}` | `{done:[Node], failed:[{id,code}]}` — kopya adı çakışırsa `ad (kopya).uz` |
| POST | `nodes/trash` · `nodes/restore` · `nodes/purge` | `{ids}` | `{done, failed}` — purge yalnız sahip, çöpteki kök; restore sahip ya da çöpe atan düzenleyen (§ roller) |
| POST | `trash/empty` | – | `{purged}` |
| GET | `nodes/{id}/content` | `inline=1` | dosya; satır içi yalnız güvenli türler (§5) |
| GET | `nodes/{id}/thumb` | – | görüntü; yoksa 202 + SVG yer tutucu |
| GET | `nodes/{id}/video` | `quality=auto\|original` (varsayılan `auto`) | oynatmak için video (Range), `X-Video-Variant: proxy\|web\|faststart\|original` başlığıyla. **auto**: 720p akış kopyası → (varsa) web kopyası → `+faststart` kopya → tarayıcının oynatabildiği orijinal (MOV da `video/mp4`); hiçbiri yoksa 202 `{status:"transcoding"}` (akış kopyası işi konur; istemci 5 sn'de bir yeniden sorar). **original**: `+faststart` kopya → oynatılabilir orijinal; oynatılamıyorsa tam çözünürlüklü web kopyası, yoksa `transcode` işi + 202. ffmpeg yoksa ya da dosyada video akışı yoksa 409 `{status:"unsupported"}`, ilgili iş kalıcı başarısızsa 409 `{status:"failed"}`; başka `quality` 422 `field=quality`. Erişim `content` ile aynı (görüntüleyen). İndirme için `content` (orijinal); poster için `thumb` |
| GET | `nodes/{id}/video/info` | – | `{auto, original, proxy, playable, width, height, duration, vcodec}` — `auto`/`original`: o kalitede şu an sunulacak tür (`proxy`/`web`/`faststart`/`original`) ya da null (hazır değil); `proxy`: `ready`/`pending`/`failed`/`not_needed`/`none`. Dosya göndermez, iş koymaz |
| GET | `nodes/{id}/pdf` | – | Office belgesinin PDF'i; hazırlanıyorsa 202 `{status:"pending"}`; araç yoksa 404 `no_preview` |
| GET | `nodes/{id}/versions` | – | `{versions:[Version]}` yeni önce |
| POST | `nodes/{id}/versions/{vid}/restore` | – | `{node}` |
| GET | `nodes/{id}/versions/{vid}/content` | – | o sürümün içeriği (ek olarak) |
| GET | `search` | `q` (≤ 200), `type`, `modified`, `after`, `before`, `day`, `owner`, `starred`, `in`, `limit≤200` | `{nodes}` — ad içinde, büyük/küçük harf ve aksan duyarsız, çöp hariç; kendi düğümlerim ve bana paylaşılanlar (§4.1) |
| GET | `starred` · `recent` · `trash` | – | `{nodes}` (`starred`: kendi yıldızlılarım + paylaşılanlardaki kişisel yıldızlarım; `recent`: son değişen 100 dosyam; `trash`: yalnız kökler) |
| GET | `usage` | – | `{used_bytes, quota_bytes, trash_bytes, versions_bytes, disk?}`; `disk` = `{total_bytes, free_bytes}` (depolama kökünün diski) yalnız yöneticiye, okunamazsa `null`. `storage` cevabı da aynı alanları içerir |
| GET | `changes` | `cursor` (0 = baştan), `limit≤5000` | `{changes:[{seq,node_id,op,at,node\|null}], cursor, more}` — eşitleme istemcileri için |
| POST | `zip` | `{ids}` | `{download:"zip/<token>", name, size}` (toplam ≤ `zip.max_bytes`, 4 GB) |
| GET | `zip/{token}` | `name=` | zip (1 saat geçerli, yalnız oluşturan kullanıcı) |
| POST | `uploads` | `{filename, size, parent_id?, sha256?, relative_path?, on_conflict?:"version"\|"keep_both"\|"fail", target_node_id?, if_version?, modified_at?}` | 201 `{id, chunk_size:52428800, received:0}` — kullanıcının kendi dosyalarında aynı `sha256`+boyut varsa 200 `{id:null, complete:{status,node}}` (içerik gönderilmez) |
| PUT | `uploads/{id}?offset=N[&complete=1]` | ham bayt (≤ 50 MB) veya `Content-Range` | `{received}` (+`complete`) |
| GET | `uploads/{id}` | – | `{received}` |
| POST | `uploads/{id}/complete` | – | `{status:"created"\|"versioned"\|"unchanged"\|"renamed"\|"conflict_copy", node}` |
| GET | `uploads` | – | `{uploads:[{id,filename,size,received,source,parent_id,relative_path,target_node_id,created_at,expires_at}]}` — süresi dolmamış yarım yüklemeler |
| DELETE | `uploads/{id}` | – | `{ok}` — yarım yüklemeyi iptal eder, geçmişe `canceled` yazar |
| GET | `uploads/history?status=done,failed&before=<id>&limit=100` | – | `{items:[{id,filename,relative_path,parent_id,size,status,source,node_id,error,started_at,finished_at}], next}` (en yeni önce) |
| POST | `uploads/history` | `{filename,size,status:"duplicate"\|"failed"\|"canceled",error?,upload_id?,relative_path?,parent_id?}` | 201 — sunucunun görmediği sonucu ekler |
| DELETE | `uploads/history` | – | `{deleted}` |

| GET | `nodes/{id}/members` | – | `{owner:{id,name,email}, members:[{user_id,name,email,role,inherited_from:null\|id}]}` — kişi başına en yüksek rol; `inherited_from` = üyeliğin geldiği üst klasör |
| POST | `nodes/{id}/members` | `{email, role:"viewer"\|"commenter"\|"editor"}` | 201 `{member}` (varsa rolü günceller); kullanıcı yoksa 404 `user_not_found`; sahip ya da düzenleyen; sahip üye olamaz (422 `field=email`) |
| PATCH | `nodes/{id}/members/{userId}` | `{role}` | `{member}` — doğrudan üyelik yoksa 404 |
| DELETE | `nodes/{id}/members/{userId}` | – | `{ok}` — sahip/düzenleyen; üye kendini çıkarabilir |
| GET | `shared-with-me` | – | `{nodes}` — bana doğrudan paylaşılan kökler (üst klasörü de paylaşılmış olanlar hariç), en yeni paylaşım önce |
| GET | `nodes/{id}/comments` | – | `{comments:[{id,user:{id,name},body,created_at}]}` eski önce |
| POST | `nodes/{id}/comments` | `{body}` (1–4000, düz metin) | 201 `{comment}` — yorumcu ve üstü |
| DELETE | `comments/{id}` | – | `{ok}` — yorumun sahibi ya da düğümün sahibi; diğerleri 403 |
| GET | `nodes/{id}/activity` | `limit≤200` (50) | `{activity:[{at,user:{id,name},action,detail,node:{id,name}}]}` yeni önce; klasörde alt öğelerin etkinliği de |
| GET | `storage` | `limit≤200` (50), `offset` | `{used_bytes, quota_bytes, trash_bytes, versions_bytes, files:[Node]}` — kendi dosyalarım, boyuta göre |
| GET | `home` | – | `{recent:[Node] (≤ 20), folders:[Node] (≤ 8)}` — son 30 günde açtığım/düzenlediğim dosyalar; en çok etkinlik olan klasörler |
| POST | `shortcuts` | `{target_id, parent_id?}` | 201 `{node}` — hedefte görüntüleyen, klasörde düzenleyen; ad çakışırsa `ad (2)`; kısayola kısayol 422 `field=target_id` |
| POST | `files/text` | `{parent_id?, name, content}` | 201 `{node}` — `.txt`/`.md` (uzantısız ad → `.txt`), içerik ≤ 5 MB UTF-8; aynı ad 409 `name_exists` |
| GET | `nodes/{id}/text` | – | `{content, node}` — `.txt`/`.md` ≤ 5 MB değilse 422 `not_text` |
| PUT | `nodes/{id}/text` | `{content, if_version?}` (JSON) | `{node}` — sürüm tutmazsa 409 `version_conflict` (+`node`); güncel sürümü aynı kişi son 60 sn'de oluşturduysa o sürüm güncellenir, değilse yeni sürüm; içerik aynıysa değişmez |
| POST | `nodes/{id}/copy-here` | – | 201 `{node}` — aynı klasörde `ad (kopya).uz`; o klasörde düzenleme yetkisi yoksa kendi köküme |

`modified_at`: dosyanın özgün değiştirilme/oluşturulma zamanı — ISO-8601 (`2022-03-08T15:48:25Z`) ya da milisaniye Unix zamanı
(web `File.lastModified`); dosyanın tarihi için `client` kaynağıdır (§3.1). Çözülemeyen değer 422 `field=modified_at`; 1971 öncesi
ya da gelecek yok sayılır. `relative_path` (`Tatil/Belgeler`) klasör yüklemesi içindir: eksik klasörler oluşturulur. `target_node_id`+`if_version` eşitleme
istemcileri içindir: sürüm tutmazsa dosya ezilmez, `ad (çakışan kopya YYYY-MM-DD HH.MM).uz` oluşur.

### 4.1 Arama filtreleri
- `type`: `folder`, `document` (doc, docx, odt, rtf, txt, md), `spreadsheet` (xls, xlsx, ods, csv), `presentation` (ppt, pptx, odp),
  `pdf`, `image`, `video`, `audio` (MIME öneki), `archive` (zip, 7z, rar, gz, tar), `shortcut`. Başka değer 422 `field=type`.
- `modified`: `today` · `7d` · `30d` · `this_year` · `last_year` (gün/yıl sınırları kullanıcının saat diliminde). `after`/`before`:
  `YYYY-MM-DD` (before o günü kapsar) ya da ISO-8601 an. Üçü de düğümün **tarihine** (`date` = dosyanın kendi tarihi, §3.1) bakar.
  `day`: `YYYY-MM-DD` — kendi tarihi o yerel günde olan, o gün oluşturulan **ya da** değiştirilen düğümler (uygulamalar arası
  "o günün dosyaları"). Sonuçlar klasörler önce, tarihe göre yeniden eskiye.
- `owner`: `me` (kendi düğümlerim) · `others` (bana paylaşılanlar); yoksa ikisi. `starred=1`. `in=<klasör>`: o klasörün alt ağacı.
- `q` boşken en az bir filtre gerekir; hiçbiri yoksa `{nodes:[]}`.

### 4.2 Etkinlik eylemleri
`create`, `upload` (yeni sürüm; `detail:"restore"` = sürüm geri yükleme), `edit` (metin kaydı ya da renk/açıklama; `detail` alan adları),
`rename` (`detail:"eski → yeni"`), `move` (`detail`: hedef klasör adı, kök `/`), `trash`, `restore`, `copy` (`detail`: kaynak adı),
`shortcut`, `share` (bağlantı), `member_add` / `member_update` (`detail:"e-posta (rol)"`), `member_remove`, `comment` (`detail`: ilk 100 karakter).
`open` (dosya içeriği açıldı, 10 dk'da bir) yalnız Ana sayfa önerileri içindir, etkinlik panelinde gösterilmez.
`detail` düz metindir; istemciler HTML olarak göstermez.

### 4.3 Web istemcisi (Drive eşdeğerliği arayüzü)
- Rotalar (`#/…`): `home` (W8), `files[/<id>]`, `shared` (benimle paylaşılanlar), `recent`, `starred`, `links` (bağlantılarım),
  `trash`, `storage` (W7), `search?q=&type=&modified=&after=&before=&day=&owner=&starred=1&in=` (W6), `edit/<id>` (W9),
  `day/YYYY-MM-DD` (= `search?day=`). `files/<dosya id>` dosyanın klasörünü açar ve dosyayı önizler (docs/INTEGRATION.md §2).
- Rol farkındalığı: menü, seçim çubuğu ve klasör düğmeleri düğümün `access` alanına göre gösterilir (görüntüleyen: aç/indir/
  kopyala/kısayol/yıldız/yorumları oku; yorumcu: + yorum; düzenleyen: + yükle, yeni klasör, yeniden adlandır, taşı, çöpe at,
  paylaş, bağlantıyı kopyala, renk/açıklama, yeni sürüm). Sunucu her işlemi yine kendisi denetler.
- Açılış ekranı `#/files` (Dosyalarım, kök klasör); kenar çubuğunda ilk öğe. Ana sayfa (`#/home`, önerilenler) ikinci sırada.
  Her klasör görünümünde (ve `shared`) önce **Klasörler** (kartlar), sonra **Dosyalar** (liste; araç çubuğundan ızgara) bölümü;
  sıralama (Ad/Tarih/Boyut, artan/azalan) iki bölüme birlikte uygulanır (`GET nodes?sort=name|date|size`). Sayfa değişiminde istek
  150 ms'yi aşarsa iskelet satırlar gösterilir.
- Listelerde "Tarih" sütunu dosyanın kendi tarihidir (`date`, §3.1; klasörde `updated_at`); ipucunda tam tarih ve kaynağı
  (`date_source`: "Fotoğrafın çekildiği tarih", "Cihazdaki dosya tarihi"…). Ayrıntılar panelinde Tarih + kaynak, Yüklenme
  (`created_at`) ve Son değişiklik (`updated_at`). Yükleme `modified_at` olarak `File.lastModified` gönderir.
- Video görüntüleyicide `nodes/{id}/video?quality=auto|original` ile oynatılır, poster `thumb`, `preload=metadata`: 202 iken
  "Video tarayıcı için hazırlanıyor…" gösterilir ve 5 sn'de bir yeniden sorulur; 409 ya da `<video>` öğesinin `error` olayında
  "Bu video tarayıcıda oynatılamıyor" ve "İndir" (orijinal). `video/info` `auto:"proxy"` dönerse üst çubukta **Önizleme / Orijinal**
  seçicisi çıkar (varsayılan Önizleme = 720p akış kopyası; seçim tarayıcıda hatırlanır, geçişte oynatma saniyesi korunur);
  akış kopyası hazırlanıyorsa (`proxy:"pending"`) kısa bir "Önizleme hazırlanıyor…" notu gösterilir.
  Paylaşım sayfası (`/f/`) `<video>` için `?a=video` (auto ile aynı seçim; yoksa `raw`) ve küçük resmi poster olarak kullanır.
- Kısayol (`kind:"shortcut"`) açılınca `GET nodes/{shortcut_target_id}`; 404 → "Kısayolun hedefi bulunamadı".
- Metin düzenleyici yazmayı bırakınca ~1,2 sn sonra `PUT nodes/{id}/text` (`if_version`) gönderir; 409'da kaydetmeyi durdurur.
- Kullanıcı metinleri (ad, yorum, açıklama, etkinlik ayrıntısı) her zaman `textContent` ile yazılır; `innerHTML` yalnız sabit SVG simgeleri içindir.
- Klavye: `/` ara, `Shift+F` yeni klasör, `Shift+T` metin belgesi, `U`/`I` dosya/klasör yükle, `S` yıldız, `N`/`F2` yeniden adlandır,
  `Z` taşı, `Shift+Z` kısayol, `Delete` çöp, `Ctrl+C`/`Ctrl+V` kopyala/yapıştır, `D` ayrıntılar, `?` liste.

## 5. Dosya sunumu güvenliği

- Satır içi yalnız: resimler (SVG hariç), PDF, video, ses ve düz metin türleri (`text/plain; charset=utf-8` olarak). Diğer her şey
  `Content-Disposition: attachment` ve `application/octet-stream`.
- Her dosya yanıtında `X-Content-Type-Options: nosniff`, `Content-Security-Policy: sandbox; default-src 'none'; …`,
  `Cache-Control: private`, `Referrer-Policy: no-referrer`. Range (206) ve ETag desteklenir.

## 6. İş kuyruğu ve bakım

- `preview` — küçük resim (vips → GD; ffmpeg; pdftoppm). İçerik başına bir kez; araç yoksa `skipped`. Videoda ayrıca ffprobe
  yoklaması (`video_probes`) ve akış işleri (`proxy`/`remux`, aşağıda).
- `meta` — dosyanın kendi tarihi (dates.php, §3.1). İçerik başına bir kez (`content_meta`); öncelik 4. Görüntü, video, PDF ve
  OOXML/ODF için konur; dış araçlar (exiftool, ffprobe, pdfinfo) kabuksuz, yalnız blob yoluyla, 60 sn sınırlı; araç yoksa PHP'ye düşer.
- **Video (hızlı oynatma)** — 100–200 MB'lık videoların geç açılmasının iki nedeni: (a) moov atomu dosya sonunda olan MP4/MOV
  (tarayıcı oynatmadan önce dosyanın sonunu ister), (b) evdeki sunucunun sınırlı yükleme hızı (Tailscale üzerinden).
  Tüm ffmpeg çağrıları kabuksuz (argv dizisi, yalnız blob yolu; dosya adı komuta girmez), geçici dosyaya yazılıp `rename` ile
  yerine konur; süre sınırı 6 saat, bu türlerde çalışan iş ancak 6 saat 10 dk sonra bayat sayılır (diğerleri 30 dk).
  - `remux` (öncelik 7) — tarayıcıda oynatılabilen ve moov atomu sonda olan MP4/MOV için kayıpsız kopya:
    `ffmpeg -c copy -movflags +faststart` → `derived/video/aa/<sha256>-fs.mp4` (saniyeler sürer; "original" kalite bununla anında başlar).
  - `proxy` (öncelik 8) — 720p **akış kopyası** (`nice -n 19`): libx264 `-preset veryfast -profile:v high`, `-b:v 2500k -maxrate 3000k
    -bufsize 5000k`, 2 sn'de bir anahtar kare (hızlı ileri sarma), yuv420p, kısa kenar ≤ 720 px (büyütmez, oran korunur, çift boyut),
    AAC 128k stereo, `+faststart` → `derived/video/aa/<sha256>-720.mp4`. 200 MB'lık 1080p bir video ~2,6 Mbps ile tipik olarak
    birkaç kat küçülür ve yavaş bağlantıda bile hemen oynar. Tarayıcıda oynatılabilen, kısa kenarı ≤ 720 ve bit hızı ≤ 3,5 Mbps
    olan videolar için üretilmez (gerekirse yalnız `remux`). Tarayıcıda oynatılamayan (HEVC vb.) videoların da "auto" oynatması budur.
  - `transcode` (öncelik 9) — tarayıcıda oynatılamayan videonun **tam çözünürlüklü** web kopyası (yalnız `quality=original`
    istenince): libx264 `-preset veryfast -crf 23`, en uzun kenar ≤ 1920 px, AAC 128k, `+faststart` → `derived/video/aa/<sha256>.mp4`.
    Tarayıcıların genelde oynatabildiği: MP4/MOV içinde 8 bit H.264, WebM/MKV içinde VP8/VP9/AV1; ses yok ya da AAC/MP3/Opus/Vorbis.
  - Var olan videolar: şema 5'e geçince işçi/cron bir kez kendiliğinden; elle Yönetim → "Önizlemeleri yeniden üret" ya da
    `php bin/transcode-videos.php [--dry-run]` (eksik `proxy`/`remux` işlerini koyar). Kopyalar yeniden üretilebilir, yedeğe girmez;
    blob GC siler.
- `office` — Office → PDF (soffice, 120 sn). Yalnız ağsız işçi (`ownfiles-office.service`, `PrivateNetwork=yes`) alır; genel işçi ve
  cron almaz. Ağsız olmayan süreçte dönüşüm hiç çalışmaz (geri dönüş yok).
- Tüketiciler: `bin/worker.php` (systemd `ownfiles-worker`), `bin/cron.php` (systemd timer, dakikalık).
- Şema 5'e geçişten sonra bir kez: tarih geri doldurması ve video akış işleri (`media_backfill_once`).
- Günlük bakım: çöpte 30 günü dolanlar, sürüm budama, yarım yüklemeler, eski zip'ler, blob GC, bütünlük denetimi (§7).
