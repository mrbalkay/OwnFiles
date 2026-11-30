# OwnFiles Aşama 1 — Sunucu + Web Uygulama Planı

Hazırlayan: Mehmet BALKAY

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Tailscale üzerinden çalışan, saf PHP + MySQL OwnFiles sunucusu, web arayüzü, yönetim paneli ve kurulum/yedek entegrasyonu.

**Architecture:** OwnMemories'in düzeni birebir (front controller'lı `/api/v1`, `web/includes/` çekirdeği, `setup.php`, otomatik migrasyon, MySQL iş kuyruğu). Dosya içerikleri SHA-256 adresli blob deposunda, klasör ağacı/sürümler/değişiklik akışı veritabanında.

**Tech Stack:** PHP 8.1+ (8.3 hedef), MySQL 8 / MariaDB 10.4+, PDO, saf JS, Apache 2.4, systemd, Tailscale. Dış araçlar isteğe bağlı: vips, ffmpeg, pdftoppm, soffice.

**Spec:** `docs/superpowers/specs/2026-11-30-ownfiles-design.md`

**Kaynak kod deseni:** `mrbalkay/OwnMemories` (yerel kopya `/home/user/mrbalkay/ownmemories`). "Port et" = dosyayı kopyala, `om_`→`of_`, `OM_`→`OF_`, `OwnMemories`→`OwnFiles`, çerez `om_sid`→`of_sid`, fotoğrafa özgü kodu çıkar.

## Global Constraints

- Framework/Composer yok. PHP `declare(strict_types=1)`. Tüm zamanlar UTC (`DATETIME`), JSON'da ISO-8601 `Z`.
- Diller: `tr` varsayılan + `en`; tüm arayüz metinleri `t()` ile `web/lang/{tr,en}/*.php`.
- Belgelerde "Hazırlayan: Mehmet BALKAY".
- Özet: SHA-256 (64 küçük hex). Blob yolu `blobs/aa/bb/<sha256>`; derived `derived/{thumb,pdf}/aa/<sha256>.{webp|jpg,pdf}` (içeriğe bağlı, sürümler arasında paylaşılır).
- Parça boyutu 52428800 (50 MB); yarım yükleme ömrü 48 saat.
- Çöp 30 gün; sürüm saklama: son 30 günün tümü + her zaman en son 10 (`site_settings`: `versions.keep_days`=30, `versions.keep_min`=10).
- Ad kuralları: `\ / : * ? " < > |` ve U+0000–U+001F yok; sonda nokta/boşluk yok; boş, `.`, `..` yok; `CON PRN AUX NUL COM1-9 LPT1-9` (uzantılı hali dahil, büyük/küçük harf duyarsız) yok; NFC sonrası ≤ 255 bayt.
- Ad benzersizliği: aynı `parent_id` altında çöpte olmayan düğümlerde `name_key` tekil (NFC + `MB_CASE_FOLD`).
- Hata biçimi OwnMemories ile aynı: `{"error":{"code","message",...}}`; 404 `not_found` (başkasının düğümü de), 409 `name_exists` / `version_conflict` / `offset_mismatch`, 413 `quota_exceeded`, 422 `validation_failed` + `field`, 429 `rate_limited`.
- Vhost'lar yalnız `127.0.0.1`: uygulama 8092, paylaşım 8093. Tailscale: `serve --https=8444`, `funnel --https=10000`.
- Satır içi sunulabilen türler yalnız: `image/jpeg png gif webp avif heic`, `application/pdf`, `video/*`, `audio/*`, metin türleri `text/plain; charset=utf-8` olarak. Diğer her şey `Content-Disposition: attachment`. Dosya yanıtlarında `X-Content-Type-Options: nosniff` + `Content-Security-Policy: sandbox; default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'`, `Cache-Control: private`.
- Paylaşım token'ı 22 karakter base64url (128 bit); DB'de yalnız `sha256(token)`.

## Review Focus

