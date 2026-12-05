# Own (Windows) Aşama 1 — Uygulama Planı

Hazırlayan: Mehmet BALKAY

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** OwnFiles için Windows masaüstü uygulaması "Own": tepsi uygulaması, tarayıcıyla giriş, Cloud Files API ile isteğe bağlı
dosyalar ve iki yönlü güvenli eşitleme, kendini güncelleme, Inno Setup kurulumu, CI + GitHub Release; sunucuda gerekli sözleşme eklemeleri.

**Spec:** `docs/superpowers/specs/2026-12-05-own-windows-design.md` (bölüm numaraları § ile buna atıftır).

**Tech Stack:** Sunucu: PHP 8.1+ / MySQL (mevcut). İstemci: .NET 10 LTS, C#, WPF, Microsoft.Data.Sqlite, Microsoft.Windows.CsWin32,
xUnit, Inno Setup 6, GitHub Actions `windows-latest`.

## Global Constraints

- Mevcut tüm özellikler çalışmaya devam eder; `php tests/run.php` her sunucu görevinden sonra yeşil
  (`OF_TEST_DB_HOST=127.0.0.1 OF_TEST_DB_PASS=root OF_TEST_DB_NAME=<db> php tests/run.php`, MySQL docker `ofdb`).
- PHP: TDD, `declare(strict_types=1)`, framework yok, arayüz metinleri `t()` ile `web/lang/{tr,en}`. Hata biçimi `{"error":{code,message,...}}`.
- .NET: `Own.Core` ve testleri Linux'ta derlenir/test edilir (`/opt/dotnet/dotnet test windows/tests/Own.Core.Tests`; SDK yoksa
  `dotnet-install.sh --channel LTS --install-dir /opt/dotnet`). `Own.CloudFiles`, `Own.App`, `Own.CloudFiles.Tests` yalnız Windows CI'da derlenir.
  Bu yüzden Windows'a özgü projeler Linux'tan **çözüm dosyası dışında** bırakılmaz ama Linux'ta `dotnet test windows/tests/Own.Core.Tests/…csproj` ile hedeflenir.
- `Own.Core` hiçbir Windows API'sine başvurmaz; platform işleri `Platform/` arayüzleri üzerinden (`ILocalFileSystem`, `IPlaceholderOps`, `ISecretStore`, `INotifier`, `IClock`).
- Nullable açık, uyarılar hata. Zaman: DB ve API'de UTC ISO-8601 `Z`; arayüzde yerel saat.
- Kullanıcı verisi asla sessizce ezilmez/kalıcı silinmez: sunucuda yalnız `nodes/trash`, `purge` çağrısı kodda **bulunmaz** (W5 testinde `grep` ile denetlenir).
- Arayüz metinleri Türkçe (`Strings.tr.resx`); belgelerde "Hazırlayan: Mehmet BALKAY".
- Commit mesajları Türkçe, sonunda:
  ```
  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01S8Q6bqawnXGZVsPwHRezYp
  ```
  `git commit -a` yok; yalnız değiştirilen dosyalar eklenir.

## Review Focus

1. **Veri kaybı yok:** karar tablosu (§5.5) satır 4, 7 (bilinmeyen uzak çocuk), 8, 10 ve toplu silme koruması — her biri için test.
2. **Tek kullanımlık giriş:** iki eşzamanlı `poll` → tam olarak bir token (S1 testi).
3. **Paylaşılan ağaç fan-out:** üye, sahibin klasörüne yapılan değişikliği `changes`'ta görür; üyelik kalkınca `unshare` + `node:null` (S2).
4. **Cursor güvenliği:** cursor ancak satırların planı DB'ye işlendikten sonra ilerler (W7 testi: işleme ortasında "çökme").
5. **Güncelleme bütünlüğü:** sha256 tutmayan kurulum dosyası asla çalıştırılmaz; daha eski sürüme "güncelleme" yok (W10).
6. **Kendi işlemlerimiz döngü yaratmaz:** uzaktan gelen taşıma yerel "taşıma" olarak yeniden yüklenmez (W7 simülasyonu, W8).

## Bağımlılıklar ve sıra

```
S1 ─┐                      W1 → W2 → W3 → W4 → W5 → W6 → W7 ─┐
S2 ─┼─ (sunucu, paralel) ──────────────────────────────────────┼─ W8 → W9 → W10 → W11 → W12
S3 ─┤                                                          │
S4 ─┤   W3 S1'in sözleşmesine, W7 S2/S3'e göre kodlar (sahte sunucuyla test; gerçek sunucu W12'de)
S5 ─┘
```

---

## Sunucu görevleri (OwnFiles PHP)

### Task S1: Masaüstü girişi (`auth/desktop/*`)

**Files:**
- Create: `web/install/migrations/007_desktop.sql` (`desktop_logins`), `web/includes/desktop.php` (giriş kısmı), `tests/db/DesktopLoginTest.php`
- Modify: `web/includes/migrate.php` (`SCHEMA_VERSION = 7`), `web/install/schema.sql` (yeni kurulum için tablo), `web/includes/core.php` (require),
  `web/includes/api.php` (rotalar), `web/includes/maintenance.php` (1 günden eski kayıtları sil), `web/assets/app/main.js` + yeni
  `web/assets/app/desktop.js` (`#/desktop-login/<code>` görünümü), `web/lang/{tr,en}/desktop.php`, `tests/db/SchemaTest.php` (tablo sayısı), `docs/ARCHITECTURE.md` (§3, §4 uç tablosu)

