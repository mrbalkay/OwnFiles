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

- **M1** Giriş: sunucu adresi (örnek `https://<makine>.<tailnet>.ts.net:8444`), e-posta, parola; jeton Keychain'de.
- **M2** Sekmeler: **Dosyalar** (açılışta seçili, kök klasör), Ana sayfa (önerilenler), Yıldızlı, Paylaşılanlar; her sekmede
  arama (tür, tarih, sahip, yıldız filtreleri).
- **M3** Her klasör ekranında önce **Klasörler** (kutucuk ızgarası), sonra **Dosyalar** (küçük resimli liste ya da ızgara);
  sıralama Tarih / Ad / Boyut. Tarih dosyanın **kendi tarihidir** (`node.date`: EXIF çekim, video kayıt, PDF/Office
  oluşturma, dosya adı…; ARCHITECTURE §3.1), yükleme tarihi Ayrıntılar'dadır. Bağlam menüsü önizlemeli, kaydırma
  işlemleri, iskelet yükleme durumu, aşağı çekip yenileme, ekmek kırıntısı.
- **M4** Videolar indirilmeden akışla oynatılır (AVPlayer, `nodes/{id}/video?quality=auto|original`, Bearer başlığı):
  "Otomatik" sunucunun 720p akış kopyası, "Orijinal" +faststart kopya; hazırlanıyorsa 5 sn'de bir yeniden sorulur,
  eski sunucuda indirip açılır. Diğer dosyalar QuickLook ile (önbelleğe indirip); önceki/sonraki.
- **M5** Dosyanın kendisini paylaşım menüsüyle gönderme; bağlantı oluştur/kopyala (süre, parola, indirme izni); kişilerle paylaşım.
- **M6** Fotoğraflar (çoklu), Dosyalar, kamera, belge tarama (PDF); 50 MB parçalı, kaldığı yerden devam eden yükleme, ilerleme.
  Yüklemede dosyanın özgün tarihi `modified_at` olarak gönderilir (Fotoğraflar: kitaplık izni varsa PHAsset çekim tarihi;
  Dosyalar: dosyanın tarihi). Dosyanın içinde tarih varsa sunucu onu tercih eder.
- **M7** Yeni klasör, yeniden adlandır, taşı, kopyala, kopyasını oluştur, yıldız, çöp/geri yükle/kalıcı sil, ayrıntılar, sürümler, yorumlar.
- **M8** Çevrimdışı kullanılabilir dosyalar (açılışta güncellenir).
- **M9** Paylaşım uzantısı: başka uygulamadan Paylaş → "OwnFiles'a kaydet" → klasör seç → yükle. Sunucuya ulaşılamazsa
  dosyalar App Group gelen kutusuna bırakılır, uygulama açılınca yükleme kuyruğuna alınır.
- **M10** Sunucuya ulaşılamazsa: "Sunucuya ulaşılamıyor — Tailscale bağlı mı?".

Sunucu §4 uçlarını (home, shared-with-me, members, comments, activity, copy-here) henüz sunmuyorsa uygulama
eski uçlara döner ya da "sunucuyu güncelleyin" der.
