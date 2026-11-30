# OwnFiles iOS

Hazırlayan: Mehmet BALKAY

Google Drive iOS uygulamasının OwnFiles karşılığı (SwiftUI, iOS 17+, XcodeGen). Sözleşme: `../docs/ARCHITECTURE.md` ve
`../docs/superpowers/specs/2026-11-30-drive-parity-and-ios-design.md` §3–§4.

| Klasör | İçerik |
|---|---|
| `project.yml` | XcodeGen projesi (`xcodegen generate` → `OwnFiles.xcodeproj`), paket `net.balkay.ownfiles` |
| `Core/` | `OwnFilesCore`: platformdan bağımsız mantık (API modelleri, 50 MB parça planı, biçimlendirme, sıralama, arama filtresi, çevrimdışı dizin) ve XCTest testleri. Yalnız Foundation; Linux'ta da derlenir |
| `OwnFiles/App` | Uygulama girişi, sekmeler, arka plan URLSession kancası |
| `OwnFiles/Services` | API istemcisi (Bearer), Keychain, oturum, yükleme kuyruğu, çevrimdışı depo, önbellek, küçük resimler |
| `OwnFiles/Views` | Giriş, gezgin, önizleme (QuickLook), paylaşım, yükleme kaynakları, ayrıntılar/sürümler/yorumlar, hesap |
| `OwnFilesShare/` | Paylaşım uzantısı "OwnFiles'a kaydet" (`net.balkay.ownfiles.share`, M9) |
| `Shared/` | Uygulama ve uzantının ortak kodu: App Group (`group.net.balkay.ownfiles`), Keychain, dosya parçalama |
| `scripts/` | App Store Connect betikleri (`asc_api.py`, `asc_prepare.py`: Bundle ID'ler ve App Groups yeteneği) |

## Derleme ve test

```sh
cd ios
swift test                 # çekirdek testler (macOS ya da Linux)
xcodegen generate          # Xcode projesi
open OwnFiles.xcodeproj
```

GitHub Actions:
- `.github/workflows/ios-build-check.yml`: çekirdek testler, imzasız simülatör derlemesi, uzantının gömülü olması, açılışta çökme denetimi.
- `.github/workflows/ios-testflight.yml`: `main`'e `ios/**` gönderiminde ya da elle; arşivler, imzalar, TestFlight'a yükler.
  Sahibin yapması gerekenler: `../docs/TESTFLIGHT.md`.

## İşlevler (spec §3)

- **M1** Giriş: sunucu adresi (varsayılan `https://balkays.taild9431e.ts.net:8444`), e-posta, parola; jeton Keychain'de.
- **M2** Sekmeler: Ana sayfa, Yıldızlı, Paylaşılanlar, Dosyalar; her sekmede arama (tür, tarih, sahip, yıldız filtreleri).
- **M3** Liste/ızgara, sıralama (ad, değiştirilme, boyut), küçük resimler, aşağı çekip yenileme, ekmek kırıntısı.
- **M4** QuickLook önizleme (önbelleğe indirip), önceki/sonraki.
- **M5** Dosyanın kendisini paylaşım menüsüyle gönderme; bağlantı oluştur/kopyala (süre, parola, indirme izni); kişilerle paylaşım.
- **M6** Fotoğraflar (çoklu), Dosyalar, kamera, belge tarama (PDF); 50 MB parçalı, kaldığı yerden devam eden yükleme, ilerleme.
- **M7** Yeni klasör, yeniden adlandır, taşı, kopyala, kopyasını oluştur, yıldız, çöp/geri yükle/kalıcı sil, ayrıntılar, sürümler, yorumlar.
- **M8** Çevrimdışı kullanılabilir dosyalar (açılışta güncellenir).
- **M9** Paylaşım uzantısı: başka uygulamadan Paylaş → "OwnFiles'a kaydet" → klasör seç → yükle. Sunucuya ulaşılamazsa
  dosyalar App Group gelen kutusuna bırakılır, uygulama açılınca yükleme kuyruğuna alınır.
- **M10** Sunucuya ulaşılamazsa: "Sunucuya ulaşılamıyor — Tailscale bağlı mı?".

Sunucu §4 uçlarını (home, shared-with-me, members, comments, activity, copy-here) henüz sunmuyorsa uygulama
eski uçlara döner ya da "sunucuyu güncelleyin" der.