**Interfaces:**
- `desktop_login_start(string $deviceName, string $platform, string $ip): array` → `{poll_token, user_code, login_url, expires_in:600, interval:2}`
- `desktop_login_request(int $u, string $userCode): array` → `{device_name, platform, ip, created_at, expires_at}` (yoksa `ApiError(404)`)
- `desktop_login_decide(int $u, string $userCode, bool $approve): void`
- `desktop_login_poll(string $pollToken): array` → `[int $status, array $body]` (202/200/410)
- Rotalar: `POST auth/desktop/start` (girişsiz), `GET auth/desktop/request?user_code=` (oturum), `POST auth/desktop/approve` (oturum+CSRF; Bearer 403), `POST auth/desktop/poll` (girişsiz)
- `login_url` tabanı: `apps.ownfiles_url` → `config app.url` → varsayılan (pair.php'deki yardımcı yeniden kullanılır).

- [ ] **Step 1: Testleri yaz** (`DesktopLoginTest`): start 201 alanları ve biçimler (`poll_token` `^[A-Za-z0-9_-]{43}$`, `user_code` `^[A-HJ-NP-Z]{4}-[A-HJ-NP-Z]{4}$`, DB'de yalnız hash);
  platform `ios` → 422 `field=platform`; 11. start aynı IP'den 429; poll pending 202; approve (oturum) → poll 200 `{token,user}` ve token platformu `windows`,
  adı `device_name`; ikinci poll 410 `used`; deny → 410 `denied`; süre dolmuş (`expires_at` geçmişe çekilir) → 410 `expired` ve approve 404;
  Bearer ile approve 403; CSRF'siz approve 403; başka kullanıcı karar verilmiş kodu göremez (404); bilinmeyen poll_token 410 `expired`;
  yarış: approved satırda iki `desktop_login_poll` ardışık çağrı → biri 200, biri 410 `used` (atomik UPDATE etkilenen satır denetimi);
  denetim kayıtları (`desktop_login_start/approve/deny/use`); bakım eski satırları siler.
- [ ] **Step 2:** Testlerin kırmızı olduğunu gör → migrasyon + `desktop.php` + rotalar → yeşil.
- [ ] **Step 3:** Web görünümü: girişsizse giriş sayfasına `?next=` ile; metin "Own masaüstü uygulaması bu hesaba bağlansın mı? Cihaz: <name>" (`textContent`), IP, Onayla/Reddet, sonuç mesajları.
- [ ] **Step 4:** `php tests/run.php` tamamı yeşil; ARCHITECTURE güncelle; commit `Sunucu: masaüstü uygulaması için tarayıcıyla giriş akışı`.

### Task S2: Değişiklik akışı — paylaşılan ağaçlar, alt öğeler, `sha256`

**Files:**
- Modify: `web/includes/nodes.php` (`change_record` → `change_fanout`, `changes_since`, `node_trash`/`node_restore` alt öğe satırları, `node_json` `sha256`),
  `web/includes/drive.php` (üye ekle/çıkar/rol değiştir → `share`/`unshare`/`update` satırları), `web/includes/files.php` (Windows çakışma adı),
  `web/includes/serve.php` + `api.php` (`X-OwnFiles-Version`, `X-OwnFiles-SHA256`, içerik ETag'i), migrasyon `008_changes_subtree.sql`
  (`changes.subtree TINYINT NOT NULL DEFAULT 0`; `SCHEMA_VERSION = 8`), `docs/ARCHITECTURE.md` (`changes` satırı, Node `sha256`, op listesi)
- Test: `tests/db/ChangesFeedTest.php`

**Interfaces:**
- `change_fanout(string $nodeId, string $op, bool $subtree = false, ?int $onlyUser = null): void` — sahip + düğüm/üst zincirindeki `node_members` kullanıcıları için birer satır
- `changes_since(int $u, int $cursor, int $limit)` satırı: `{seq, node_id, op, at, subtree, node|null}`; `node` = `node_get($u, id, true)` gözünden, erişim yoksa null
- ops: `create|update|rename|move|trash|restore|delete|share|unshare`

- [ ] **Step 1: Testleri yaz:** A klasörü B'ye editor paylaşılır → B'nin akışında `share` (subtree true, node.access=editor); A alt klasörde dosya yükler →
  B'de `create`; A klasörü çöpe atar → hem A'da hem B'de klasör + her alt öğe için `trash`; geri yükler → `restore` satırları; A üyeliği kaldırır → B'de `unshare` node null;
  rol viewer'a düşer → B'de `update` node.access=viewer; klasör taşıma → tek `move` satırı subtree true; Node JSON `sha256` dosyada 64 hex, klasörde null;
  içerik yanıtında `X-OwnFiles-Version` = node.version ve ETag `"<sha256>"`; Windows token'ıyla `if_version` tutmayan yükleme → ad `… (çakışan kopya <cihaz> YYYY-MM-DD HH.MM).uz`
  (kullanıcı saat dilimi), web oturumuyla eski biçim değişmez; mevcut `ApiTest`/`DriveTest` changes beklentileri korunur.
- [ ] **Step 2:** Uygula → yeşil. Performans: fan-out üye sorgusu ata zinciri için `node_ancestors` + `node_members` IN sorgusu (tek sorgu).
- [ ] **Step 3:** `php tests/run.php` yeşil; ARCHITECTURE; commit `Sunucu: değişiklik akışı paylaşılan ağaçları ve alt öğeleri kapsıyor`.

### Task S3: `GET changes/wait` uzun yoklama

**Files:** Modify `web/includes/nodes.php` (`changes_wait`), `web/includes/api.php`, `docs/ARCHITECTURE.md` · Test `tests/db/ChangesWaitTest.php`

**Interfaces:** `changes_wait(int $u, int $cursor, int $timeout, ?callable $sleep = null): array` → `{changed, cursor}`; `$sleep` test için enjekte edilir (gerçekte `usleep(1_000_000)`).

- [ ] **Step 1: Testler:** bekleyen değişiklik varken hemen `{changed:true, cursor:max}`; yokken sahte uyku sayacıyla `timeout` tur sonra `{changed:false, cursor:N}`;
  döngünün 3. turunda başka kullanıcı paylaşılan klasöre yazınca `changed:true`; `timeout` 0/30 → 1..25'e kısılır; `cursor` negatif 422 `field=cursor`;
  oturumlu istekte `session_write_close` çağrıldığı (oturum durumu `PHP_SESSION_NONE`) doğrulanır.
- [ ] **Step 2:** Uygula (`set_time_limit`, `max_execution_time` sınırı, `connection_aborted()`); yeşil; commit `Sunucu: changes/wait uzun yoklama`.

### Task S4: Windows uygulaması dağıtımı (`desktop/update`, `desktop/download`, update.sh, yönetim sayfası, indirme sayfası)

**Files:**
- Modify/Create: `web/includes/desktop.php` (güncelleme kısmı), `bin/fetch-windows-release.php`, `server/update.sh`, `web/admin/windows.php` + `_layout.php` menüsü,
  `web/assets/app/main.js` (kullanıcı menüsü "Windows uygulamasını indir", `#/windows`), `web/lang/{tr,en}/desktop.php`, `docs/ARCHITECTURE.md`, `docs/INSTALL.md`
- Test: `tests/db/DesktopUpdateTest.php`, `tests/unit/SemVerTest.php`

**Interfaces:**
- `semver_cmp(string $a, string $b): int`, `semver_valid(string $v): bool`
- `desktop_github_token(): ?string` — `proc_open(['git','credential','fill'])`, stdin `"protocol=https\nhost=github.com\n\n"`, çıktıdan `password=`
- `desktop_fetch_latest(?callable $http = null): array` → `{version, file, sha256, size, notes}`; `$http(string $url, array $headers): array{status,body}` test için enjekte
- `desktop_update_info(string $current): ?array`; rotalar `GET desktop/update`, `GET desktop/download/{file}`

- [ ] **Step 1: Testler:** SemVer (`0.10.0 > 0.9.9`, geçersizler); sahte GitHub yanıtı (taslak/ön sürüm/`v*` olmayan etiketler atlanır, en yüksek `own-v` seçilir) →
  dosya `downloads/`'a yazılır, sha256 `latest.json` ile doğrulanır, uyuşmazsa hata ve dosya yok; eski sürüm dosyaları son 2 kalacak şekilde silinir;
  `update?current=0.1.0` → 200 alanlar, `url` `/api/v1/desktop/download/Own-Setup-x.y.z.exe`; `current` eşit/büyük → 204; `current=abc` 422;
  download: girişsiz 401, `../x` ve kalıba uymayan ad 404, var olan dosya 200 `application/octet-stream` + Range 206.
- [ ] **Step 2:** Uygula. `update.sh` sonuna `sudo -u www-data php "$DEST/bin/fetch-windows-release.php" || echo "Windows sürümü alınamadı (önemsiz)"`
  — git kimliği root'ta olabileceğinden betik `--token-from-root` için kimliği root olarak alıp ortam değişkeniyle (`OF_GITHUB_TOKEN`, komut satırında değil) geçirir.
- [ ] **Step 3:** Yönetim sayfası + web indirme sayfası (SmartScreen yönergesi). `php tests/run.php` yeşil; commit `Sunucu: Windows uygulaması güncelleme ve indirme dağıtımı`.

### Task S5: Cihazlar (token listesi ve iptali)

**Files:** Modify `web/includes/auth.php` (`devices_list`, `device_revoke`), `api.php` (`GET me/devices`, `DELETE me/devices/{id}`),
`web/admin/users.php` (kullanıcı ayrıntısında cihazlar + iptal), `web/assets/app/main.js` (Hesap menüsü → Cihazlarım), lang · Test `tests/db/DevicesTest.php`

- [ ] **Step 1: Testler:** iOS ve Windows token'ları listelenir (platform, ad, tarihler, `current` yalnız istekteki token için true); başkasının cihazını silme 404;
  silinen token ile istek 401 `invalid_token`; yönetici başka kullanıcının cihazını kaldırabilir (CSRF'li form); denetim `token_revoke`.
- [ ] **Step 2:** Uygula → yeşil; commit `Sunucu: cihazlar listesi ve token iptali`.

---

## Windows görevleri (`windows/`)

### Task W1: Çözüm iskeleti, araçlar, CI iskeleti

**Files:**
- Create: `windows/Own.sln`, `windows/Directory.Build.props` (net10.0, Nullable, TreatWarningsAsErrors, `Version` ← `version.txt`), `windows/version.txt` (`0.1.0`),
  `windows/global.json` (SDK 10.0.x, `rollForward: latestFeature`), `windows/src/Own.Core/Own.Core.csproj`, `windows/tests/Own.Core.Tests/Own.Core.Tests.csproj` (xUnit),
  `windows/src/Own.CloudFiles/Own.CloudFiles.csproj` (`net10.0-windows10.0.19041.0`, `SupportedOSPlatformVersion 10.0.17763.0`, CsWin32),
  `windows/src/Own.App/Own.App.csproj` (WPF + WinForms, `OutputType WinExe`, `ApplicationManifest` — `dpiAwareness PerMonitorV2`, `supportedOS` Win10),
  `windows/tests/Own.CloudFiles.Tests/…csproj`, `.github/workflows/windows.yml` (build + test), `windows/README.md`, `.gitignore` (bin/obj)
- Test: `Own.Core.Tests/SmokeTests.cs`

- [ ] **Step 1:** `/opt/dotnet/dotnet --version` yoksa kur (`curl -sSL https://dot.net/v1/dotnet-install.sh | bash -s -- --channel LTS --install-dir /opt/dotnet`).
- [ ] **Step 2:** Projeleri oluştur; Linux'ta `dotnet test windows/tests/Own.Core.Tests` yeşil (smoke).
- [ ] **Step 3:** `windows.yml`: `on: push/pull_request paths windows/** + .github/workflows/windows.yml, workflow_dispatch`; job `windows-latest`: setup-dotnet 10.0.x, `dotnet build windows/Own.sln -c Release`, `dotnet test`.
- [ ] **Step 4:** Commit `Windows: Own çözüm iskeleti ve CI`.

### Task W2: Ad kuralları, ad anahtarı, göz ardı kuralları, çakışma adı

**Files:** Create `Own.Core/Rules/{NameRules,NameKey,IgnoreRules,ConflictNamer}.cs` · Test `Own.Core.Tests/Rules/*Tests.cs`

**Interfaces:**
- `static class NameRules { static NameCheck Check(string name); }` → `NameCheck(bool Ok, string? Reason)` (Türkçe sebep: "sonda nokta olamaz", "ayrılmış ad: CON" …); `tests/unit/NamesTest.php` örnekleri birebir
- `static class NameKey { static string Of(string name); static string OfPath(string relPath); }` — sunucunun `name_key` işleviyle birebir: NFC + Unicode harf katlama (`MB_CASE_FOLD` eşdeğeri; `ToLowerInvariant` yetmez) ve `İ`→`i` (testli)
- `sealed class IgnoreRules { IgnoreRules(IEnumerable<string> patterns); bool IsIgnored(string relPath, bool isDir); static IReadOnlyList<string> Defaults; }`
- `static class ConflictNamer { static string Make(string name, string computer, DateTime localTime, Func<string,bool> exists); }`

- [ ] **Step 1: Testler:** §5.6'daki dört örnek birebir; çakışan ad varsa ` 2`, ` 3`; 255 bayt sınırı (çok baytlı Türkçe karakterlerle) uzantıyı korur;
  bilgisayar adında `:` → `_`; NameKey: NFD `Ö` == NFC `ö`, `İSTANBUL` == `istanbul`, `ß`; IgnoreRules: varsayılanlar (`~$rapor.docx`, `.~lock.x#`, `Thumbs.db`, `x.TMP`),
  `build/` yalnız klasör, iç içe yol.
- [ ] **Step 2:** Uygula → yeşil; commit `Windows: ad kuralları, göz ardı listesi ve çakışma adlandırma`.

### Task W3: API istemcisi ve modeller

**Files:** Create `Own.Core/Api/{ApiClient,ApiError,DesktopLogin,ServerAddress}.cs`, `Own.Core/Api/Dto/*.cs`, `Own.Core/Model/{RemoteNode,ChangeRow}.cs`,
`Own.Core/Platform/ISecretStore.cs` · Test `Own.Core.Tests/Api/*Tests.cs` (+ `FakeHandler` yardımcı)

**Interfaces:**
- `sealed class ApiClient(HttpClient http, Uri server, Func<string?> token)` metotları (hepsi `CancellationToken`):
  `PingAsync`, `MeAsync`, `UsageAsync`, `ListChildrenAsync(string? parentId)`, `GetNodeAsync(id)`, `SharedWithMeAsync`,
  `ChangesAsync(long cursor, int limit)`, `ChangesWaitAsync(long cursor, int timeout)`, `CreateFolderAsync(parentId, name)`,
  `PatchNodeAsync(id, name?, parentId?/move flag, ifVersion)`, `TrashAsync(ids)`, `UploadStartAsync(UploadStart)`, `UploadPutAsync(id, offset, Stream, bool complete)`,
  `UploadStatusAsync(id)`, `UploadCompleteAsync(id)`, `OpenContentAsync(id, long? from, long? to)` → `ContentResponse(Stream, long Length, int Version, string? Sha256)`,
  `DesktopUpdateAsync(string current)`, `DownloadAsync(string relativeUrl, Stream dest, IProgress<long>)`
- `ApiError : Exception { int Status; string Code; string? Field; JsonElement? Extra; }`; ağ hataları `ServerUnreachableException` ("Sunucuya ulaşılamıyor. Tailscale bağlı mı?")
- `sealed class DesktopLogin(ApiClient api) { Task<LoginStart> StartAsync(string device); Task<LoginResult> PollUntilDoneAsync(LoginStart s, CancellationToken) }` — `LoginResult` = Approved(token,user) | Denied | Expired | Used
- `ServerAddress.Parse(string)` — yalnız https (+ `--dev` bayrağıyla `http://localhost`), sondaki `/` atılır; `IsSameOrigin(Uri)` (login_url denetimi)

- [ ] **Step 1: Testler** (sahte handler): Bearer başlığı; hata gövdesi → `ApiError(409,"version_conflict")`; `HttpRequestException`/zaman aşımı → `ServerUnreachableException`;
  `changes` satırında `node:null` ve `subtree`; upload dedupe 200 `{id:null, complete}`; Range başlığı ve `X-OwnFiles-Version` okunması; DesktopLogin: 202,202,200 → Approved;
  410 denied/expired/used eşlemesi; `login_url` başka köke işaret ediyorsa reddedilir; ServerAddress `http://x` reddi.
- [ ] **Step 2:** Uygula (System.Text.Json kaynak üreteci `OwnJsonContext`, snake_case); yeşil; commit `Windows: OwnFiles API istemcisi ve masaüstü girişi`.

### Task W4: Durum veritabanı ve günlük (journal)

**Files:** Create `Own.Core/State/{StateStore,Schema.sql,Journal}.cs`, `Own.Core/Model/{SyncItem,SyncState}.cs` · Test `Own.Core.Tests/State/*Tests.cs`

**Interfaces:**
- `sealed class StateStore : IDisposable { static StateStore Open(string path); SyncItem? ByNode(string id); SyncItem? ByPathKey(string key); SyncItem? ByFileId(string fid);
  IEnumerable<SyncItem> Children(string? parentId); IEnumerable<SyncItem> All(); void Upsert(SyncItem); void Delete(string nodeId); long Cursor {get;set;};
  string? Meta(string k); void SetMeta(string k, string v); void InTransaction(Action); void AddActivity(Activity); IReadOnlyList<Activity> RecentActivity(int n) }`
- `sealed class Journal(StateStore) { long Plan(OpKind, string? nodeId, string relPath, object payload); void Running(long id); void Update(long id, object payload); void Done(long id); void Fail(long id, string err); IEnumerable<JournalOp> Unfinished(); }`
- `enum SyncState { Placeholder, Synced, Hydrating, LocalNew, LocalModified, Uploading, Downloading, Moving, Trashing, LocalRemoving, Conflict, Error, ReadonlyBlocked }`

- [ ] **Step 1: Testler:** şema oluşturma + sürüm; `path_key` tekilliği (NFD/NFC ve büyük/küçük harf aynı yol çakışır); işlem geri alma (transaction içinde istisna → değişiklik yok);
  "çökme": WAL açıkken bağlantıyı dispose etmeden dosyayı yeniden aç → son commit'li durum; Journal `Unfinished` yalnız planned/running; etkinlik 200 ile sınırlı.
- [ ] **Step 2:** Uygula (WAL, `synchronous=FULL`, `foreign_keys=ON`); yeşil; commit `Windows: yerel durum veritabanı ve işlem günlüğü`.

### Task W5: Planlayıcı — karar tablosu (saf mantık)

**Files:** Create `Own.Core/Sync/{Planner,PlanInput,SyncAction,PathMap}.cs` · Test `Own.Core.Tests/Sync/PlannerTests.cs`, `Own.Core.Tests/Sync/NoPurgeTests.cs`

**Interfaces:**
- `record LocalObs(string RelPath, bool IsDir, long Size, long MtimeUtcTicks, string? FileId, string? Sha256Lazy, bool Exists, bool Pinned, bool Hydrated)`
- `record RemoteObs(RemoteNode? Node, bool Gone)` ; `record PlanInput(SyncItem? Base, LocalObs? Local, RemoteObs? Remote, PlanContext Ctx)`
  (`PlanContext`: makine adı, yerel saat, `Func<string,bool> NameTaken`, salt okunur ağaç bilgisi, bilinmeyen uzak çocuk sorgusu)
- `static class Planner { static IReadOnlyList<SyncAction> Plan(PlanInput); static IReadOnlyList<SyncAction> Order(IEnumerable<SyncAction>); }`
- `abstract record SyncAction` alt türleri: `Upload(relPath, parentId?, targetNodeId?, ifVersion?)`, `CreateRemoteFolder`, `PatchRemote(nodeId, name?, parentId?, ifVersion)`,
  `TrashRemote(nodeId)`, `CreatePlaceholder(node, relPath)`, `UpdatePlaceholder(node)`, `Download(node, relPath)`, `MoveLocal(from,to)`, `RemoveLocal(relPath)`,
  `RenameLocalForConflict(from, to)`, `BindExisting(nodeId, relPath)`, `UpdateBase(...)`, `MarkReadonlyBlocked`, `SetReadOnlyAttr`, `AskMassDelete(n)`, `Noop`
- `PathMap`: `node_id` ağacından göreli yol üretimi; "Benimle paylaşılanlar" sanal kökü ve ad çakışması ayrımı (§5.7)

- [ ] **Step 1: Testler — §5.5 tablosunun 20 satırının her biri için en az bir test**, adı `Row04_BothModified_DifferentContent_ConflictCopyLocal` biçiminde;
  ek: satır 4 aynı içerik → yalnız `UpdateBase`; satır 7 bilinmeyen uzak çocuk → `TrashRemote` **yok**, `CreatePlaceholder`; satır 9 klasörde eşit olmayan çocuk → 10;
  sıra kuralları (a)–(d); toplu silme eşiği (%30 / 500) → `AskMassDelete`; `NoPurgeTests`: `Own.Core` derlemesinde "purge" geçen API çağrısı olmadığını yansıma + kaynak taramasıyla doğrula.
- [ ] **Step 2:** Uygula (saf; G/Ç yok); yeşil; commit `Windows: eşitleme karar tablosu (planlayıcı)`.

### Task W6: Aktarımlar — yükleme, indirme, bant sınırı, yeniden deneme

**Files:** Create `Own.Core/Transfer/{Uploader,Downloader,Throttle,Hashing}.cs`, `Own.Core/Sync/RetryPolicy.cs` · Test `Own.Core.Tests/Transfer/*Tests.cs`

**Interfaces:**
- `sealed class Uploader(ApiClient api, Journal j, Throttle t) { Task<UploadOutcome> UploadAsync(UploadRequest r, IProgress<long>, CancellationToken) }`
  `UploadRequest(string LocalPath, string FileName, long Size, DateTime MtimeUtc, string? ParentId, string? TargetNodeId, int? IfVersion, string OnConflict, long? JournalId)`;
  `UploadOutcome(string Status, RemoteNode Node)` — `Status` ∈ created|versioned|unchanged|renamed|conflict_copy
- `sealed class Downloader(ApiClient api, Throttle t) { Task<DownloadOutcome> DownloadAsync(RemoteNode n, string tempPath, IProgress<long>, CancellationToken) }` — Range ile devam, sha256 doğrulama
- `sealed class Throttle(Func<long> bytesPerSec) { ValueTask WaitAsync(int bytes, CancellationToken) }` (0 = sınırsız; ayar canlı değişir)
- `static class RetryPolicy { static TimeSpan Next(int attempts, Random rnd); static bool IsTransient(Exception) }`

- [ ] **Step 1: Testler:** dedupe (POST 200 → PUT yok); 120 MB'lık sanal dosya → 3 parça, son parçada `complete=1`; parça 2'de bağlantı kopar → yeniden `GET uploads/{id}` `received`'den devam
  (journal'dan `upload_id` okunarak, yeni süreçte); `offset_mismatch` 409 → `received`; 404 (süresi dolmuş) → baştan yeni yükleme; hash sırasında dosya değişirse `FileChangedDuringUpload`;
  `modified_at` mtime ISO `Z`; indirme kesilip Range ile devam; sha256 uyuşmazlığı → geçici dosya silinir, hata; Throttle 100 KB/sn'de 300 KB ≈ 3 sn (sahte saat);
  RetryPolicy 5 sn → 15 dk tavan, ±%20.
- [ ] **Step 2:** Uygula; yeşil; commit `Windows: sürdürülebilir parçalı yükleme ve indirme`.

### Task W7: Eşitleme motoru — uzak akış, yerel tarama, uzlaştırma, yürütme, simülasyon

**Files:** Create `Own.Core/Sync/{SyncEngine,RemoteFeed,LocalScanner,Reconciler,Executor,SharedWithMe,SyncStatus}.cs`,
`Own.Core/Platform/{ILocalFileSystem,IPlaceholderOps,INotifier,IClock}.cs` · Test `Own.Core.Tests/Sync/{RemoteFeedTests,ReconcilerTests,EngineTests,SimulationTests}.cs`,
`Own.Core.Tests/Fakes/{MemoryFileSystem,FakeServer,FakePlaceholderOps}.cs`

**Interfaces:**
- `interface ILocalFileSystem { IEnumerable<LocalObs> Scan(string root); LocalObs? Stat(string rel); Stream OpenRead(string rel); void Move(string from, string to); void Delete(string rel); void CreateDir(string rel); void ReplaceFromTemp(string temp, string rel); string TempPath(); }`
- `interface IPlaceholderOps { void Create(string parentRel, IEnumerable<RemoteNode>); void Update(string rel, RemoteNode n, bool dehydrate); void Convert(string rel, RemoteNode n); void SetInSync(string rel, bool inSync); void SetReadOnly(string rel, bool ro); void Hydrate(string rel); void Dehydrate(string rel); }`
- `sealed class SyncEngine { SyncEngine(ApiClient, StateStore, ILocalFileSystem, IPlaceholderOps, INotifier, IClock, SyncOptions); Task RunAsync(CancellationToken); void Post(SyncTrigger); IObservable<SyncStatus> Status; void Pause(); void Resume(); }`
- `SyncTrigger`: `RemoteChanged`, `LocalChanged(relPath)`, `LocalDeleted(relPath)`, `LocalRenamed(from,to)`, `PinChanged(relPath)`, `FullScan`, `UserSyncNow`
- `sealed class RemoteFeed(ApiClient, StateStore) { Task<IReadOnlyList<ChangeRow>> PullAsync(); Task<bool> WaitAsync(CancellationToken); }` — cursor commit'i `CommitCursor(long)` motor tarafından, satırlar işlendikten sonra
- `SyncStatus(EngineState State, int Pending, long BytesDone, long BytesTotal, string? LastError)`; `EngineState` = Idle | Syncing | Paused | Offline | Error | SignedOut

- [ ] **Step 1: RemoteFeed testleri:** cursor yalnız `CommitCursor` sonrası kalıcı; `more:true` sayfalama; aynı düğüm için birden çok satır → son durum; `subtree` → alt ağaç yeniden dökümü; ilk eşitleme ağaç dökümü + sonra changes.
- [ ] **Step 2: Reconciler testleri** (bellek içi FS + sahte sunucu): açılışta DB×disk×sunucu; FileId ile taşıma tespiti; mtime değişti ama içerik aynı → yükleme yok; sunucu cursor'ı geride (DB geri yüklendi) → tam döküm, hiçbir şey silinmez.
- [ ] **Step 3: Engine testleri:** duraklatmada tetikler birikir, devamda tek uzlaştırma; 401 → `SignedOut`, yerel dosyalar dokunulmaz; 413 → yüklemeler durur, indirmeler sürer; çakışma bildirimleri; kendi taşıma işlemimiz `LocalRenamed` tetiği üretse bile (SelfOps) PATCH gönderilmez;
  "Benimle paylaşılanlar" sanal klasörüne konan dosya yüklenmez (`error`); viewer ağacında değişiklik → `ReadonlyBlocked`; çökme: işlem ortasında motor iptal → yeni motor journal'dan sürdürür, çift yükleme yok.
- [ ] **Step 4: SimulationTests:** tohumlu rastgele 200 adım, iki istemci + sunucu; değişmezler: (i) her yerel yazımın içeriği sonunda sunucuda bir sürüm ya da çakışma kopyası olarak var; (ii) sakin duruma gelince iki istemci ağacı = sunucu ağacı; (iii) `purge` çağrısı 0. 20 tohum CI'da.
- [ ] **Step 5:** Uygula; Linux'ta tüm Core testleri yeşil; commit `Windows: eşitleme motoru, uzlaştırma ve simülasyon testleri`.

### Task W8: Cloud Files katmanı (yalnız Windows)

**Files:** Create `Own.CloudFiles/{NativeMethods.txt,SyncRootRegistrar,CfProvider,PlaceholderOps,LocalWatcher,WindowsFileSystem,NavigationPane,DpapiSecretStore,FileIdentity}.cs`
· Test `Own.CloudFiles.Tests/{RegistrarTests,PlaceholderTests,HydrationTests,WatcherTests,NavigationPaneTests,DpapiTests}.cs`

**Interfaces:**
- `NativeMethods.txt`: `CfRegisterSyncRoot CfUnregisterSyncRoot CfConnectSyncRoot CfDisconnectSyncRoot CfExecute CfReportProviderProgress CfCreatePlaceholders
  CfConvertToPlaceholder CfUpdatePlaceholder CfRevertPlaceholder CfSetInSyncState CfSetPinState CfHydratePlaceholder CfDehydratePlaceholder CfGetPlaceholderInfo
  CfGetPlaceholderStateFromFindData CfOpenFileWithOplock CfCloseHandle CfGetWin32HandleFromProtectedHandle CfReportSyncStatus ReadDirectoryChangesW
  GetFileInformationByHandleEx MoveFileEx ReplaceFile CreateFile` (+ ilgili yapı/sabitler)
- `sealed class SyncRootRegistrar { Task<RegistrationResult> EnsureAsync(SyncRootConfig c); Task UnregisterAsync(SyncRootConfig c, bool removeDehydrated); }` — önce `StorageProviderSyncRootManager.Register`, `COMException`'da yedek (`CfRegisterSyncRoot` + §4.2 anahtarları); `RegistrationResult.Method` = WinRt | Win32Fallback
- `sealed class CfProvider : IDisposable { CfProvider(string root, Func<string, FetchRequest, Task> onFetch, Action<SyncTrigger> post); void Connect(); }` — FETCH_DATA/CANCEL/NOTIFY_* (§4.4–4.6)
- `FileIdentity.Encode(nodeId, version)` / `Decode(ReadOnlySpan<byte>)`
- `sealed class DpapiSecretStore : ISecretStore` (`ProtectedData`, `CurrentUser`, ek entropi sabit "Own.v1")

- [ ] **Step 1 (keşif, sahibin makinesinde değil CI'da):** `RegistrarTests` — geçici klasörde `EnsureAsync` → `StorageProviderSyncRootManager.GetSyncRootInformationForFolder` kaydı döndürür, `Method` günlüğe yazılır;
  gezinti bölmesi girişi WinRT yolunda kendiliğinden oluşuyor mu (`HKCU\…\Desktop\NameSpace` altında `DisplayNameResource`'u "OwnFiles" olan CLSID) denetlenir ve sonuç `docs`'a not edilir;
  `UnregisterAsync` sonrası kayıt ve anahtarlar yok. (Runner yönetici olduğundan HKLM yazımı orada başarılı olur; kullanıcı makinesindeki davranış W12 elle doğrulama listesinde.)
- [ ] **Step 2: Placeholder/Hydration testleri:** sahte `onFetch` ile 10 MB'lık yer tutucu → `File.ReadAllBytes` içeriği eşit, ilerleme raporu çağrıldı, 4096 hizası;
  `Dehydrate` sonra `FILE_ATTRIBUTE_RECALL_ON_DATA_ACCESS`; `SetInSync(false)` → `CfGetPlaceholderInfo` NOT_IN_SYNC; READONLY özniteliği; pin özniteliği değişimi → `PinChanged` tetiği.
- [ ] **Step 3: Watcher testleri:** oluştur/değiştir/ad değiştir/sil olayları 2 sn geri tepmeyle tek tetik; `.own-tmp` ve göz ardı kalıpları tetik üretmez; tampon taşması → `FullScan`.
- [ ] **Step 4: DPAPI** gidiş-dönüş; başka entropiyle çözülemez.
- [ ] **Step 5:** Windows CI yeşil; commit `Windows: Cloud Files eşitleme kökü, yer tutucular ve hidrasyon`.

### Task W9: Tepsi uygulaması ve pencereler

**Files:** Create `Own.App/{App.xaml,App.xaml.cs,TrayIcon.cs,SingleInstance.cs,AutoStart.cs,Notifier.cs,AppHost.cs}`, `Views/{MainWindow,SettingsWindow,LoginWindow}.xaml(.cs)`,
`ViewModels/*.cs`, `Strings.tr.resx`, `Assets/own.ico` (+ durum simgeleri `own-sync.ico`, `own-pause.ico`, `own-error.ico`), `Settings/AppSettings.cs` (`%LOCALAPPDATA%\Own\settings.json`)
· Test: ViewModel mantığı `Own.Core`'a yakın tutulur; `Own.Core.Tests/App/SettingsTests.cs` (ayar JSON gidiş-dönüş, varsayılan klasör `%USERPROFILE%\OwnFiles`, varsayılan sunucu)

**Interfaces:**
- `SingleInstance.TryAcquire(out IDisposable)` (Mutex `Local\Own.SingleInstance`); ikinci örnek adlandırılmış kanal `Own.Activate` ile ilkini öne getirir ve çıkar
- Komut satırı: `--background` (pencere açmadan tepsi), `--updated`, `--unregister` (kaldırıcı: kayıt/anahtar temizliği, sonra çık), `--dev` (http localhost izni)
- `AppHost`: giriş durumu → `SyncEngine` + `CfProvider` + `SyncRootRegistrar` yaşam döngüsü; motor istisnasında yeniden başlatma (≤ 3/dk)

- [ ] **Step 1:** Tepsi menüsü ve simge durumları (§8), Durum penceresi (hesap, kota, durum, etkinlik, hatalar), Ayarlar (§8), Giriş penceresi (§3.1; kod büyük, geri sayım, "Tailscale bağlı mı?").
- [ ] **Step 2:** Hesaptan çık akışı (onay → motor dur → kök kaydı kaldır → token sil). Klasör değiştir akışı.
- [ ] **Step 3:** Windows CI'da `dotnet build` + `SettingsTests` yeşil; commit `Windows: Own tepsi uygulaması, durum ve ayar pencereleri`.

### Task W10: Kendini güncelleme

**Files:** Create `Own.Core/Update/{SemVer,UpdateChecker}.cs`, `Own.App/UpdateService.cs` · Test `Own.Core.Tests/Update/*Tests.cs`

**Interfaces:**
- `readonly record struct SemVer(int Major, int Minor, int Patch) : IComparable<SemVer> { static bool TryParse(string, out SemVer) }`
- `sealed class UpdateChecker(ApiClient api, string current, string downloadDir) { Task<UpdateReady?> CheckAndDownloadAsync(CancellationToken) }` — 204 → null; sürüm ≤ current → null; boyut/sha256 uyuşmazlığı → dosya silinir, null + hata günlüğü
- `UpdateService` (App): 60 sn gecikme + 6 sa zamanlayıcı, motor boşta bekleme (≤ 30 dk), `ProcessStartInfo` + `ArgumentList` (`/VERYSILENT /SUPPRESSMSGBOXES /NORESTART /CLOSEAPPLICATIONS /LAUNCHAFTER=1`), `UseShellExecute=false`

- [ ] **Step 1: Testler:** SemVer karşılaştırma; 204; daha eski/eşit sürüm reddi; sha256 uyuşmazlığı → dosya yok; başarılı indirme → doğru yol ve sha; indirme yarıda kesilirse kısmi dosya silinir.
- [ ] **Step 2:** Uygula; commit `Windows: kendini güncelleme (OTA)`.

### Task W11: Kurulum ve yayın

**Files:** Create `windows/installer/own.iss`, `windows/installer/latest-json.ps1` (latest.json üretir), Modify `.github/workflows/windows.yml` (publish, iscc, release)

- [ ] **Step 1:** `own.iss` (§11): `PrivilegesRequired=lowest`, `{localappdata}\Programs\Own`, Türkçe, Başlat menüsü kısayolu, "Windows ile başlat" görevi (varsayılan işaretli → `HKCU\…\Run`),
  `[Run]` ilk kurulumda ve `/LAUNCHAFTER=1` ile `Own.exe --background --updated`, `[UninstallRun] Own.exe --unregister`, `CloseApplications=yes`.
- [ ] **Step 2:** CI: `dotnet publish -r win-x64 --self-contained` → `iscc /DVersion=$v` → artefakt; `main` push'unda `own-v$v` etiketi yoksa `gh release create own-v$v Own-Setup-$v.exe latest.json --title "Own $v" --notes-file notes.md`.
  `latest.json` = `{version, sha256 (küçük hex), notes}`.
- [ ] **Step 3:** PR derlemesinde kurulum artefaktı üretildiğini doğrula; commit `Windows: Inno Setup kurulumu ve GitHub Release yayını`.

### Task W12: Sunucuyla entegrasyon testleri, belgeler, elle doğrulama listesi

**Files:** Create `Own.Core.Tests/Server/*Tests.cs` (`[Trait("Category","Server")]`, `OWN_TEST_SERVER` yoksa atlanır), Modify `.github/workflows/windows.yml` (PHP+MySQL kurulumu, `php -S`),
`docs/ARCHITECTURE.md` (Windows istemcisi bölümü: dizin, eşitleme sözleşmesi özeti), `docs/INSTALL.md` (Windows uygulamasını kurma, SmartScreen), `README.md`, `windows/README.md` (geliştirme, test, elle doğrulama listesi)

- [ ] **Step 1: Server testleri:** masaüstü girişi uçtan uca (test yardımcı uç ya da doğrudan DB ile onay — test ortamında `OF_TEST_MODE` ile açılan `POST test/desktop-approve`; üretimde 404);
  yükle → changes'ta gör → başka "istemci" ile çakışma → `conflict_copy`; paylaşılan klasörde editor/viewer; changes/wait 25 sn'den önce döner.
- [ ] **Step 2:** CI'da `shivammathur/setup-php@v2` (8.3; pdo_mysql, intl, mbstring, gd), MySQL 8 (`ankane/setup-mysql@v1`), `php tests/run.php` ile şema, `php -S 127.0.0.1:8099 -t web web/router-dev.php &`, `dotnet test --filter Category=Server`.
- [ ] **Step 3:** Elle doğrulama listesi (`windows/README.md`): kurulum (SmartScreen), tarayıcıyla giriş, Gezgin'de "OwnFiles" girişi (yönetici olmayan hesapta WinRT kaydının gezinti girişini oluşturduğu ya da yedek yolun çalıştığı),
  yer tutucu açma ilerlemesi, Yer aç / Her zaman tut, Word açıkken uzak güncelleme, iki bilgisayarda aynı dosyayı düzenleme (çakışma kopyası adı), Tailscale kapalı mesajı, uyku sonrası devam, güncelleme.
- [ ] **Step 4:** Tüm testler yeşil (Linux Core, Windows CI, PHP); commit `Windows: sunucu entegrasyon testleri ve belgeler`.

---

## Teslim ölçütü (Aşama 1)

- `php tests/run.php` yeşil; Linux'ta `dotnet test windows/tests/Own.Core.Tests` yeşil; `windows.yml` (build, Core + CloudFiles testleri, Server testleri, kurulum) yeşil.
- `main`'e birleşince GitHub Release `own-v0.1.0` + `Own-Setup-0.1.0.exe` + `latest.json`; sunucuda `update.sh` sonrası Yönetim → Windows uygulaması sürümü gösterir,
  web menüsünden indirilebilir, uygulama `desktop/update` ile sonraki sürümü kendisi kurar.