1. **Türkçe ve aksanlı adlar** (`Ödev.pdf` vs `ödev.pdf`, macOS'tan gelen NFD `Ö`): aynı ad sayılmalı → Task 2 testi `name_key NFD==NFC ve İ/i`.
2. **Klasörü kendi alt klasörüne taşıma**: reddedilmeli (422 `field=parent_id`) → Task 4 testi.
3. **Çöpten geri yüklerken aynı adlı yeni dosya var**: "ad (geri yüklendi)" ile gelmeli, hiçbir şey ezilmemeli → Task 4 testi.
4. **Aynı içerik iki kez yüklenip biri kalıcı silinince**: diğerinin blob'u silinmemeli (ref_count) → Task 3/5 testi.
5. **HTML/SVG yükleyip "önizle"**: asla `text/html`/`image/svg+xml` satır içi dönmemeli → Task 7 testi.

---

### Task 1: İskelet, çekirdek port, şema, test düzeni, CI

**Files:**
- Create (OwnMemories'ten port): `web/includes/{core,bootstrap,functions,i18n,layout,migrate,tools,auth,jobs}.php`, `web/{setup,login,logout,index}.php`, `web/.htaccess`, `web/api/{index.php,.htaccess}`, `web/includes/.htaccess`, `web/install/.htaccess`, `web/config/{.htaccess,.gitkeep}`, `web/router-dev.php`, `web/lang/{tr,en}/{common,auth}.php`, `web/assets/css/site.css`, `web/assets/img/{icon,favicon,logo}.svg` (yeni çizim: klasör simgesi, aynı pastel palet), `tests/{run,lib}.php`, `.github/workflows/php.yml`, `.gitignore`, `README.md`
- Create: `web/install/schema.sql`, `web/includes/api.php` (yalnız yönlendirici iskeleti + `ping`, `auth/login`, `auth/logout`, `me`)
- Test: `tests/db/SchemaTest.php`, `tests/db/AuthTest.php`, `tests/unit/FunctionsTest.php`

**Interfaces:**
- Produces: `config()`, `db()`, `db_row/db_all/db_val/db_exec/db_in`, `uuid4()`, `is_uuid()`, `now_utc()`, `storage_path()`, `t()`, `audit()`, `rate_limit()`, `csrf_verify()`, `user_create(email,password,name,isAdmin,quotaBytes)`, `current_user()`, `require_login()`, `require_admin()`, `api_token_issue()`, `api_user_from_bearer()`, `job_enqueue(type,payload,priority,delaySec)`, `job_handlers(): array` (Task 8 ve 11 eklemeler yapar), sınıflar `ApiError(status, code, message, extra)` ve `ValidationError(message, field)`, `api_dispatch()` rota tablosu, `OF_VERSION='0.1.0'`, `SCHEMA_VERSION=1`.
- `schema.sql` tabloları (InnoDB, utf8mb4_unicode_ci): `users` (id, email UNIQUE, password_hash, name, is_admin, locale, quota_bytes NULL, used_bytes BIGINT DEFAULT 0, status, created_at, updated_at), `api_tokens`, `site_settings`, `rate_limits`, `audit_log`, `jobs`, `uploads` (id CHAR(36), user_id, parent_id CHAR(36) NULL, filename, relative_path NULL, size, sha256 CHAR(64) NULL, received, on_conflict, target_node_id NULL, if_version NULL, source, created_at), `blobs` (sha256 CHAR(64) PK, size BIGINT, ref_count INT, created_at, verified_at NULL), `nodes` (id CHAR(36) PK, user_id, parent_id NULL, kind ENUM('folder','file'), name VARCHAR(255), name_key VARCHAR(255) utf8mb4_bin, current_version_id BIGINT NULL, size BIGINT, mime, is_starred, trashed_at NULL, trashed_root TINYINT, live_key VARCHAR(300) AS (IF(trashed_at IS NULL, CONCAT(COALESCE(parent_id,'root'),'/',name_key), NULL)) STORED, created_at, updated_at, version INT; UNIQUE(user_id, live_key); INDEX(user_id,parent_id)), `file_versions` (id BIGINT PK, node_id, blob_sha256, size, created_at, created_by, source), `changes` (seq BIGINT PK AUTO_INCREMENT, user_id, node_id, op, at; INDEX(user_id,seq)), `shares` (id, user_id, node_id, token_hash CHAR(64) UNIQUE, password_hash NULL, expires_at NULL, allow_download, revoked_at NULL, last_access_at NULL, access_count, created_at).

- [ ] **Step 1:** Port edilen dosyaları kopyala ve yeniden adlandır; `setup.php` sihirbazı: veritabanı, yönetici hesabı, `storage.path` (varsayılan `/srv/ownfiles`), alt klasörleri (`blobs derived uploads tmp logs sessions`) oluşturur.
- [ ] **Step 2: Testleri yaz** — `SchemaTest`: kurulum sonrası 12 tablo var, `nodes` iki çöpte-olmayan aynı `live_key` satırına izin vermez ama biri çöpteyse izin verir. `AuthTest`: OwnMemories'teki giriş/token/rate-limit testlerinin portu. `FunctionsTest`: port.
- [ ] **Step 3:** `php tests/run.php` → DB'siz ortamda unit PASS, db `skip`; CI'da (MySQL servisi) hepsi PASS.
- [ ] **Step 4:** Commit `feat: iskelet, çekirdek, şema, testler`.

### Task 2: Ad kuralları

**Files:** Create `web/includes/names.php` · Test `tests/unit/NamesTest.php`

**Interfaces:**
- Produces: `name_clean(string $name): string` (NFC'ye çevirir, doğrular; geçersizse `ValidationError('invalid_name','name')`), `name_key(string $name): string` (NFC + `mb_convert_case(MB_CASE_FOLD)`; ayrıca Türkçe `İ`→`i̇` sorununa karşı önce `İ`→`i`, `I`→`ı` değil: yalnız `İ`→`i` eşlemesi uygulanır), `name_conflict_variant(string $name, string $suffix): string` (`rapor.pdf` + `geri yüklendi` → `rapor (geri yüklendi).pdf`; varsa ` 2`, ` 3` … eklenecek biçimi çağıran dener).

- [ ] **Step 1: Testleri yaz** — geçersizler: `''`, `'.'`, `'..'`, `'a/b'`, `'a:b'`, `"a\x01"`, `'ad.'`, `'ad '`, `'CON'`, `'con.txt'`, `'LPT9.log'`, 256 baytlık ad. Geçerliler: `'Ödev.pdf'`, `'CONSOLE.txt'`, `' baştaki boşluk.txt'` (baştaki serbest). `name_key("O\u{0308}dev.pdf") === name_key("Ödev.pdf")`; `name_key('İSTANBUL') === name_key('istanbul')`; `name_conflict_variant('rapor.pdf','geri yüklendi') === 'rapor (geri yüklendi).pdf'`; uzantısız `'Notlar'` → `'Notlar (geri yüklendi)'`.
- [ ] **Step 2:** FAIL → uygula → PASS. **Step 3:** Commit `feat: Windows uyumlu ad kuralları`.

### Task 3: Blob deposu

**Files:** Create `web/includes/storage.php` · Test `tests/db/StorageTest.php`

**Interfaces:**
- Produces: `blob_path(string $sha256): string`, `blob_put(string $srcPath, string $sha256, bool $move): void` (dosyanın gerçek SHA-256'sını hesaplar, tutmazsa `ValidationError('checksum_mismatch','sha256')`; yoksa `tmp/`'ye kopyala → `fsync` → `rename`; `blobs` satırı `INSERT … ON DUPLICATE KEY UPDATE ref_count = ref_count + 1`), `blob_ref(string $sha256): void` (+1), `blob_release(string $sha256): void` (−1; dosyayı silmez — silme Task 11 GC'de), `derived_path(string $sha256, string $variant, string $ext): string`.

- [ ] **Step 1: Testler** — aynı içerik iki kez `blob_put` → tek dosya, `ref_count=2`; yanlış özet → `checksum_mismatch` ve diskte dosya yok; `blob_release` sonrası `ref_count=1`, dosya duruyor.
- [ ] **Step 2:** FAIL → uygula → PASS. **Step 3:** Commit `feat: SHA-256 blob deposu`.

### Task 4: Klasör ağacı, çöp, değişiklik akışı, kota

**Files:** Create `web/includes/nodes.php` · Test `tests/db/NodesTest.php`

**Interfaces:**
- Consumes: Task 2, 3.
- Produces (hepsi `int $userId` ile başlar, başkasının düğümü `ApiError(404)`):
  `node_get(int $u, string $id, bool $allowTrashed=false): array`, `node_json(array $row): array` (`{id,parent_id,kind,name,size,mime,is_starred,trashed_at,created_at,updated_at,version,has_preview}`),
  `node_children(int $u, ?string $parentId, string $sort='name', string $dir='asc'): array` (klasörler önce; sort `name|size|updated`),
  `node_path(int $u, string $id): array` (kökten düğüme `[{id,name}]`),
  `folder_create(int $u, ?string $parentId, string $name): array`, `folder_ensure_path(int $u, ?string $parentId, string $relPath): ?string` (yükleme klasör yolu `a/b/c` → son klasör id; var olanları kullanır),
  `node_rename(int $u, string $id, string $name, ?int $ifVersion): array`, `node_move(int $u, string $id, ?string $newParentId, ?int $ifVersion): array`, `node_copy(int $u, string $id, ?string $newParentId): array` (özyinelemeli; her sürüm değil yalnız güncel sürüm kopyalanır, `blob_ref`),
  `node_set_starred(int $u, string $id, bool $on): array`,
  `node_trash(int $u, string $id): void` (düğüm `trashed_root=1`, alt öğeler aynı `trashed_at`, `trashed_root=0`), `node_restore(int $u, string $id): array` (üst klasör çöpteyse/yoksa köke; ad çakışırsa `name_conflict_variant(…, t('files.restored_suffix'))`), `node_purge(int $u, string $id): void` (yalnız çöpteki kök; tüm sürümlerin `blob_release`'i, `used_bytes` düşer, `changes` op `delete`), `trash_list(int $u): array`, `trash_empty(int $u): int`,
  `change_record(int $u, string $nodeId, string $op): void`, `changes_since(int $u, int $cursor, int $limit=1000): array` (`{changes:[{seq,node_id,op,at,node|null}], cursor, more}`),
  `quota_check(int $u, int $addBytes): void` (aşarsa `ValidationError('quota_exceeded','size')`), `quota_add(int $u, int $bytes): void`.
- Ad çakışması → `ApiError(409,'name_exists', …, ['node_id'=>…])`; sürüm uyuşmazlığı → `ApiError(409,'version_conflict', …, ['node'=>node_json])`. Her başarılı yazma `version+1`, `updated_at`, `change_record` aynı DB işleminde.

- [ ] **Step 1: Testler** — oluştur/listele/yolu al; aynı ada (`Fatura` / `fatura`) ikinci klasör 409; klasörü kendi alt klasörüne taşıma 422 `field=parent_id`; yanlış `ifVersion` 409; başka kullanıcının id'si 404; çöpe atılan klasörün alt öğeleri listede yok, `trash_list`'te yalnız kök; geri yüklemede aynı adlı yeni dosya varsa `… (geri yüklendi)`; `node_copy` sonrası blob `ref_count` arttı ve kota düştü; `changes_since(0)` işlemleri sırayla döner, `node_purge` sonrası `op=delete` ve `node=null`.
- [ ] **Step 2:** FAIL → uygula → PASS. **Step 3:** Commit `feat: klasör ağacı, çöp, değişiklik akışı, kota`.

### Task 5: Dosyalar ve sürümler

**Files:** Create `web/includes/files.php` · Test `tests/db/FilesTest.php`

**Interfaces:**
- Consumes: Task 3, 4.
- Produces: `file_put(int $u, ?string $parentId, string $name, string $sha256, int $size, string $source, string $onConflict='version', ?string $targetNodeId=null, ?int $ifVersion=null): array` → `{status:"created"|"versioned"|"renamed", node}`. `onConflict`: `version` (aynı adlı dosya varsa yeni sürüm; içerik aynıysa sürüm eklemez, `status:"unchanged"`), `keep_both` (`ad (2).pdf`), `fail` (409). `targetNodeId` + `ifVersion` verilirse o düğüme sürüm ekler; sürüm tutmazsa çakışan kopya `name_conflict_variant(name, t('files.conflict_suffix', ['date'=>…]))` olarak oluşturulur ve `status:"conflict_copy"`.
  `file_versions(int $u, string $nodeId): array` (`[{id,size,created_at,source,is_current}]` yeni önce), `version_restore(int $u, string $nodeId, int $versionId): array` (yeni sürüm olarak), `versions_prune(int $u, ?string $nodeId=null): int` (Global Constraints'teki kural; silinen sürümlerin `blob_release` + kota), `mime_for(string $name, ?string $sniffed=null): string`.

- [ ] **Step 1: Testler** — aynı ada farklı içerik → `versioned`, 2 sürüm, kota iki sürümü sayar; aynı içerik → `unchanged`; `keep_both` → `rapor (2).pdf`; eski `ifVersion` ile → `conflict_copy`; `version_restore` 3. sürümü oluşturur; budama: 31 günlük 12 sürümden en yeni 10'u kalır, 5 günlük sürümler hep kalır; aynı blob'u kullanan iki dosyadan biri kalıcı silinince blob dosyası duruyor (Review Focus 4).
- [ ] **Step 2:** FAIL → uygula → PASS. **Step 3:** Commit `feat: dosyalar ve sürümler`.

### Task 6: Parçalı yükleme

**Files:** Create `web/includes/uploads.php` (OwnMemories portu, SHA-256) · Test `tests/db/UploadsTest.php`

**Interfaces:**
- Consumes: Task 3, 4, 5.
- Produces: `upload_start(int $u, array $b, string $source): array` — gövde `{parent_id, filename, size, sha256?, relative_path?, on_conflict?, target_node_id?, if_version?}`; `relative_path` (`Tatil/Belgeler`) varsa `folder_ensure_path` complete anında çağrılır; kota baştan denetlenir; yanıt 201 `{id, chunk_size:52428800, received:0}`. `sha256` verilir ve kullanıcının aynı klasörde aynı adlı-aynı içerikli dosyası varsa veya blob zaten varsa yanıt `{id:null, complete:{status,node}}` (içerik tekrar gönderilmez — "anında yükleme").
  `upload_chunk(string $id, int $u, int $offset, $stream): int`, `upload_received(string $id, int $u): int`, `upload_complete(string $id, int $u): array` (→ `file_put`), `uploads_cleanup(): int`.

- [ ] **Step 1: Testler** — OwnMemories `UploadsTest` portu (offset uyuşmazlığı 409, eksik 409 `incomplete`, özet tutmazsa 422) + `relative_path` klasörleri oluşturur + sunucuda olan içerikte anında tamamlanır + kota aşımı 413.
- [ ] **Step 2:** FAIL → uygula → PASS. **Step 3:** Commit `feat: parçalı yükleme`.

### Task 7: Dosya sunumu ve zip indirme

**Files:** Create `web/includes/serve.php` (port + politika), `web/includes/zip.php` · Test `tests/unit/ServeTest.php`, `tests/db/ZipTest.php`

**Interfaces:**
- Produces: `serve_plan()` / `serve_stream()` (port), `serve_headers(string $mime, string $name, bool $inlineWanted): array` (Global Constraints'teki satır içi listesi; `Content-Disposition` RFC 5987 `filename*=UTF-8''…`), `serve_file(string $path, string $mime, string $name, bool $inline): never`, `zip_build(int $u, array $nodeIds): array` → `{path, name, size}` (`tmp/zip-<uuid>.zip`, `ZipArchive` STORE, toplam > `site_settings zip.max_bytes` (4 GB) ise `ApiError(413,'zip_too_large')`; arşivde klasör yapısı korunur; 1 saat sonra cron siler).

- [ ] **Step 1: Testler** — `text/html`, `image/svg+xml`, `application/xml`, `application/javascript` → `attachment`; `text/markdown` satır içi istenince `Content-Type: text/plain; charset=utf-8`; `application/pdf` satır içi; her yanıtta `nosniff` ve `sandbox` CSP (Review Focus 5); Türkçe adlı dosyada `filename*` doğru; iki klasörlü seçimin zip'inde yollar `Belgeler/a.pdf`.
- [ ] **Step 2:** FAIL → uygula → PASS. **Step 3:** Commit `feat: güvenli dosya sunumu ve zip`.

### Task 8: Önizlemeler (iş kuyruğu)

**Files:** Create `web/includes/previews.php`, `bin/worker.php`, `bin/cron.php`, `web/cron.php` (port) · Test `tests/db/PreviewsTest.php`

**Interfaces:**
- Consumes: Task 1 `job_enqueue`, `tool_run`, `tools_detect` (araçlar: `vipsthumbnail`, `ffmpeg`, `pdftoppm`, `soffice`).
- Produces: `preview_kind(string $mime, string $name): ?string` (`image|video|pdf|office|text|null`), `preview_enqueue(string $sha256, string $mime, string $name): void` (`file_put` başarıyla bitince çağrılır; derived zaten varsa koymaz), iş `preview` handler'ı: thumb 360 px webp (resim vips; video ffmpeg 1. sn karesi; pdf `pdftoppm -f 1 -l 1 -scale-to 720`), Office → `soffice --headless --convert-to pdf` (yalnız `HOME=tmp/lo-<id>`, 120 sn zaman aşımı, `unshare -n` varsa ağsız) → `derived/pdf/…`, sonra o PDF'ten thumb. Araç yoksa iş `skipped`. `preview_status(string $sha256, string $kind): string` (`ready|pending|none`).

- [ ] **Step 1: Testler** — `preview_kind` tablosu (docx/xlsx/pptx/odt → office, md/json/csv/txt → text, heic → image); araç yoksa (`tools_override([])`) iş `skipped`, `has_preview=false`; araç varsa (CI'da `ffmpeg`/`vips` kurulu değilse `skip`) küçük resim üretilir.
- [ ] **Step 2:** FAIL → uygula → PASS. **Step 3:** Commit `feat: önizleme işleri`.

### Task 9: REST API ve sözleşme belgesi

**Files:** Modify `web/includes/api.php` · Create `docs/ARCHITECTURE.md` · Test `tests/db/ApiTest.php`

**Uçlar** (hepsi `/api/v1/`, oturum+CSRF veya Bearer):

| Metot | Yol | İşlev |
|---|---|---|
| GET | `nodes?parent=<id\|root>&sort=&dir=` | `{folder:{id,name,path[]}\|null, nodes:[…]}` |
| POST | `folders` `{parent_id,name}` | 201 `{node}` |
| GET · PATCH · DELETE | `nodes/{id}` | PATCH `{name?,parent_id?,is_starred?,if_version?}`; DELETE = çöpe |
| POST | `nodes/copy` `{ids,parent_id}` · `nodes/move` `{ids,parent_id}` · `nodes/trash` `{ids}` · `nodes/restore` `{ids}` · `nodes/purge` `{ids}` | toplu; `{done:[…], failed:[{id,code}]}` |
| GET | `nodes/{id}/content?inline=1` · `nodes/{id}/thumb` · `nodes/{id}/pdf` | dosya / önizleme (hazır değilse 202 + SVG yer tutucu) |
| GET | `nodes/{id}/versions` · POST `nodes/{id}/versions/{vid}/restore` · GET `nodes/{id}/versions/{vid}/content` | sürümler |
| POST | `zip` `{ids}` | `{download:"zip/<token>"}`; GET `zip/{token}` indirir |
| GET | `search?q=&limit=` · `starred` · `recent` · `trash` | listeler (`search`: `name_key LIKE` + aksan katlama, çöp hariç, ≤ 200) |
| POST · GET · PUT | `uploads`, `uploads/{id}`, `uploads/{id}/complete` | Task 6 |
| GET | `changes?cursor=` | Task 4 |
| GET | `usage` | `{used_bytes, quota_bytes, trash_bytes, versions_bytes}` |
| GET · POST · PATCH · DELETE | `shares`, `shares/{id}` | Task 10 |

- [ ] **Step 1: Testler** — her uç için mutlu yol + başka kullanıcı 404 + oturumda CSRF'siz POST 403; toplu uçlarda kısmi başarı.
- [ ] **Step 2:** FAIL → uygula → PASS. **Step 3:** `docs/ARCHITECTURE.md` (OwnMemories biçiminde: depo yapısı, depolama, tablolar, nesneler `Node`, `Version`, `Share`, uçlar, hata kodları). **Step 4:** Commit `feat: REST API ve sözleşme`.

### Task 10: Bağlantıyla paylaşım

**Files:** Create `web/includes/shares.php`, `web/f/index.php`, `web/f/.htaccess`, `web/f/assets/{share.css,share.js}` · Test `tests/db/SharesTest.php`

**Interfaces:**
- Produces: `share_create(int $u, string $nodeId, array $o): array` (`o`: `expires_in_days` 1/7/30/null, `password` ≥ 6 veya null, `allow_download` bool) → `{share, url}` (düz token yalnız burada), `share_list(int $u, ?string $nodeId)`, `share_update`, `share_revoke`, `share_resolve(string $token, ?string $password): array` (süresi dolmuş/iptal/çöpteki düğüm → 404; parola yanlışsa 401 `password_required`; 10 deneme/15 dk/IP), `share_json(array $row): array`. Paylaşım URL'si `site_settings share.base_url` (`https://<makine>.<tailnet>.ts.net:10000`) + `/f/<token>`.
- `web/f/index.php`: dosya paylaşımı → ad, boyut, önizleme (Task 7 politikasıyla), "İndir"; klasör paylaşımı → alt klasörlerde gezme (yalnız paylaşılan düğümün altı), dosya indirme, "Tümünü zip indir". Parola formu oturumda `share_ok[<id>]` tutar.

- [ ] **Step 1: Testler** — token DB'de düz yok; iptal/süre dolmuş/çöpteki → 404; yanlış parola 401, 11. deneme 429; klasör paylaşımında `../` ile ya da paylaşım dışı id ile erişim 404; `allow_download=false` iken içerik ucu 403.
- [ ] **Step 2:** FAIL → uygula → PASS. **Step 3:** Commit `feat: bağlantıyla paylaşım`.

### Task 11: Bakım, bütünlük denetimi, dışa aktarma

**Files:** Create `web/includes/maintenance.php`, `bin/export.php` · Modify `web/includes/jobs.php` (`maintenance_daily`) · Test `tests/db/MaintenanceTest.php`

**Interfaces:**
- Produces: `maintenance_daily(): void` → `trash_expire()` (30 gün dolan çöp kökleri `node_purge`), `versions_prune()` tüm kullanıcılar, `uploads_cleanup()`, eski zip'ler, `blobs_gc(): int` (`ref_count<=0` ve `created_at`/son bırakılma 24 saatten eski → dosya + satır silinir), `integrity_check(int $budgetSec=600): array` (`{checked, missing:[sha], size_mismatch:[sha], hash_mismatch:[sha]}`; her çalışmada `verified_at` en eski blobları SHA-256 ile yeniden doğrular — tüm depo yaklaşık 30 günde bir; sonuç `site_settings integrity.last` JSON).
  `bin/export.php --user=<email> --to=<klasör> [--node=<id>]`: güncel sürümleri klasör yapısıyla kopyalar, var olanları atlar (boyut + mtime), özet rapor yazar.

- [ ] **Step 1: Testler** — 31 günlük çöp silinir, 29 günlük kalır; GC paylaşılan blob'u silmez; diskten silinen blob `missing`'de; içeriği değiştirilen blob `hash_mismatch`'te; export klasör yapısını ve Türkçe adları korur.
- [ ] **Step 2:** FAIL → uygula → PASS. **Step 3:** Commit `feat: bakım, bütünlük denetimi, dışa aktarma`.

### Task 12: Web arayüzü

**Files:** Create `web/app/index.php`, `web/assets/app/{api.js,util.js,store.js,browser.js,upload.js,preview.js,dialogs.js,shares.js,trash.js,versions.js,main.js,app.css}`, `web/lang/{tr,en}/files.php`

Davranış (tasarım belgesi §13 taslağı):
- Sol menü: Dosyalarım, Yıldızlı, Son, Paylaşılan, Çöp, kota çubuğu. Üstte arama (300 ms gecikmeli, `search`).
- Liste/ızgara (tercih `localStorage`), sıralama, çoklu seçim (Shift/Ctrl, mobilde uzun bas), sağ tık ve ⋯ menüsü (Aç, İndir, Paylaş, Yeniden adlandır, Taşı, Kopyala, Yıldızla, Sürümler, Çöpe at), klasöre sürükle-bırak ile taşıma, ekmek kırıntısı, URL `#/folder/<id>` (geri düğmesi çalışır).
- Yükleme: düğme + sürükle-bırak; klasör bırakılırsa `webkitGetAsEntry` ile `relative_path`; önce SHA-256 (`crypto.subtle`, 50 MB'a kadar tek parça, üstünde parça parça artımlı — `hash-wasm` cdnjs `4.12.0` yoksa özet gönderilmez); 3 paralel dosya; ilerleme paneli; çakışmada sor: "Yeni sürüm olarak kaydet / İkisini de tut / Atla" ("tümüne uygula").
- Önizleyici: resim, PDF (`<iframe sandbox>` ile `content?inline=1`), Office (`pdf` ucu; hazır değilse "hazırlanıyor"), video/ses, metin (ilk 1 MB, `textContent`), önceki/sonraki ok tuşları.
- Silme/taşıma/adlandırma sonrası 10 sn "Geri al" bildirimi (ters işlemi çağırır).
- Paylaş iletişim kutusu: süre, parola, indirmeye izin, bağlantıyı kopyala, mevcut bağlantılar ve iptal.
- Sürümler paneli: liste, indir, geri yükle. Çöp: geri yükle, kalıcı sil (onay), çöpü boşalt.

- [ ] **Step 1:** Uygula. **Step 2:** `tests/e2e/smoke.mjs` (Playwright, OwnMemories deseni; `php -S` + test DB): giriş → klasör oluştur → dosya yükle → yeniden adlandır → önizle → çöpe at → geri yükle → paylaşım bağlantısı oluştur ve gizli pencerede aç. **Step 3:** Ekran görüntüsü masaüstü + 390 px mobil. **Step 4:** Commit `feat: web arayüzü`.

### Task 13: Yönetim paneli

**Files:** Create `web/admin/{_layout,index,users,jobs,system}.php`, `web/includes/admin.php` (port), `web/includes/backup_status.php`, `web/lang/{tr,en}/admin.php` · Test `tests/db/AdminTest.php`

- Genel bakış: kullanıcılar ve kullanımları, toplam/tekil depolama (tek kopya kazancı), son bütünlük denetimi (kırmızı/yeşil), disk doluluğu (≥ %85 uyarı), işçi son nabzı, yedek durumu.
- Kullanıcılar: oluştur, parola sıfırla, kota, askıya al (port).
- İşler: başarısızları yeniden dene (port). Sistem: araçlar (vips/ffmpeg/pdftoppm/soffice), "Bütünlük denetimini şimdi çalıştır", "Önizlemeleri yeniden üret".
- `backup_status(): array`: `config('backup.status_file')` (varsayılan `/var/lib/ownmemories/backup-status.json`) salt okunur; OwnMemories'teki sağlık kuralı (≤ 30 sa yeşil, 30–48 sarı, > 48 kırmızı) ve dosyanın `apps` alanında `ownfiles` yoksa sarı "OwnFiles henüz yedeğe eklenmedi".

- [ ] **Step 1: Testler** — admin olmayan 403; `backup_status` örnek JSON'larla üç renk + `apps` yok durumu. **Step 2:** FAIL → uygula → PASS. **Step 3:** Commit `feat: yönetim paneli`.

### Task 14: Kurulum ve işletim

**Files:** Create `server/install-ubuntu.sh`, `server/update.sh`, `server/apache-ownfiles.conf` (127.0.0.1:8092), `server/apache-ownfiles-share.conf` (127.0.0.1:8093, yalnız `/f/` ve `/f/assets/`, gerisi 404), `server/ownfiles-worker.service`, `server/ownfiles-cron.{service,timer}`, `server/setup-share.sh`, `docs/INSTALL.md`

- `install-ubuntu.sh` OwnMemories portu: kod `/var/www/ownfiles`, depo `/srv/ownfiles` (`OF_STORAGE`), veritabanı/kullanıcı `ownfiles`, paketler (`poppler-utils`, `libreoffice-core-nogui libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-impress-nogui` isteğe bağlı `--with-office`), Apache portları `Listen 127.0.0.1:8092/8093`, systemd birimleri, `tailscale serve --bg --https=8444 http://127.0.0.1:8092`.
- `setup-share.sh`: `tailscale funnel --bg --https=10000 http://127.0.0.1:8093`, `share.base_url`'i yazar, dışarıdan yalnız `/f/`'in açıldığını kendisi dener.
- `INSTALL.md`: kurulum, Tailscale adresleri, paylaşım, yedek (Task 15), geri yükleme senaryoları (dosya çöpte / eski sürüm / yedekten tek dosya / tüm sunucu), `bin/export.php`.

- [ ] **Step 1:** `bash -n` ve `shellcheck` (varsa) temiz. **Step 2:** Commit `feat: kurulum betikleri ve belge`.

### Task 15: Yedek entegrasyonu (OwnMemories deposunda)

**Files (mrbalkay/OwnMemories, ayrı dal ve PR):** Modify `server/backup.sh`, `server/restore.sh`, `server/lib/backup-common.sh`, `server/setup-backup.sh`, `web/includes/backup.php` (panelde uygulama listesi), `docs/INSTALL.md`, `docs/ARCHITECTURE.md` · Test `tests/backup/e2e.sh` (genişletilir)

- `backup.env`: `BACKUP_EXTRA_APPS="ownfiles:/var/www/ownfiles/web/config/config.php"` (boşsa davranış hiç değişmez).
- `backup.sh`: her ek uygulama için config'i `setpriv` ile sahibinin yetkisiyle okur ve aynı doğrulamaları yapar; `db/ownfiles.sql` dökümü; `<storage>/blobs` yollara eklenir; "blobların çoğu diskte yok" koruması uygulama başına; `MANIFEST.json` `apps:{ownfiles:{schema_version, blobs, blob_bytes}}`; durum dosyası `apps:["ownmemories","ownfiles"]`.
- `restore.sh --app ownfiles [--path <blobs/…>|--all]`; tek dosya geri yükleme `INSTALL.md`'de örnekli (`bin/export.php` ile birlikte).

- [ ] **Step 1:** `tests/backup/e2e.sh`'ye OwnFiles'lı senaryo: yedek → bir blob ve DB satırı sil → geri yükle → aynı. **Step 2:** Eski davranış (ek uygulama yok) değişmedi. **Step 3:** OwnMemories'e ayrı PR (yazma izni gerekir).
