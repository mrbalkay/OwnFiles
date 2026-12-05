# Own — Windows Masaüstü Uygulaması (OwnFiles Eşitleme İstemcisi) Tasarımı

Hazırlayan: Mehmet BALKAY
Tarih: 2026-12-05 · Durum: Sahip onayladı (yaklaşım A: C#/.NET + Windows Cloud Files API, üç aşama; "Önerilerine %100 katılıyorum. Devam et.")

Temel sözleşme `docs/ARCHITECTURE.md`, uygulamalar arası kurallar `docs/INTEGRATION.md`; bu belge onları genişletir.
Uygulama planı: `docs/superpowers/plans/2026-12-05-own-windows-phase1.md`.

## 1. Amaç ve ürün

**Own**, sahibin kendi sunucusundaki OwnFiles (sonra OwnMemories) için **tek** Windows masaüstü uygulamasıdır: sistem
tepsisinde çalışır, bir durum/ayar penceresi vardır. Hedef, dosya eşitlemede **Nextcloud masaüstü istemcisiyle eşdeğerlik**:

- Gezgin'de gezinti bölmesinde **OwnFiles** girişi; tüm uzak ağaç yer tutucu (placeholder) olarak görünür, açılınca iner
  ("isteğe bağlı dosyalar", OneDrive/Nextcloud'un kullandığı Windows **Cloud Files API** mekanizması).
- "Yer aç" (dehydrate) ve "Bu cihazda her zaman tut" (pin) Gezgin menüsünden çalışır; durum simgeleri (eşit / eşitleniyor / hata).
- İki yönlü, güvenli eşitleme: hiçbir koşulda kullanıcı verisi sessizce ezilmez ya da kalıcı silinmez.

Arayüz dili Türkçe. Kod OwnFiles deposunda `windows/` altında yaşar.

### Aşamalar

| Aşama | Kapsam |
|---|---|
| **P1** (bu çalışma) | Tepsi uygulaması, tarayıcıyla giriş, Cloud Files eşitleme motoru (iki yönlü), çakışmalar, "Benimle paylaşılanlar", kendini güncelleme, Inno Setup kurulumu, CI + GitHub Release |
| P2 | Gezgin sağ tık menüsü: Paylaş (bağlantı/kişi), Sürümler, Web'de aç; seçmeli eşitleme (klasörü hariç tut = `CF_PIN_STATE_EXCLUDED`) |
| P3 | OwnMemories sanal klasörü (küçük resimli yer tutucular, Gezgin küçük resim sağlayıcısı), fotoğrafların otomatik yüklenmesi (Kamera/Resimler klasörü izleme) |

## 2. Mimari

```
┌──────────────────────────────── Windows (kullanıcı oturumu, yönetici yetkisi yok) ───────────────────────────────┐
│                                                                                                                  │
│  Own.exe (tek süreç, tek örnek: adlandırılmış Mutex "Local\Own.SingleInstance" + adlandırılmış kanal)            │
│  ┌───────────────────────────── Own.App (WPF, net10.0-windows) ──────────────────────────────┐                   │
│  │ Tepsi simgesi (WinForms NotifyIcon) · Durum penceresi · Ayarlar · Giriş akışı · Bildirimler│                   │
│  │ UpdateService (6 saatte bir) · AutoStart (HKCU\…\Run)                                      │                   │
│  └───────────────▲──────────────────────────────────────────────────────▲─────────────────────┘                   │
│                  │ SyncStatus olayları (IObservable)                    │ komutlar (duraklat, devam, şimdi eşitle) │
│  ┌───────────────┴──────────── Own.CloudFiles (Windows'a özgü) ──────────┴──────────────────────┐                 │
│  │ SyncRootRegistrar (StorageProviderSyncRootManager / CfRegisterSyncRoot + kayıt defteri)       │                 │
│  │ CfProvider: CfConnectSyncRoot geri çağrıları (FETCH_DATA, CANCEL_FETCH_DATA, NOTIFY_DELETE,  │                 │
│  │   NOTIFY_RENAME, NOTIFY_DEHYDRATE, NOTIFY_FILE_CLOSE_COMPLETION) · PlaceholderOps             │                 │
│  │ LocalWatcher (ReadDirectoryChangesW: ad/boyut/zaman/öznitelik) · WindowsFileSystem : IFileSystem│                │
│  └───────────────▲──────────────────────────────────────────────────────────────────────────────┘                 │
│                  │ ILocalFileSystem / IPlaceholderOps arayüzleri                                                   │
│  ┌───────────────┴──────────── Own.Core (net10.0, platformdan bağımsız, saf mantık + G/Ç soyutlaması) ──────┐     │
│  │ ApiClient (HttpClient, Bearer) · Models (Node, Change…) · StateStore (SQLite) · Journal                   │     │
│  │ RemoteFeed (changes + changes/wait) · LocalScanner · Planner (karar tablosu, saf) · Executor (işlem kuyruğu)│    │
│  │ Uploader (parçalı, sürdürülebilir) · Downloader (Range) · ConflictNamer · NameRules · IgnoreRules          │     │
│  │ Throttle (bant genişliği) · RetryPolicy · UpdateChecker (sürüm karşılaştırma, sha256)                      │     │
│  └──────────────────────────────────────────────────────────────▲───────────────────────────────────────────┘     │
│                                                                 │ HTTPS (TLS 1.2+, Tailscale)                       │
└─────────────────────────────────────────────────────────────────┼──────────────────────────────────────────────────┘
                                                                  ▼
                      OwnFiles sunucusu (PHP + MySQL) https://balkays.taild9431e.ts.net:8444/api/v1/…
                      auth/desktop/* · changes · changes/wait · nodes · uploads · desktop/update · desktop/download
```

### 2.1 Çözüm düzeni (`windows/`)

```
windows/
  Own.sln
  Directory.Build.props          ortak: LangVersion latest, Nullable enable, TreatWarningsAsErrors, sürüm (OwnVersion)
  version.txt                    x.y.z — tek doğruluk kaynağı (CI etiketi own-vX.Y.Z bundan)
  src/
    Own.Core/                    net10.0 — platformdan bağımsız; Linux'ta derlenir ve test edilir
      Api/        ApiClient.cs, ApiError.cs, DesktopLogin.cs, Dto/*.cs (System.Text.Json kaynak üreteci)
      Model/      RemoteNode.cs, ChangeRow.cs, LocalEntry.cs, SyncItem.cs, SyncState.cs
      State/      StateStore.cs (Microsoft.Data.Sqlite), Schema.sql (gömülü), Journal.cs
      Sync/       Planner.cs (saf karar tablosu), Reconciler.cs (tam tarama karşılaştırması), Executor.cs,
                  RemoteFeed.cs, SyncEngine.cs (orkestrasyon), PathMap.cs, SharedWithMe.cs
      Transfer/   Uploader.cs, Downloader.cs, Throttle.cs, Hashing.cs
      Rules/      NameRules.cs (sunucu ad kurallarının birebir kopyası), NameKey.cs (NFC + harf katlama), IgnoreRules.cs,
                  ConflictNamer.cs
      Platform/   ILocalFileSystem.cs, IPlaceholderOps.cs, IClock.cs, ISecretStore.cs, INotifier.cs (arayüzler)
      Update/     UpdateChecker.cs, SemVer.cs
    Own.CloudFiles/              net10.0-windows10.0.19041.0 — yalnız Windows
      NativeMethods.txt          CsWin32 üreteci girdisi (Cf*, ReadDirectoryChangesW, GetFileInformationByHandleEx …)
      SyncRootRegistrar.cs, CfProvider.cs, PlaceholderOps.cs, LocalWatcher.cs, WindowsFileSystem.cs,
      NavigationPane.cs (yedek yol), DpapiSecretStore.cs
    Own.App/                     net10.0-windows10.0.19041.0, WPF + WinForms NotifyIcon
      App.xaml(.cs), TrayIcon.cs, MainWindow.xaml (Durum), SettingsWindow.xaml, LoginWindow.xaml, Strings.tr.resx,
      SingleInstance.cs, AutoStart.cs, UpdateService.cs, Notifier.cs, Assets/own.ico
  tests/
    Own.Core.Tests/              net10.0, xUnit — Planner tablosu, ConflictNamer, NameRules, IgnoreRules, StateStore,
                                 Uploader/Downloader (sahte HttpMessageHandler), RemoteFeed, Reconciler (bellek içi dosya sistemi),
                                 SemVer/UpdateChecker; [Trait("Category","Server")] testleri yerel PHP sunucusuna karşı
    Own.CloudFiles.Tests/        net10.0-windows — yalnız Windows CI: gerçek eşitleme kökü kaydı, yer tutucu oluşturma,
                                 hydrate/dehydrate, durum öznitelikleri (geçici klasörde)
  installer/
    own.iss                      Inno Setup 6 betiği → Own-Setup-x.y.z.exe
```

### 2.2 Teknoloji seçimleri ve gerekçeler

| Konu | Seçim | Gerekçe |
|---|---|---|
| Çalışma zamanı | **.NET 10 (LTS, Kasım 2025 – Kasım 2028)**, kendi içinde (self-contained) `win-x64` yayını | Kullanıcı makinesinde .NET kurulumu gerekmez; LTS 3 yıl destek |
| Arayüz | **WPF** (+ tepsi için `System.Windows.Forms.NotifyIcon`) | .NET SDK'nın parçası; paketlenmemiş (unpackaged) uygulamada ek çalışma zamanı (Windows App SDK önyükleyicisi, MSIX) gerektirmez; `windows-latest` CI'da `dotnet publish` ile sorunsuz derlenir. WinUI 3 paketlenmemiş modda Windows App SDK çalışma zamanının kurulmasını ya da kendi içinde WinAppSDK dağıtımını ister, CI'da ve kendini güncellemede kırılgan; P1 arayüzü (tepsi + 3 küçük pencere) WinUI'nin görsel avantajını gerektirmiyor |
| Cloud Files bağlama | **Microsoft.Windows.CsWin32** kaynak üreteci (P/Invoke'lar `NativeMethods.txt`'den) | Microsoft'un resmî metaverisinden doğru imzalar, `cfapi.h` yapıları dahil; üçüncü taraf bağımlılık yok |
| WinRT | `net10.0-windows10.0.19041.0` hedefi (C#/WinRT projeksiyonu) | `Windows.Storage.Provider.StorageProviderSyncRootManager` çağrısı için |
| Yerel durum | **Microsoft.Data.Sqlite** (+ SQLitePCLRaw e_sqlite3) | Linux'ta testler aynı kodla koşar; WAL ile çökme güvenli |
| JSON | System.Text.Json kaynak üreteci | Kırpmaya uygun, hızlı |
| Gizli bilgi | `System.Security.Cryptography.ProtectedData` (DPAPI, `DataProtectionScope.CurrentUser`) | Token yalnız bu Windows kullanıcısı tarafından çözülebilir |
| Bildirim | `NotifyIcon.ShowBalloonTip` (Windows 10/11'de bildirim olarak görünür) | Paketlenmemiş uygulamada AUMID/COM etkinleştirici gerektirmez; P2'de gerekirse toast'a geçilir |
| Kurulum | **Inno Setup 6**, kullanıcı başına (`PrivilegesRequired=lowest`), `{localappdata}\Programs\Own` | Yönetici yetkisi yok; sessiz kurulum (`/VERYSILENT`) kendini güncellemeye uygun |

**Minimum Windows:** Windows 10 1809 (17763) — `StorageProviderSyncRootManager` için; Cloud Files API'nin kendisi 1709+.

### 2.3 İş parçacığı modeli

| Bağlam | Ne yapar | Kural |
|---|---|---|
| UI iş parçacığı (WPF Dispatcher) | pencereler, tepsi | Yalnız `SyncStatus` anlık görüntüsünü okur; motor olaylarını `Dispatcher.InvokeAsync` ile alır. Asla G/Ç yapmaz |
| **SyncEngine döngüsü** (tek `Task`, `Channel<SyncTrigger>`) | tetikleri (uzak değişiklik, yerel olay, zamanlayıcı, kullanıcı komutu) toplar → `Planner` → işlem kuyruğu | **Durum veritabanına yazan tek yer** (tek yazar). Planlama sıralıdır; aynı yol için iki işlem aynı anda planlanmaz |
| Executor işçileri | aktarım işlemleri (yükleme/indirme) | Eşzamanlılık 3 (ayarlanamaz P1). Biten işlem sonucunu motora `Channel` ile döndürür; DB güncellemesini motor yapar |
| Cloud Files geri çağrıları (`CfConnectSyncRoot`, sistemin iş parçacığı havuzu) | FETCH_DATA, NOTIFY_* | Geri çağrı içinde ağ beklenmez: iş `HydrationQueue`'ya konur ve `CfExecute` ayrı görevden çağrılır (Cloud Files bunu destekler; 60 sn içinde ilerleme raporlanmazsa sistem zaman aşımı verir, uzun indirmede `CfReportProviderProgress` ile canlı tutulur). NOTIFY_DELETE/RENAME geri çağrıları motora tetik gönderir ve `CF_OPERATION_TYPE_ACK_DELETE/ACK_RENAME` ile hemen onaylanır (§4.6) |
| RemoteFeed | `changes/wait` uzun yoklama (25 sn) | Ayrı görev; değişiklik gelince motora `RemoteChanged` tetikler |
| LocalWatcher | `ReadDirectoryChangesW` (alt ağaç, 64 KB tampon) | Olayları 2 sn geri tepme (debounce) ile birleştirir; tampon taşarsa (`ERROR_NOTIFY_ENUM_DIR`) tam tarama tetikler |
| Zamanlayıcılar | tam tarama 30 dk, güncelleme denetimi 6 sa | |

Duraklatma: motor tetikleri biriktirir ama planlamaz; devam edince tek bir uzlaştırma (§5) çalışır. Hidrasyon (kullanıcı dosyayı
açtığında) duraklatmada **da** çalışır — aksi halde dosya açılamaz.

## 3. Giriş ve güvenlik

### 3.1 Tarayıcıyla giriş (parola uygulamaya yazılmaz)

1. Kullanıcı Giriş penceresinde sunucu adresini (varsayılan `https://balkays.taild9431e.ts.net:8444`) onaylar → **Tarayıcıda giriş yap**.
2. `POST /api/v1/auth/desktop/start {device_name: Environment.MachineName, platform:"windows"}` → `{poll_token, user_code, login_url, expires_in, interval}`.
3. `login_url` varsayılan tarayıcıda açılır (`Process.Start(new ProcessStartInfo(url){UseShellExecute=true})` — yalnız
   `https://` ile başlayan ve sunucu adresiyle aynı köke sahip URL; başka her şey reddedilir). Pencerede `user_code` büyük
   gösterilir ("Tarayıcıda bu kodu görmelisiniz: ABCD-EFGH") ve geri sayım.
4. Uygulama `interval` saniyede bir `POST auth/desktop/poll {poll_token}`: 202 → beklemeye devam; 200 → `{token, user}`;
   410 `expired` → "Sürenin dolduğu" mesajı + yeniden dene; `denied` → "Bağlantı web'de reddedildi"; `used` → baştan.
5. Token DPAPI (CurrentUser) ile şifrelenip `%LOCALAPPDATA%\Own\account.dat`'e yazılır; sunucu adresi ve kullanıcı
   `settings.json`'da (gizli değil).

Sunucuya ulaşılamıyorsa (DNS, bağlantı reddi, zaman aşımı, TLS): **"Sunucuya ulaşılamıyor. Tailscale bağlı mı?"** + Yeniden dene.
401 `invalid_token` (token iptal edildi) → eşitleme durur, tepsi "Oturum kapandı — yeniden giriş yapın" bildirir; yerel dosyalara dokunulmaz.

### 3.2 Güvenlik kuralları

- TLS: yalnız `https://`; sertifika doğrulaması asla kapatılmaz (Tailscale serve geçerli Let's Encrypt sertifikası sunar).
  `http://` adres kabul edilmez (yalnız `--dev` derlemesinde `localhost`'a izin; testler için).
- Kabuk yok: hiçbir dış süreç `cmd`/PowerShell ile çalışmaz. Kurulum programı `ProcessStartInfo` + `ArgumentList` ile
  (`UseShellExecute=false`) başlatılır. Tarayıcı açma tek istisnadır ve yalnız doğrulanmış `https` URL ile.
- Sunucudan gelen adlar diske yazılmadan önce `NameRules` ile yeniden denetlenir (sunucu zaten Windows uyumlu ad dayatır;
  savunma derinliği). Yol birleştirme sonrası tam yolun eşitleme kökü altında kaldığı doğrulanır (`..` / sürücü kökü saldırısı yok).
- Günlükler (`%LOCALAPPDATA%\Own\logs\own-YYYYMMDD.log`, 14 gün) token ve `poll_token` içermez (Authorization başlığı maskelenir).
- Güncelleme: indirilen kurulum dosyasının sha256'sı sunucunun bildirdiğiyle eşleşmezse çalıştırılmaz (§7). Kod imzası yok
  (SmartScreen uyarısı belgelenir: "Ek bilgi → Yine de çalıştır" ilk kurulumda bir kez).

## 4. Windows Cloud Files entegrasyonu

### 4.1 Eşitleme kökü kaydı

Eşitleme klasörü varsayılan `%USERPROFILE%\OwnFiles` (ayarlardan değişir; değişince eski kökün kaydı kaldırılır, dosyalar
taşınmaz — kullanıcıya "yeni klasöre yeniden indirilecek" denir). Kök kimliği (Nextcloud kalıbı):

```
SyncRootId = "Own!<Windows SID>!<kullanıcı e-postası>@<sunucu host>"     örn. Own!S-1-5-21-…-1001!ayse@x.com@balkays.taild9431e.ts.net
```

**Birincil yol — WinRT `StorageProviderSyncRootManager.Register(StorageProviderSyncRootInfo)`** (Windows 10 1809+; paketlenmemiş
uygulamada çalışır, Windows gezinti bölmesi girişini, SyncRootManager kayıt anahtarlarını ve durum simgelerini kendisi oluşturur):

| Alan | Değer |
|---|---|
| `Id` | yukarıdaki SyncRootId |
| `Path` | `StorageFolder.GetFolderFromPathAsync(syncFolder)` |
| `DisplayNameResource` | `"OwnFiles"` |
| `IconResource` | `"<kurulum>\Own.exe,0"` |
| `HydrationPolicy` / `HydrationPolicyModifier` | `Full` / `None` (Nextcloud ile aynı; kısmi okuma yine Range ile parça parça beslenir) |
| `PopulationPolicy` | `AlwaysFull` — tüm uzak ağaç yer tutucu olarak önceden oluşturulur (FETCH_PLACEHOLDERS geri çağrısı kullanılmaz; çevrimdışıyken de ağaç gezilebilir) |
| `InSyncPolicy` | `PreserveInsyncForSyncEngine` (eşit durumunu yalnız motor değiştirir) |
| `HardlinkPolicy` | `None` |
| `ShowSiblingsAsGroup` | `false` |
| `Version` | uygulama sürümü |
| `RecycleBinUri` | `<sunucu>/app/#/trash` ("Çöp kutusunu aç" bağlantısı) |
| `Context` | UTF-8 `"<sunucu>|<user_id>"` (kök başka hesaba ait mi denetimi) |

**Yedek yol** (Register `E_ACCESSDENIED`/`COMException` verirse — bazı kurumsal makinelerde): Win32 `CfRegisterSyncRoot` +
Nextcloud'un yazdığı kayıt değerleri + klasik gezinti bölmesi CLSID'i (§4.2). İki yol da aynı `SyncRootId`'yi kullanır; açılışta
`StorageProviderSyncRootManager.GetCurrentSyncRoots()` ile var olan kayıt bulunur ve gerekirse güncellenir (idempotent).

Win32 kaydı (yedek yol ve her açılışta politika güncellemesi):

```c
CF_SYNC_REGISTRATION reg = { sizeof(reg), L"Own", L"<sürüm>", /*SyncRootIdentity*/ "<user_id>", 4,
                             /*FileIdentity*/ NULL, 0, /*ProviderId*/ {GUID Own sabit} };
CF_SYNC_POLICIES pol = { sizeof(pol),
  .Hydration  = { CF_HYDRATION_POLICY_FULL, CF_HYDRATION_POLICY_MODIFIER_NONE },
  .Population = { CF_POPULATION_POLICY_ALWAYS_FULL, CF_POPULATION_POLICY_MODIFIER_NONE },
  .InSync     = CF_INSYNC_POLICY_PRESERVE_INSYNC_FOR_SYNC_ENGINE,
  .HardLink   = CF_HARDLINK_POLICY_NONE,
  .PlaceholderManagement = CF_PLACEHOLDER_MANAGEMENT_POLICY_DEFAULT };
CfRegisterSyncRoot(syncFolder, &reg, &pol, CF_REGISTER_FLAG_UPDATE | CF_REGISTER_FLAG_MARK_IN_SYNC_ON_ROOT);
```

Bağlanma: `CfConnectSyncRoot(path, callbacks, ctx, CF_CONNECT_FLAG_REQUIRE_PROCESS_INFO | CF_CONNECT_FLAG_REQUIRE_FULL_FILE_PATH
| CF_CONNECT_FLAG_BLOCK_SELF_IMPLICIT_HYDRATION, out CF_CONNECTION_KEY)` — `BLOCK_SELF_IMPLICIT_HYDRATION`: Own'un kendi okuması
(ör. yükleme için hash) yanlışlıkla indirme tetiklemez. Kapanışta `CfDisconnectSyncRoot`. Hesaptan çıkışta / klasör değişiminde
`CfUnregisterSyncRoot` + `StorageProviderSyncRootManager.Unregister(id)` + yedek yol anahtarlarının silinmesi; **dosyalar silinmez**
(hidrate olanlar normal dosya olarak kalır: önce `CfRevertPlaceholder` uygulanır; hidrate olmayan yer tutucular kaldırılır,
çünkü içerikleri zaten sunucudadır — kullanıcıya önceden açıkça sorulur).

### 4.2 Kayıt defteri anahtarları (araştırma: Nextcloud masaüstü istemcisi `src/libsync/vfs/cfapi/cfapiwrapper.cpp`, `src/gui/navigationpanehelper.cpp`)

**a) SyncRootManager** (Cloud Files kabuk entegrasyonu; Nextcloud bunu Win32 kaydına ek olarak elle yazar, Register API'si kendisi yazar):

```
HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Explorer\SyncRootManager\<SyncRootId>
    Flags                 REG_DWORD     34   (Nextcloud "syncRootFlagsFull"; 2 = Cloud Files bağlam menüsü olmadan)
    DisplayNameResource   REG_EXPAND_SZ "OwnFiles"
    IconResource          REG_EXPAND_SZ "<kurulum>\Own.exe,0"
    NamespaceCLSID        REG_SZ        "{gezinti bölmesi CLSID'i}"   (b'deki CLSID ile aynı)
    CustomStateHandler    REG_SZ        (P1'de yok; P2 özel durum sütunu için COM sınıfı)
    ThumbnailProvider     REG_SZ        (P1'de yok; P3 OwnMemories küçük resimleri için)
  \UserSyncRoots
    <Windows SID>         REG_SZ        "<eşitleme klasörü tam yolu>"
```
Not: Nextcloud bu HKLM anahtarını yönetici olmayan süreçten yazmayı dener ve başarısızlığı yalnız uyarı olarak günlükler
("Progress bar will not work"). Own **önce Register API'sini** kullanır (Windows'un kendi hizmeti yazar); elle HKLM yazımı
yalnız yedek yolda denenir, başarısızlık ölümcül değildir. W5 görevi bunu gerçek Windows'ta (CI + sahibin makinesi) doğrular.

**b) Gezinti bölmesi (klasik "Cloud storage provider" ad alanı uzantısı, HKCU — yönetici gerekmez)**, Microsoft'un
"Integrate a Cloud Storage Provider" adımları; yalnız yedek yolda ya da Register gezinti girişi oluşturmadığında yazılır
(ikisi birden yazılırsa Gezgin'de iki "OwnFiles" görünür — Nextcloud da Cloud Files modunda eski anahtarları siler):

```
HKCU\Software\Classes\CLSID\{CLSID}                       (Varsayılan) = "OwnFiles"
                                                          System.IsPinnedToNameSpaceTree  REG_DWORD 1
                                                          SortOrderIndex                  REG_DWORD 0x41
HKCU\Software\Classes\CLSID\{CLSID}\DefaultIcon            (Varsayılan) = "<kurulum>\Own.exe,0"
HKCU\Software\Classes\CLSID\{CLSID}\InProcServer32         (Varsayılan) REG_EXPAND_SZ = "%systemroot%\system32\shell32.dll"
HKCU\Software\Classes\CLSID\{CLSID}\Instance               CLSID = "{0E5AAE11-A475-4c5b-AB00-C66DE400274E}"  (kabuk klasör örneği)
HKCU\Software\Classes\CLSID\{CLSID}\Instance\InitPropertyBag   Attributes REG_DWORD 0x11 ; TargetFolderPath REG_SZ = "<eşitleme klasörü>"
HKCU\Software\Classes\CLSID\{CLSID}\ShellFolder            FolderValueFlags REG_DWORD 0x28 ; Attributes REG_DWORD 0xF080004D
HKCU\Software\Classes\Wow6432Node\CLSID\{CLSID}\…          (aynıları; 32 bit uygulamaların Aç/Kaydet pencereleri için)
HKCU\Software\Microsoft\Windows\CurrentVersion\Explorer\Desktop\NameSpace\{CLSID}   (Varsayılan) = "OwnFiles" ; ApplicationName = "Own"
HKCU\Software\Microsoft\Windows\CurrentVersion\Explorer\HideDesktopIcons\NewStartPanel   {CLSID} REG_DWORD 1   (masaüstünde gizle)
```
`{CLSID}` ilk kurulumda üretilir ve `settings.json`'da saklanır. Kaldırıcı (`own.iss` `[UninstallRun]` → `Own.exe --unregister`)
tüm bu anahtarları ve eşitleme kökü kaydını kaldırır. `ApplicationName="Own"` değeri, artık kalmış eski girişleri bulup silmek içindir.

**c) Diğer HKCU anahtarları:** `HKCU\Software\Microsoft\Windows\CurrentVersion\Run\Own = "\"<kurulum>\Own.exe\" --background"`
(Windows ile başlat; ayarlardan kapatılabilir).

### 4.3 Yer tutucular

- Oluşturma: `CfCreatePlaceholders(parentDir, CF_PLACEHOLDER_CREATE_INFO[], n, CF_CREATE_FLAG_NONE, out processed)`; her öğe:
  `RelativeFileName = ad`, `FsMetadata.FileSize = size`, `BasicInfo` (CreationTime = `created_at`, LastWriteTime/ChangeTime =
  dosyada `updated_at`, öznitelik `FILE_ATTRIBUTE_NORMAL` ya da `FILE_ATTRIBUTE_DIRECTORY`; görüntüleyen rolünde ek
  `FILE_ATTRIBUTE_READONLY`), `FileIdentity` = UTF-8 `"<node_id>:<version>"` (≤ 4 KB), `Flags = CF_PLACEHOLDER_CREATE_FLAG_MARK_IN_SYNC`
  (+ klasörlerde `CF_PLACEHOLDER_CREATE_FLAG_DISABLE_ON_DEMAND_POPULATION`, çünkü ağaç önceden tam doldurulur). Toplu: klasör başına 100'lük dilimler.
- Uzak güncelleme (içerik değişti): `CfOpenFileWithOplock` → `CfUpdatePlaceholder(h, &newMetadata, identity, len,
  NULL, 0, CF_UPDATE_FLAG_DEHYDRATE | CF_UPDATE_FLAG_MARK_IN_SYNC, &usn)`; dosya **sabitlenmişse** (pinned) ardından
  `CfHydratePlaceholder` ile yeniden indirilir. Dosya o anda yerelde değiştirilmişse (USN uyuşmazlığı → `ERROR_CLOUD_FILE_NOT_IN_SYNC`)
  işlem çakışma yoluna döner (§5).
- Yalnız ad/konum değişti: `MoveFileExW` (aynı birimde; motorun kendi işlemi olarak işaretlenir, §4.6).
- Yerelde oluşturulan normal dosya yüklendikten sonra: `CfConvertToPlaceholder(h, identity, len, CF_CONVERT_FLAG_MARK_IN_SYNC, &usn)`.
- Eşit durumu: `CfSetInSyncState(h, CF_IN_SYNC_STATE_IN_SYNC | NOT_IN_SYNC, CF_SET_IN_SYNC_FLAG_NONE, &usn)` — Gezgin simgeleri
  bundan türer (yeşil tik = eşit, mavi oklar = eşitleniyor/NOT_IN_SYNC). Hata durumunda NOT_IN_SYNC kalır ve
  `StorageProviderItemProperties` ile "Hata" metni (P2'de özel sütun); kök düzeyi durum `CfReportSyncStatus(root, CF_SYNC_STATUS)`
  ile ("Eşitleme duraklatıldı", "Oturum kapandı").
- Bilgi: `CfGetPlaceholderInfo(h, CF_PLACEHOLDER_INFO_BASIC)` (pin durumu, in-sync durumu, FileIdentity),
  `CfGetPlaceholderStateFromFindData` (hızlı tarama).

### 4.4 Hidrasyon (dosya açılınca indirme)

`CF_CALLBACK_TYPE_FETCH_DATA` → `{RequiredFileOffset, RequiredLength, OptionalFileOffset, OptionalLength}`, `FileIdentity`'den
`node_id:version`. `GET nodes/{id}/content` + `Range: bytes=a-b` (sunucu 206 destekler); yanıttaki `X-OwnFiles-Version`
(S2 eki) yer tutucunun sürümüyle uyuşmazsa hidrasyon `STATUS_CLOUD_FILE_NOT_IN_SYNC` ile reddedilir ve uzak eşitleme tetiklenir
(eski yer tutucu yeni içerikle karışmaz). Veri `CfExecute(CF_OPERATION_TYPE_TRANSFER_DATA)` ile 4096 bayta hizalı parçalarla
(son parça hariç; Nextcloud `cfapiBlockSize = 4096`) aktarılır, 1 MB'lık akış bloklarıyla; her blokta
`CfReportProviderProgress(key, transferKey, total, completed)` → Gezgin ilerleme çubuğu. `CANCEL_FETCH_DATA` → HTTP isteği
`CancellationToken` ile iptal. Ağ hatası → `CompletionStatus = STATUS_CLOUD_FILE_NETWORK_UNAVAILABLE`, kullanıcıya bildirim
"<ad> indirilemedi: sunucuya ulaşılamıyor". Hidrasyon bant sınırından muaftır (kullanıcı bekliyor).

### 4.5 "Yer aç" ve "Bu cihazda her zaman tut"

Gezgin'in Cloud Files menüsü (kayıtlı köklerde Windows'un kendisi gösterir) dosya özniteliklerini değiştirir:
`FILE_ATTRIBUTE_PINNED` (0x00080000) ve `FILE_ATTRIBUTE_UNPINNED` (0x00100000). LocalWatcher `FILE_NOTIFY_CHANGE_ATTRIBUTES` ile
bunları görür (Nextcloud aynı yöntemi kullanır):
- PINNED + hidrate değil → `CfHydratePlaceholder(h, 0, -1, CF_HYDRATE_FLAG_NONE)` (arka planda, kuyrukta).
- UNPINNED + hidrate + eşit → `CfDehydratePlaceholder(h, 0, -1, CF_DEHYDRATE_FLAG_NONE)`; eşit değilse (yüklenmemiş değişiklik)
  önce yükleme beklenir, yer açma ondan sonra yapılır.
- Klasör pinlenince `CfSetPinState(h, CF_PIN_STATE_PINNED, CF_SET_PIN_FLAG_RECURSE)` alt öğelere yayılır, motor alt ağacı hidrate eder.
- `NOTIFY_DEHYDRATE` geri çağrısı: dosya eşit değilse `ACK_DEHYDRATE` hata ile reddedilir (veri kaybı yok).

### 4.6 Yerel silme/ad değiştirme geri çağrıları ve kendi işlemlerimiz

- `NOTIFY_DELETE` (yer tutucu siliniyor) → motora "yerel silme" tetiklenir ve `CfExecute(ACK_DELETE, STATUS_SUCCESS)`.
  Görüntüleyen rolündeki öğe ve "Benimle paylaşılanlar" sanal klasörü silinemez: `ACK_DELETE` `STATUS_CLOUD_FILE_ACCESS_DENIED` ile reddedilir.
- `NOTIFY_RENAME` (taşıma/ad değiştirme, hedef eşitleme kökü dışında olabilir) → kök dışına taşıma = silme; içeride = taşıma.
  Görüntüleyen ağacına ya da sanal klasöre taşıma reddedilir.
- Motorun kendi disk işlemleri (uzaktan gelen ad değişimi, silme) `CallbackInfo.ProcessInfo.ProcessId == Environment.ProcessId`
  ile tanınır ve tetik üretmez; ReadDirectoryChangesW olayları için motor işlemden önce yolu `SelfOps` kümesine (5 sn ömür) ekler.

## 5. Eşitleme motoru

### 5.1 Yerel durum veritabanı (`%LOCALAPPDATA%\Own\<hesap>\state.db`, SQLite WAL, `synchronous=FULL`)

```sql
CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT);          -- schema, cursor, account, sync_root, last_full_scan
CREATE TABLE items (
  node_id      TEXT PRIMARY KEY,           -- sunucu UUID
  parent_id    TEXT,                       -- sunucu parent_id (NULL = kök; paylaşılanlarda paylaşım kökünün üstü sanal)
  kind         TEXT NOT NULL,              -- folder | file | shortcut (kısayollar P1'de .url dosyası, §5.8)
  name         TEXT NOT NULL,
  rel_path     TEXT NOT NULL,              -- eşitleme köküne göre yol ("Belgeler\Kira.pdf"); UNIQUE COLLATE NOCASE
  path_key     TEXT NOT NULL UNIQUE,       -- NameKey (NFC + harf katlama) ile normalleştirilmiş yol
  remote_version INTEGER,                  -- node.version (taban)
  remote_sha256 TEXT,                      -- dosya içeriği (S2: node.sha256)
  remote_size  INTEGER, remote_mtime TEXT,
  local_file_id TEXT,                      -- NTFS FileId (GetFileInformationByHandleEx FileIdInfo, 128 bit hex) — taşıma tespiti
  local_size   INTEGER, local_mtime INTEGER, -- son eşit andaki yerel parmak izi
  access       TEXT NOT NULL,              -- owner | editor | commenter | viewer
  owner_id     INTEGER,
  state        TEXT NOT NULL,              -- §5.2 durum makinesi
  error        TEXT, retry_at TEXT, attempts INTEGER DEFAULT 0
);
CREATE TABLE ops (                         -- günlük (journal): yarım kalan işlemler çökme sonrası sürdürülür
  id INTEGER PRIMARY KEY, kind TEXT, node_id TEXT, rel_path TEXT, payload TEXT,  -- JSON: upload_id, offset, temp yol…
  created_at TEXT, state TEXT              -- planned | running | done | failed
);
CREATE TABLE activity (id INTEGER PRIMARY KEY, at TEXT, kind TEXT, rel_path TEXT, detail TEXT);  -- son 200, durum penceresi
```

Taban (base) = son başarılı eşitlemedeki üçlü: `remote_version` + `local_size/local_mtime/local_file_id`. Değişiklikler hep
tabana göre bulunur ("üç yollu karşılaştırma": yerel × taban × uzak).

### 5.2 Bir dosyanın durum makinesi

```
              uzak yeni (create)                       yerel yeni dosya
                    │                                        │
                    ▼                                        ▼
   ┌────────── Placeholder (eşit, hidrate değil) ◄──┐   LocalNew ──yükle──► Uploading ──ok──► Synced
   │  aç / pin       │  ▲ yer aç / unpin            │      │ 409 name_exists → Conflict
   ▼                 │  │                           │
 Hydrating ──ok──► Synced (eşit, hidrate) ──yerel değişiklik──► LocalModified ──► Uploading ──ok──► Synced
   │ hata              │  ▲                                                     │ conflict_copy / 409
   ▼                   │  └──── indirildi ──── Downloading ◄── uzak değişiklik   ▼
 Error(retry_at) ◄─────┴─ ağ/sunucu hatası (geri çekilme)                     Conflict ──çözüldü──► Synced (iki dosya)
                       │
                       ├─ yerel silindi ──► Trashing ──ok──► (satır silinir; sunucu çöpünde 30 gün)
                       ├─ uzak silindi/erişim kalktı ──► LocalRemoving ──► (satır silinir)
                       └─ yerel ad/konum değişti ──► Moving (PATCH) ──ok──► Synced
```
`state` değerleri: `placeholder`, `synced`, `hydrating`, `local_new`, `local_modified`, `uploading`, `downloading`, `moving`,
`trashing`, `local_removing`, `conflict`, `error`, `readonly_blocked` (görüntüleyen ağacında yerel değişiklik, yüklenemez).

### 5.3 Uzak değişiklikler (sunucu → yerel)

- İlk eşitleme: `cursor=0` ile `GET changes` yerine **ağaç dökümü**: kökten `GET nodes?parent=` ile genişlik öncelikli gezinti
  (+ `GET shared-with-me` ve her paylaşım kökü altında aynı gezinti), sonra `GET changes?cursor=<şimdiki en büyük>` — döküm
  öncesi alınan cursor saklanır, döküm sırasında olan değişiklikler sonradan gelir (tekrar uygulama idempotent).
  Not: S2 ile `changes` üye olunan ağaçları da kapsar, cursor kullanıcı başına değil **genel `seq`**'tir.
- Sürekli: `GET changes/wait?cursor=N&timeout=25` (uzun yoklama) → `changed:true` ise `GET changes?cursor=N&limit=1000`
  (`more` bitene kadar) → satırlar `node_id` başına birleştirilir (son durum geçerli) → Planner. Cursor yalnız ilgili tüm
  satırların planı **DB'ye işlendikten sonra** ilerletilir (çökme sonrası tekrar okunur; idempotent).
- Satır yorumu: `node != null && node.trashed_at == null` → var (yeni/güncel/ad/konum `node`'dan okunur; işlem türü `op`'tan değil,
  taban ile `node` farkından çıkar); `node == null` ya da `trashed_at != null` → silindi/erişilemez. `subtree:true` (S2) olan
  klasör satırında (geri yükleme, paylaşım kazanımı) klasörün alt ağacı `GET nodes?parent=` ile yeniden dökülür.
- `kind=shortcut`: P1'de yerelde `ad.url` olarak (`[InternetShortcut] URL=<sunucu>/app/#/files/<hedef>`), salt okunur, yüklenmez.

### 5.4 Yerel değişiklikler (yerel → sunucu)

- Kaynaklar: Cloud Files geri çağrıları (yer tutucu silme/taşıma), LocalWatcher olayları (2 sn geri tepme; yazımı süren dosya
  için boyut/mtime 2 sn sabit kalana ve dosya paylaşımsız açılabilene kadar beklenir — Office kilit dosyaları göz ardı listesinde),
  30 dakikada bir ve açılışta **tam tarama** (güvenlik ağı).
- Değişiklik tespiti: `size` ya da `mtime` tabandan farklı → içerik sha256'sı hesaplanır; `remote_sha256` ile aynıysa yalnız
  taban güncellenir (gereksiz yükleme yok).
- Taşıma tespiti: aynı `local_file_id` yeni yolda görülürse (eski yol yok) → taşıma/ad değişimi; aksi halde silme + yeni.
- Yükleme: §6.1. Klasör oluşturma `POST folders {parent_id, name}`; ad değişimi/taşıma `PATCH nodes/{id} {name?, parent_id?, if_version}`
  (409 `name_exists` → hedefte aynı adlı uzak düğüm: çakışma kuralı §5.6; 409 `version_conflict` → uzak değişiklikleri çek, yeniden planla);
  silme `POST nodes/trash {ids}` (**asla** `purge`/kalıcı silme yok; sunucu çöpü 30 gün tutar).
- Göz ardı (yüklenmez, uzaktan da indirilmez değil — yalnız yerel yükleme yönünde): varsayılan `Thumbs.db`, `desktop.ini`,
  `~$*`, `*.tmp`, `.~lock*`, `*.partial`, `.DS_Store`, `$RECYCLE.BIN`, `System Volume Information`; ayarlardan düzenlenir
  (glob, büyük/küçük harf duyarsız, `/` ile biten = yalnız klasör).
- Ad kuralları: sunucunun kurallarına uymayan yerel ad (ör. Linux'tan kopyalanmış, sonda nokta) yüklenmez; öğe `error`
  "Geçersiz ad: sonda nokta olamaz" ve bildirim. Windows'un kendisi çoğunu zaten engeller.

### 5.5 Uzlaştırma karar tablosu (Planner — saf işlev, tümü birim testli)

Girdi: öğe başına **L** (yerel, tabana göre), **R** (uzak, tabana göre), **DB** (taban satırı var mı). Çıktı: işlem listesi.
"İçerik aynı" = sha256 eşit. Klasörlerde "değişti" yalnız ad/konum demektir.

| # | DB | Yerel (L) | Uzak (R) | İşlem |
|---|---|---|---|---|
| 1 | var | değişmedi | değişmedi | yok |
| 2 | var | içerik değişti | değişmedi | **Yükle** yeni sürüm: `target_node_id`, `if_version = taban`, `modified_at = mtime` |
| 3 | var | değişmedi | içerik değişti | Hidrate değilse yer tutucu meta güncelle (dehydrate+in-sync); hidrate/pinliyse **indir** (geçici dosya → yer tutucuyu güncelle) |
| 4 | var | içerik değişti | içerik değişti | İçerik aynıysa yalnız tabanı güncelle. Değilse **çakışma**: yerel dosya çakışma adına taşınır ve yeni dosya olarak yüklenir; uzak sürüm özgün ada indirilir/yer tutucu olur |
| 5 | yok | yeni dosya/klasör | yok | **Yükle** (`parent_id`, `on_conflict:"fail"`) / `POST folders`; 409 `name_exists` → satır 6 |
| 6 | yok | yeni | aynı yolda yeni (uzak) | İçerik aynıysa bağla (yer tutucuya dönüştür, taban yaz). Değilse **çakışma** (4 gibi). Klasörlerde: birleştir (bağla, çocukları ayrı ayrı uzlaştır) |
| 7 | var | silindi | değişmedi | **Sunucuda çöpe at** (`nodes/trash`). Klasörde önce sunucudaki alt ağaçta DB'de olmayan (tabanı bilinmeyen) öğe var mı bakılır: varsa klasör çöpe atılmaz, yerelde yeniden oluşturulur (bilinmeyen uzak veri silinmez) |
| 8 | var | silindi | içerik değişti / taşındı | Çöpe **atma**; uzak öğe yeniden yer tutucu olarak oluşturulur (yeni veri korunur) |
| 9 | var | değişmedi | silindi / erişim kalktı | Yerel öğeyi kaldır (yer tutucu: sil; hidrate ve eşit: sil — içerik sunucu çöpünde). Klasörde yalnız tümü eşit ise; eşit olmayan çocuk varsa satır 10 |
| 10 | var | içerik değişti | silindi / erişim kalktı | Yerel dosya **korunur**: erişilebilir en yakın üst klasöre (yoksa köke) yeni dosya olarak yüklenir; bildirim "<ad> sunucuda silinmişti, yerel değişiklik yeniden yüklendi" |
| 11 | var | silindi | silindi | DB satırını sil |
| 12 | var | taşındı/ad değişti | değişmedi | `PATCH nodes/{id} {name?, parent_id?, if_version}` |
| 13 | var | değişmedi | taşındı/ad değişti | Yerelde taşı (`MoveFileExW`); hedefte aynı adlı yalnız-yerel öğe varsa o öğe çakışma adına alınır |
| 14 | var | taşındı | taşındı (farklı) | **Uzak kazanır** (ad/konum sunucuya göre); yerel içerik değiştiyse taşımadan sonra satır 2 |
| 15 | var | içerik değişti + taşındı | değişmedi | Önce PATCH (12), sonra yükle (2) |
| 16 | var | içerik değişti | taşındı | Önce yerelde taşı (13), sonra yükle (2) |
| 17 | var | herhangi değişiklik | — (öğe görüntüleyen/yorumcu ağacında) | Yüklenmez: `readonly_blocked`, bildirim "Salt okunur paylaşım: değişiklik yüklenmedi"; yerel dosya olduğu gibi kalır. Silme/taşıma geri çağrıda zaten reddedilir |
| 18 | var | — | rol düştü (editor→viewer) | Yer tutuculara `READONLY` özniteliği; bekleyen yüklemeler `readonly_blocked` |
| 19 | var | yalnız büyük/küçük harf ad değişimi | değişmedi | PATCH (sunucu `name_key` aynı olduğundan kabul eder) |
| 20 | yok | — | yeni | Yer tutucu oluştur (hedefte yalnız-yerel aynı ad varsa satır 6) |

Sıra kuralları: (a) klasör oluşturma çocuklarından önce; (b) silmeler en sona, derinden sığa; (c) taşımalar silmelerden önce
(taşınan çocuğun eski klasörü silinmeden); (d) aynı `node_id` için tek bekleyen işlem; (e) bir tur bitince değişen her şey için
yeniden planlama (sabit noktaya kadar, en çok 5 tur, sonra bir sonraki tetik).

### 5.6 Çakışma adlandırma

`ConflictNamer.Make(name, computer, localTime)`:
```
"Rapor.docx"  → "Rapor (çakışan kopya MASAÜSTÜ-PC 2026-12-05 14.30).docx"
"README"      → "README (çakışan kopya MASAÜSTÜ-PC 2026-12-05 14.30)"
".gitignore"  → ".gitignore (çakışan kopya MASAÜSTÜ-PC 2026-12-05 14.30)"   (baştaki nokta uzantı sayılmaz)
"arşiv.tar.gz"→ "arşiv.tar (çakışan kopya MASAÜSTÜ-PC 2026-12-05 14.30).gz" (yalnız son uzantı)
```
- `<bilgisayar>` = `Environment.MachineName` (ad kurallarına aykırı karakterler `_`). Saat yerel saat, `YYYY-MM-DD HH.MM`.
- Ad zaten varsa (yerelde ya da uzakta) sona ` 2`, ` 3`… eklenir: `"Rapor (çakışan kopya MASAÜSTÜ-PC 2026-12-05 14.30 2).docx"`.
- NFC sonrası 255 baytı aşarsa gövde (uzantı ve ek korunarak) karakter sınırında kısaltılır.
- Çakışma kopyası **yerel** dosyadır (kullanıcının yazdığı); özgün ad sunucudaki sürüme kalır. Kopya hemen yüklenir (yeni düğüm).
- Sunucu tarafında da (yükleme `if_version` tutmazsa) `conflict_copy` dönebilir: istemci sunucunun oluşturduğu kopyanın adını
  kullanır (S2 eki ile sunucu da aynı biçimi Windows token'ının cihaz adıyla üretir), yerel dosyayı o ada taşır ve özgün adın
  uzak sürümünü indirir. Her çakışmada tepsi bildirimi: "Çakışma: <ad> — iki sürüm de saklandı" + etkinlik listesinde kayıt.

### 5.7 "Benimle paylaşılanlar"

- Eşitleme kökünde sanal, salt okunur klasör `Benimle paylaşılanlar` (yer tutucu klasör, `FileIdentity = "shared-root"`).
  Kökte aynı adlı gerçek klasör varsa sanal klasör `Benimle paylaşılanlar (Own)` olur.
- İçeriği `GET shared-with-me` kökleri; aynı adlı iki paylaşım kökü `Ad (Sahip adı)` ile ayrılır. Altındaki ağaç normal eşitlenir.
- Rol: `viewer`/`commenter` → yer tutucular `READONLY`, yerel değişiklik/silme/taşıma reddedilir (§4.6, satır 17);
  `editor` → tam iki yönlü (sunucu sahibin kotasını kullanır). Paylaşım kaldırılınca (`node:null`) satır 9/10 uygulanır.
- Sanal klasörün kendisine dosya konamaz: konursa dosya yüklenmez, `error` "Bu klasöre dosya eklenemez — bir paylaşım klasörünün içine koyun".

### 5.8 Dayanıklılık

- **Çevrimdışı kuyruk:** ağ yokken yerel değişiklikler DB'de `local_*` durumunda birikir; bağlantı gelince (RemoteFeed başarılı
  olunca ya da `NetworkChange.NetworkAvailabilityChanged`) uzlaştırma.
- **Yeniden deneme:** üstel geri çekilme 5 sn → 15 dk (±%20 sarsıntı), öğe başına `attempts`/`retry_at`. 5xx, zaman aşımı, ağ
  hatası yeniden denenir; 4xx (409 hariç, 429 `Retry-After`'a uyar) kalıcı hata → `error` + bildirim. 413 `quota_exceeded`
  → tüm yüklemeler durur, "Depolama alanı dolu" bildirimi, indirme sürer.
- **Çökme güvenliği:** her işlem önce `ops` günlüğüne `planned` yazılır, bitince `done`; açılışta `running` kalanlar sürdürülür
  (yükleme `GET uploads/{id}` ile `received`'den devam; indirme geçici dosya `.own-tmp\<uuid>` silinip yeniden). DB yazımları tek
  işlemde (transaction). Disk işlemleri önce geçici dosya → `ReplaceFileW`/`MoveFileExW(MOVEFILE_REPLACE_EXISTING|WRITE_THROUGH)`.
- **Açılış uzlaştırması:** DB × disk (tam tarama, FileId ile) × sunucu (`changes` cursor'dan; cursor yoksa ya da sunucu 410/422
  derse tam ağaç dökümü) karşılaştırılır → karar tablosu. Sunucu veritabanı geri yüklenmişse (cursor sunucudaki en büyük
  `seq`'ten büyük) tam döküm + yalnız-yerel öğeler **yüklenir, hiçbir şey silinmez**.
- **Toplu silme koruması:** tek turda kökteki öğelerin %30'undan fazlası ya da 500'den fazla öğe yerelde silinmiş görünürse
  (ör. klasör yanlışlıkla taşındı) sunucuda çöpe atma **duraklatılır** ve kullanıcıya sorulur ("<n> öğe silindi — sunucuda da
  çöpe atılsın mı?" Evet / Geri yükle). Uzaktan gelen toplu silmede aynı soru yerel silme için sorulur.
- **Eşitleme kökü kayboldu** (klasör silindi/taşındı/sürücü yok): motor durur, hiçbir uzak silme yapılmaz, "Eşitleme klasörü
  bulunamadı" + "Yeniden oluştur" / "Ayarlar".

## 6. Aktarımlar

### 6.1 Yükleme (parçalı, sürdürülebilir)

1. Dosya paylaşımlı okumayla açılır, sha256 hesaplanır (akış; 1 GB ≈ birkaç saniye). Hesap sırasında dosya değişirse (mtime/boyut) iptal + yeniden planla.
2. `POST uploads {filename, size, sha256, parent_id | target_node_id+if_version, on_conflict, modified_at (ISO, dosyanın mtime'ı UTC)}`.
   - 200 `{id:null, complete:{status,node}}` → içerik sunucuda var (aynı sha256): gönderim yok.
   - 201 `{id, chunk_size, received}` → `ops.payload.upload_id` kaydedilir.
3. `PUT uploads/{id}?offset=N` gövde ≤ `chunk_size` (50 MB) ham bayt; son parça `&complete=1`. Her parçadan sonra `received`
   günlüğe yazılır. 409 `offset_mismatch` → `received` alanından devam. Yükleme kimliği 48 saatte dolar → 404 → baştan.
4. Sonuç `status`: `created`/`versioned`/`unchanged` → taban güncellenir, `CfConvertToPlaceholder`/`CfSetInSyncState`;
   `conflict_copy` → §5.6.
5. Bant genişliği sınırı (ayarlar: yükleme / indirme KB/sn, 0 = sınırsız) `Throttle` jeton kovası ile akışa uygulanır.

### 6.2 İndirme

`GET nodes/{id}/content` (+ `Range` ile kesintiden devam), geçici dosyaya `%sync%\.own-tmp\` (gizli, göz ardı edilir); bitince sha256
(S2 `node.sha256`) doğrulanır → hedef dosya kilitli değilse yer tutucu güncellenir (`CfUpdatePlaceholder` + veri), kilitliyse
(Word açık) 30 sn sonra yeniden. Yerel dosya bu arada değiştiyse (mtime tabandan farklı) indirme uygulanmaz → satır 4.

## 7. Kendini güncelleme (OTA)

- Açılışta (60 sn gecikmeyle) ve 6 saatte bir `GET desktop/update?current=<sürüm>`: 204 → güncel; 200 `{version, url, sha256, size, notes}`.
- `SemVer` ile `version > current` denetlenir (sunucu yanlış derse yine yüklenmez). `url` sunucuya göreli (`/api/v1/desktop/download/<dosya>`),
  aynı Bearer token ile indirilir → `%LOCALAPPDATA%\Own\updates\Own-Setup-x.y.z.exe`; boyut ve **sha256** eşleşmezse silinir, hata günlüğü.
- Eşitleme boşta değilse (aktarım sürüyor) en çok 30 dk beklenir. Tepsi bildirimi "Own x.y.z yükleniyor" → motor durdurulur, DB
  kapatılır → `Own-Setup-x.y.z.exe /VERYSILENT /SUPPRESSMSGBOXES /NORESTART /CLOSEAPPLICATIONS /LAUNCHAFTER=1`
  (`ArgumentList`, kabuksuz) → uygulama çıkar. Kurulum `[Run]` bölümü `/LAUNCHAFTER=1` verildiyse `Own.exe --background --updated`'i başlatır.
- `--updated` ile açılışta "Own x.y.z sürümüne güncellendi" bildirimi ve `notes` durum penceresinde.
- Ayarlarda "Güncellemeleri otomatik yükle" (varsayılan açık) kapatılırsa yalnız bildirim + "Şimdi güncelle" düğmesi.

## 8. Uygulama arayüzü (Türkçe)

- **Tepsi simgesi** durumları: eşit (yeşil), eşitleniyor (mavi, animasyonsuz), duraklatıldı (gri), hata/çevrimdışı (kırmızı ünlem).
  İpucu: "Own — Eşit" / "Own — 3 dosya yükleniyor (12 MB / 40 MB)" / "Own — Sunucuya ulaşılamıyor". Tıklama: Durum penceresi.
  Sağ tık menüsü: **OwnFiles klasörünü aç**, **Web'de aç**, **Duraklat / Devam et**, **Şimdi eşitle**, **Ayarlar**, **Çıkış**.
- **Durum penceresi:** hesap (ad, e-posta, sunucu), kota çubuğu (`GET usage`), eşitleme durumu, son etkinlik listesi (200; "Yüklendi",
  "İndirildi", "Silindi (çöpe)", "Çakışma", "Hata" + zaman, tıklayınca dosyayı Gezgin'de gösterir), hata listesi ("Yeniden dene").
- **Ayarlar:** eşitleme klasörü (Değiştir…), Windows ile başlat, bant genişliği (yükleme/indirme KB/sn), göz ardı kalıpları
  (çok satırlı), güncellemeleri otomatik yükle, sunucu adresi (değişince yeniden giriş), **Hesaptan çık** (onaylı; §4.1).
- **Bildirimler:** çakışma, kalıcı hata, kota dolu, oturum kapandı, toplu silme sorusu, güncelleme. Aynı türden 10 sn içinde
  tek bildirim (sel önleme).

## 9. Sunucu sözleşmesi eklemeleri (OwnFiles PHP; sunucu ajanı uygular, Windows ajanları buna göre kodlar)

Aşağıdaki bölüm onaylanan sözleşmenin birebir kopyasıdır (İngilizce özgün metin), ardından ayrıntılandırma gelir.

> 1. Desktop login flow: POST /api/v1/auth/desktop/start {device_name, platform:"windows"} (no auth; 10/15 min per REMOTE_ADDR) → 201 {poll_token (43-char base64url, stored hashed), user_code ("ABCD-EFGH", unambiguous letters), login_url "<app.url>/app/#/desktop-login/<user_code>", expires_in 600, interval 2}. Web route #/desktop-login/<user_code> (login required) shows "Own masaüstü uygulaması bu hesaba bağlansın mı? Cihaz: <name>" with Onayla / Reddet → POST /api/v1/auth/desktop/approve {user_code, approve} (session + CSRF only). POST /api/v1/auth/desktop/poll {poll_token} → 202 {status:"pending"} | 200 {token, user} once (token platform "windows") | 410 {status:"expired"|"denied"|"used"}. Single use, atomic, audit.
> 2. GET /api/v1/changes now also covers nodes the user can access through membership (shared-with-me trees), and descendant moves/trash/restore emit enough information for a sync client to update every affected path (e.g. op "trash"/"restore"/"move" rows for descendants or a documented "subtree" flag). Each change row includes the node (with path ids: parent_id, owner, access) or null when deleted/inaccessible.
> 3. GET /api/v1/changes/wait?cursor=N&timeout=25 → long-poll: returns immediately when there are changes after N for the user, else after timeout: {changed:bool, cursor}. Releases the PHP session lock; efficient (sleep/poll loop on an indexed max(seq) query; respect max_execution_time).
> 4. GET /api/v1/desktop/update?current=x.y.z → 200 {version, url (server-relative download URL), sha256, size, notes} if newer, else 204. Server side: update.sh (and an admin "Windows uygulaması" page) fetches the newest GitHub Release asset of mrbalkay/OwnFiles tagged own-v* using the server's existing git credentials (printf 'protocol=https\nhost=github.com\n\n' | git credential fill → password) via the GitHub REST API, stores it under storage downloads/, records version/sha256; GET /api/v1/desktop/download/<file> serves it to authenticated users. Also a public-to-logged-in web page "Windows uygulamasını indir" link in the web user menu.
> 5. Bearer tokens with platform "windows" listed in admin devices/tokens like iOS.

### 9.1 Ayrıntılandırma (bağlayıcı; `docs/ARCHITECTURE.md` S-görevlerinde güncellenir)

**S1 — Masaüstü girişi.** Tablo `desktop_logins` (migrasyon `007_desktop.sql`, şema 7): `id`, `poll_hash CHAR(64) UNIQUE`
(sha256(poll_token)), `user_code CHAR(9) UNIQUE` (`ABCD-EFGH`; alfabe `ABCDEFGHJKLMNPQRSTUVWXYZ` — I/O yok, rakam yok),
`device_name VARCHAR(120)`, `platform`, `ip`, `created_at`, `expires_at` (+600 sn), `user_id NULL`, `status ENUM('pending','approved','denied','used')`,
`decided_at`, `used_at`. `poll_token` = 32 rastgele bayt base64url (43 karakter). Kurallar:
- `start` girişsiz; `rate_limit('desktop_start:'.REMOTE_ADDR, 10, 900)` aşılırsa 429 `rate_limited`. `device_name` 1–120 karakter (yoksa "Windows"), `platform` yalnız `windows` (başkası 422 `field=platform`).
- `approve` yalnız web oturumu + CSRF (Bearer 403 `forbidden`); kod yok/süresi dolmuş/karar verilmiş → 404 `not_found` (oturum açık kullanıcıya kodun varlığı sızmaz).
  `approve:true` → `user_id`, `status=approved`; `false` → `denied`. `UPDATE … WHERE status='pending' AND expires_at > now`, etkilenen satır denetlenir.
- `poll`: bilinmeyen token 410 `{status:"expired"}`; `pending` → 202 `{status:"pending"}`; `denied` → 410 `denied`; süre dolmuş → 410 `expired`;
  `approved` → atomik `UPDATE … SET status='used', used_at=? WHERE id=? AND status='approved'` (1 satır) → `api_token_issue(user, device_name, 'windows')` → 200 `{token, user}`;
  `used` → 410 `used`. Poll'a da IP başına dakikada 60 sınırı (429).
- Denetim kaydı: `desktop_login_start`, `desktop_login_approve`, `desktop_login_deny`, `desktop_login_use`. Günlük bakım 1 günden eskileri siler.
- Web: `#/desktop-login/<user_code>` (girişsizse giriş sayfası → geri dönüş), metin "Own masaüstü uygulaması bu hesaba bağlansın mı? Cihaz: <name>"
  (+ IP ve "Bu isteği siz başlatmadıysanız Reddet'e basın"), **Onayla / Reddet**; sonuç "Bağlandı — masaüstü uygulamasına dönebilirsiniz" / "Reddedildi".
  Kodu görüntülemek için `GET auth/desktop/request?user_code=` (oturum) → `{device_name, platform, created_at, expires_at}` ya da 404.

**S2 — Değişiklik akışının genişletilmesi.**
- `changes` satırları artık **her etkilenen kullanıcı** için yazılır: düğümün sahibi + düğümün kendisine ya da bir üst klasörüne
  üye olan herkes (`change_record` → `change_fanout($nodeId, $op, $subtree)`: sahip + `node_members` zincirindeki kullanıcılar).
  Cursor genel `seq`'tir; istemci için anlamı değişmez (artan).
- Alt öğeler: klasör `trash`/`restore` işleminde **her alt öğe için** aynı op ile satır (çöpe atılırken zaten etkilenen
  `kids` listesi var); `move` için yalnız taşınan klasör satırı + `subtree:true` (alt öğelerin `parent_id`'si değişmez, istemci
  yolu ağaçtan türetir). Satır şekli: `{seq, node_id, op, at, subtree:bool, node|null}`.
- Yeni op'lar: `share` (kullanıcı bir düğüme üye yapıldı; `subtree:true`, `node` dolu) ve `unshare` (üyelik kalktı ya da rol
  zincirinden düştü; `node:null`). Rol değişimi `update` satırı (yeni `access` ile).
- `node` alanı isteği yapan kullanıcının gözünden `node_json` (`access` dahil); erişimi yoksa ya da kalıcı silinmişse `null`.
  Paylaşılan ağacın kökünde `parent_id` sahibin klasörüdür ve istemci için erişilemez olabilir → istemci bunu
  "Benimle paylaşılanlar" altında kök sayar (`GET shared-with-me` ile doğrular).
- **Ek (geriye uyumlu):** Node nesnesine dosyalar için `sha256` (güncel sürümün içeriği; klasörde `null`) eklenir;
  `nodes/{id}/content` yanıtına `X-OwnFiles-Version: <version>` ve `X-OwnFiles-SHA256` başlıkları; `ETag` dosya içeriği için
  `"<sha256>"` olur (Range + `If-Range` güvenli). Sunucunun ürettiği çakışma kopyası adı Windows token'ı ile yapılan yüklemede
  cihaz adını ve kullanıcının saat dilimini kullanır: `ad (çakışan kopya <cihaz> YYYY-MM-DD HH.MM).uz` (web/iOS biçimi değişmez).

**S3 — Uzun yoklama.** `GET changes/wait?cursor=N&timeout=25` (timeout 1–25, varsayılan 25): oturum varsa `session_write_close()`;
`set_time_limit(timeout + 10)`; `ini max_execution_time` daha küçükse timeout ona göre kısaltılır. Döngü: `SELECT MAX(seq) FROM changes WHERE user_id = ?`
(index `(user_id, seq)` mevcut) — `> N` ise hemen `{changed:true, cursor:<max>}`; değilse 1 sn uyku (`usleep`), bağlantı kopunca
(`connection_aborted()`) çık; süre dolunca `{changed:false, cursor:N}`. DB bağlantısı uyku boyunca açık kalır (yalnız bir indeksli sorgu/sn).
Apache `Timeout` ≥ 60 (varsayılan 300) ve Tailscale serve uzun isteği keser mi → S3 testinde değil, kurulum belgesinde not.

**S4 — Güncelleme dağıtımı.** `site_settings`: `desktop.windows_version`, `desktop.windows_file`, `desktop.windows_sha256`,
`desktop.windows_size`, `desktop.windows_notes`, `desktop.windows_checked_at`. Kod `web/includes/desktop.php`:
- `desktop_fetch_latest()` (CLI `bin/fetch-windows-release.php` ve yönetim sayfası "Şimdi denetle"): GitHub REST
  `GET https://api.github.com/repos/mrbalkay/OwnFiles/releases?per_page=20` → `tag_name` `own-v` ile başlayan, taslak/ön sürüm olmayan en yeni
  (SemVer'e göre) → `Own-Setup-x.y.z.exe` ve `latest.json` varlıkları; kimlik: `printf 'protocol=https\nhost=github.com\n\n' | git credential fill`
  çıktısındaki `password=` (proc_open argv dizisi, kabuksuz; yoksa kimliksiz dener — açık depoda çalışır). İndirme
  `Accept: application/octet-stream` ile varlık API URL'sinden; sha256 `latest.json` ile eşleşmezse reddedilir. Dosya
  `<storage>/downloads/Own-Setup-x.y.z.exe` (geçici → rename), eskiler son 2 sürüm kalacak şekilde silinir.
- `server/update.sh` sonunda `sudo -u www-data php bin/fetch-windows-release.php || true` (başarısızlık güncellemeyi durdurmaz).
- `GET desktop/update?current=x.y.z` (Bearer ya da oturum): `current` geçersiz SemVer → 422 `field=current`; kayıtlı sürüm daha yeniyse
  200 `{version, url:"/api/v1/desktop/download/Own-Setup-x.y.z.exe", sha256, size, notes}`, değilse 204.
- `GET desktop/download/<dosya>`: oturum ya da Bearer; ad `^Own-Setup-\d+\.\d+\.\d+\.exe$` ve `downloads/`'da var olmalı (yoksa 404);
  `serve_file` ile `application/octet-stream`, ek olarak (Range destekli).
- Yönetim → **Windows uygulaması** (`/admin/windows.php`): kayıtlı sürüm, sha256, boyut, son denetim, "Şimdi denetle", hata metni.
- Web kullanıcı menüsünde **Windows uygulamasını indir** → `#/windows` sayfası: sürüm, notlar, indirme düğmesi, SmartScreen
  yönergesi ("Windows bilgisayarınızı korudu → Ek bilgi → Yine de çalıştır"). Sürüm yoksa "Henüz yayımlanmadı".

**S5 — Cihazlar.** Yönetim → Kullanıcılar → kullanıcı ayrıntısında ve web Hesap menüsünde **Cihazlarım**: `api_tokens` listesi
(`name`, `platform` simgesi iOS/Windows, `created_at`, `last_used_at`), **Kaldır** (token iptali → istemci 401 alır).
`GET me/devices` → `{devices:[{id,name,platform,created_at,last_used_at,current}]}`, `DELETE me/devices/{id}`; yönetici için
`GET admin`'deki kullanıcı sayfası aynı listeyi gösterir. Denetim: `token_revoke`.

## 10. Hata yönetimi (özet)

| Durum | Davranış | Kullanıcıya |
|---|---|---|
| DNS/bağlantı/TLS hatası | çevrimdışı; 5 sn→15 dk geri çekilme; hidrasyon hata ile döner | Tepsi kırmızı: "Sunucuya ulaşılamıyor. Tailscale bağlı mı?" |
| 401 | eşitleme durur, token silinir | "Oturum kapandı — yeniden giriş yapın" |
| 403 `forbidden` | öğe `readonly_blocked` | "Bu paylaşımda düzenleme yetkiniz yok" |
| 404 (öğe) | uzak silinmiş sayılır → satır 9/10 | — |
| 409 `name_exists` | §5.5 satır 6 | çakışma bildirimi |
| 409 `version_conflict` / `conflict_copy` | §5.6 | çakışma bildirimi |
| 413 `quota_exceeded` | yüklemeler durur | "Depolama alanı dolu" |
| 422 `validation_failed field=name` | öğe `error` | "Geçersiz ad: …" |
| 429 | `Retry-After` kadar bekle | — |
| 5xx | geri çekilme | 3 ardışık başarısızlıkta bildirim |
| Disk dolu / erişim reddi (yerel) | öğe `error`, diğerleri sürer | "<ad> yazılamadı: disk dolu" |
| Beklenmeyen istisna | günlüğe yığın; motor döngüsü yeniden başlar (en çok 3/dk), sonra duraklar | "Eşitleme beklenmedik bir hatayla durdu" + Günlükleri aç |

## 11. Paketleme ve CI

- `dotnet publish src/Own.App -c Release -r win-x64 --self-contained -p:PublishSingleFile=false -p:Version=<version.txt>`
  (tek dosya değil: CldApi/WinRT ve WPF yerel DLL'leri ile daha güvenilir; kırpma yok — WPF kırpmayı desteklemez).
- `installer/own.iss`: `AppId={{Own sabit GUID}`, `PrivilegesRequired=lowest`, `DefaultDirName={localappdata}\Programs\Own`,
  `OutputBaseFilename=Own-Setup-{#Version}`, Türkçe dil (`compiler:Languages\Turkish.isl`), Başlat menüsü kısayolu,
  `[Run]` ilk kurulumdan sonra başlat (sessizde yalnız `/LAUNCHAFTER=1` ile), `[UninstallRun] Own.exe --unregister`,
  `CloseApplications=yes` (Restart Manager), `[UninstallDelete]` yalnız program klasörü (kullanıcı dosyaları ve `%LOCALAPPDATA%\Own` kalır).
- `.github/workflows/windows.yml` (`windows-latest`; `windows/**`, workflow dosyası değişince ve `workflow_dispatch`):
  1. `actions/setup-dotnet` (10.0.x) → `dotnet build windows/Own.sln -c Release` → `dotnet test` (Own.Core.Tests, Own.CloudFiles.Tests).
  2. Sunucu entegrasyonu: `shivammathur/setup-php` (8.3, pdo_mysql, intl, mbstring) + `ankane/setup-mysql` (8.0) → `php tests/run.php`
     ile şemayı kurup `php -S 127.0.0.1:8099 web/router-dev.php` → `OWN_TEST_SERVER=http://127.0.0.1:8099` ile `dotnet test --filter Category=Server`
     (giriş akışı: test kullanıcısı web oturumuyla onaylar; tam eşitleme senaryoları gerçek Cloud Files köküyle `Own.CloudFiles.Tests`'te).
  3. `choco install innosetup` (ya da hazır yüklü `iscc`) → `iscc /DVersion=x.y.z windows/installer/own.iss`.
  4. `main`'e push'ta: `version.txt` için `own-vX.Y.Z` etiketi yoksa GitHub Release oluşturulur (`gh release create`), varlıklar
     `Own-Setup-X.Y.Z.exe` + `latest.json {version, sha256, notes}` (notlar: son etiketten bu yana `windows/` commit başlıkları).
     Etiket zaten varsa yayın atlanır (sürüm artırılmadan yeniden yayın yok).
- Linux'ta (bu geliştirme ortamı ve `php.yml` dışında) `dotnet test windows/tests/Own.Core.Tests` çalışır.

## 12. Test stratejisi

| Katman | Nerede | Ne |
|---|---|---|
| Sunucu (PHP) | `tests/db/DesktopLoginTest.php`, `ChangesFeedTest.php`, `DesktopUpdateTest.php`, `DevicesTest.php` | S1–S5, TDD; tek kullanım, yarış (iki poll aynı anda → biri 200 biri 410 used), oran sınırı, üye fan-out, alt öğe çöp satırları, `wait` hemen dönüş/zaman aşımı, SemVer karşılaştırma, dosya adı doğrulama |
| Core birim | Own.Core.Tests (Linux + Windows) | Karar tablosunun **her satırı** için test (`PlannerTests`, tablo satır numarasıyla adlandırılır), sıra kuralları, ConflictNamer örnekleri, NameRules (sunucunun NamesTest örnekleri birebir), NameKey (NFD `Ö` = NFC `ö`, `İ`→`i`), IgnoreRules, StateStore (çökme benzetimi: işlem ortasında kapat → yeniden aç), Uploader (sahte sunucu: dedupe 200, offset_mismatch, 48 sa sonrası 404, conflict_copy), Downloader (Range devam, sha256 uyuşmazlığı), RemoteFeed (cursor yalnız işlendikten sonra ilerler), Throttle, SemVer |
| Core simülasyon | Own.Core.Tests `SimulationTests` | Bellek içi dosya sistemi + sahte sunucu ile rastgele senaryolar (tohumlu): iki istemci aynı hesapla, rastgele düzenle/taşı/sil; değişmez: hiçbir sürüm kaybolmaz (her yerel yazım ya sunucuda bir sürüm ya da bir çakışma kopyası), son durumda iki istemci ve sunucu ağaçları eşit |
| Core–sunucu entegrasyon | Own.Core.Tests `[Category=Server]`, CI'da gerçek PHP+MySQL | giriş akışı, yükleme/sürüm/çakışma, changes + wait, paylaşılan ağaç |
| Cloud Files | Own.CloudFiles.Tests, yalnız Windows CI | geçici klasörde kök kaydı, yer tutucu oluştur → oku (FETCH_DATA sahte sağlayıcıdan) → dehydrate → durum öznitelikleri; kaydı kaldırma; gezinti bölmesi anahtarları yaz/sil (HKCU) |
| Elle | sahibin makinesi | Gezgin simgeleri, "Yer aç"/"Her zaman tut", Office ile kilitli dosya, uyku/uyanma, Tailscale kopması, güncelleme |

## 13. Bilerek kapsam dışı (P1)

- Seçmeli eşitleme arayüzü (P2; mekanizma `CF_PIN_STATE_EXCLUDED` için hazırlanır), Gezgin sağ tık özel komutları (P2),
  özel durum sütunları (`CustomStateHandler`, P2), küçük resim sağlayıcısı (P3).
- Birden çok hesap/sunucu (veri modeli `<hesap>` klasörüyle hazır, arayüz tek hesap).
- Kod imzalama (SmartScreen uyarısı belgelenir), ARM64 derlemesi, Windows 10 1809 öncesi.
- Kısayolların (`kind=shortcut`) yerelde oluşturulup yüklenmesi (yalnız okunur `.url`).
- Uç uca şifreleme (sunucu sahibin kendi makinesi; TLS + Tailscale).
