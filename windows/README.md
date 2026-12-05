# Own — Windows masaüstü uygulaması

Hazırlayan: Mehmet BALKAY

OwnFiles için Windows eşitleme istemcisi. Tasarım: `docs/superpowers/specs/2026-12-05-own-windows-design.md`,
plan: `docs/superpowers/plans/2026-12-05-own-windows-phase1.md`.

## Projeler

| Proje | Hedef | Nerede derlenir |
|---|---|---|
| `src/Own.Core` | `net10.0` — API istemcisi, durum veritabanı, planlayıcı, aktarımlar, güncelleme denetimi | Linux + Windows |
| `tests/Own.Core.Tests` | `net10.0`, xUnit | Linux + Windows |

Windows'a özgü projeler (Cloud Files katmanı, tepsi uygulaması) yalnız Windows CI'da derlenir.

## Own.Core modülleri

| Klasör | İçerik |
|---|---|
| `Api/` | `ApiClient` (Bearer; ağ hatası → `ServerUnreachableException` "Sunucuya ulaşılamıyor. Tailscale bağlı mı?", sunucu hatası → `ApiError`), `DesktopLogin` (tarayıcıyla giriş: start → poll), `ServerAddress` (yalnız https), DTO'lar (`OwnJsonContext`, snake_case). Kalıcı silme (purge) uçları bilerek yok |
| `Model/` | `RemoteNode`, `ChangeRow`, `SyncItem` (taban), `SyncState` |
| `State/` | `StateStore` (SQLite WAL, `synchronous=FULL`, `path_key` tekil), `Journal` (bitmemiş işlemler) |
| `Rules/` | `NameRules` (sunucu ad kurallarının kopyası), `NameKey` (NFC + tam harf katlama, `İ`→`i`), `IgnoreRules`, `ConflictNamer` |
| `Sync/` | `Planner` (karar tablosu §5.5, saf), `Reconciler` (DB × disk × sunucu eşleme, saf), `PathMap` ("Benimle paylaşılanlar"), `RemoteFeed` (changes + wait + tam döküm), `Recovery` (çökme sonrası) |
| `Transfer/` | `Uploader` (parçalı, günlükten sürdürülebilir), `Downloader` (Range ile devam, sha256 doğrulama), `Throttle` (jeton kovası), `RetryPolicy` (5 sn → 15 dk ±%20) |
| `Update/` | `SemVer`, `UpdateChecker` (boyut + sha256 doğrulanmadan kurulum dosyası kullanılmaz) |
| `Platform/` | `ILocalFileSystem`, `IPlaceholderOps`, `IClock`, `ISecretStore`, `INotifier` (Windows uygulamaları Own.CloudFiles'ta), `PhysicalFileSystem` (taşınabilir) |

Planlayıcı testleri karar tablosunun satır numarasıyla adlandırılır (`Row04_BothModified_…`); `NoPurgeTests` kaynakta
kalıcı silme çağrısı olmadığını denetler.

## Geliştirme (Linux)

```bash
# .NET SDK yoksa (LTS):
curl -sSL https://dot.net/v1/dotnet-install.sh | bash -s -- --channel LTS --install-dir /opt/dotnet
/opt/dotnet/dotnet test windows/tests/Own.Core.Tests
```

Sürüm tek kaynaktan gelir: `windows/version.txt` (`x.y.z`).
