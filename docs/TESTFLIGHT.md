# OwnFiles iOS — GitHub'dan TestFlight'a

Hazırlayan: Mehmet BALKAY

iOS uygulaması (ve "OwnFiles'a kaydet" paylaşım uzantısı) Mac gerekmeden GitHub Actions'ta derlenir, imzalanır ve
App Store Connect'e (TestFlight) yüklenir. Kurulum OwnMemories'tekiyle aynıdır, aynı Apple hesabı ve aynı API anahtarı kullanılır.

## Sizin yapmanız gerekenler (4 adım)

### 1. Dört secret'ı OwnFiles deposuna ekleyin

Secret'lar her depoya ayrı eklenir; OwnMemories'e eklenmiş olmaları yetmez. Değerler **OwnMemories'tekilerle aynı**.

GitHub → `mrbalkay/ownfiles` → **Settings** → **Secrets and variables** → **Actions** → **New repository secret**:

| Secret | Değer |
|---|---|
| `APPLE_TEAM_ID` | Apple Developer → Membership details → Team ID (10 karakter) |
| `ASC_ISSUER_ID` | App Store Connect → Kullanıcılar ve Erişim → Entegrasyonlar → App Store Connect API → Issuer ID |
| `ASC_KEY_ID` | Aynı sayfada anahtarın Key ID'si (rolü **Admin** olan anahtar) |
| `ASC_KEY_P8` | `AuthKey_XXXXXXXXXX.p8` dosyasının tüm içeriği (`-----BEGIN PRIVATE KEY-----` dahil) |

Alternatif: OwnMemories'te tek bir `APPLE_DEVELOPER` secret'ı kullanıyorsanız aynısını (satır satır
`APPLE_TEAM_ID=…`, `ASC_ISSUER_ID=…`, `ASC_KEY_ID=…`, `ASC_KEY_P8=…`) buraya da ekleyebilirsiniz.

### 2. App Store Connect'te uygulama kaydını oluşturun

<https://appstoreconnect.apple.com/apps> → **+** → **Yeni Uygulama**:

- Platform: iOS
- Ad: `OwnFiles` (alınmışsa `OwnFiles – Dosyalarım`)
- Birincil dil: Türkçe
- Bundle ID: `net.balkay.ownfiles`
- SKU: `ownfiles`

Bundle ID listede yoksa önce iş akışını bir kez çalıştırın (3. adım): `asc_prepare.py` iki Bundle ID'yi
(`net.balkay.ownfiles` ve paylaşım uzantısı için `net.balkay.ownfiles.share`) App Groups yeteneğiyle oluşturur. Bu ilk
çalıştırma yükleme adımında "uygulama kaydı yok" diye durabilir. Kaydı oluşturduktan sonra yeniden çalıştırın.
Sertifikalar ve profiller otomatik oluşur, elle bir şey yapmanız gerekmez.

### 3. Actions'ın çalışabildiğinden emin olun

macOS derlemesi GitHub Actions dakikası harcar. Şunlardan biri gerekir:

- Depoyu **herkese açık** (public) yapın (macOS dakikaları ücretsiz olur), **ya da**
- Özel depoda GitHub hesabınızda ödeme bilgisi/harcama limiti sorunu olmadığından emin olun
  (Settings → Billing and plans). Özel depoda macOS dakikası 10 kat sayılır: ücretsiz 2.000 dakika, aşağı yukarı 13–20 derleme eder.

Depo → **Actions** sekmesinde iş akışları kapalıysa **Enable** deyin.

Derleme şu durumlarda başlar:

- **Otomatik:** `main` dalına `ios/` altında değişiklik gönderildiğinde (`ios/scripts/**` hariç).
- **Elle:** Actions → **iOS → TestFlight** → **Run workflow**. İsterseniz bir sürüm numarası (ör. `1.0.1`) ve
  TestFlight daveti gidecek e-posta adresi girebilirsiniz.
- `v1.0.1` gibi bir etiket gönderildiğinde de başlar.

Bir derleme yaklaşık 10–15 dakika sürer. Ardından Apple'ın derlemeyi işlemesi 10–30 dakika daha sürer.

### 4. iPhone'a TestFlight ile kurun

1. App Store Connect → OwnFiles → **TestFlight** → **Dahili Test** → bir grup oluşturun ve kendinizi (Apple ID e-postanız) ekleyin.
   Bunu, Run workflow'da `tester_email` alanını doldurarak iş akışına da yaptırabilirsiniz.
2. iPhone'a App Store'dan **TestFlight** uygulamasını kurun, gelen davetle OwnFiles'ı yükleyin.
   **Otomatik Güncellemeler** açıksa yeni derlemeler telefona kendiliğinden gelir.
3. Export Compliance sorusu normalde çıkmaz (`ITSAppUsesNonExemptEncryption = NO`).
4. Uygulamada sunucu adresi olarak `https://balkays.taild9431e.ts.net:8444` gelir; telefonda Tailscale bağlı olmalıdır.
5. Paylaşım uzantısı için: herhangi bir uygulamada Paylaş → **OwnFiles'a kaydet** seçeneğini kullanın. Listede görünmüyorsa
   paylaşım satırının sonundaki **Diğer**'den açın.

## App Group (paylaşım uzantısı için)

Uzantı, jeton ve sunucu adresini uygulamayla `group.net.balkay.ownfiles` App Group'u üzerinden paylaşır. App Store
Connect API App Group oluşturamaz. Grubu imzalama sırasında Xcode kaydeder. Bu olmazsa iş akışı bir uyarı verir ve
derlemeyi grupsuz tamamlar. Bu durumda uygulama tam çalışır, yalnız uzantı "Önce giriş yapın" der. Düzeltmek için:
developer.apple.com → Certificates, IDs & Profiles → Identifiers → **App Groups** → `group.net.balkay.ownfiles` oluşturun,
sonra `net.balkay.ownfiles` ve `net.balkay.ownfiles.share` App ID'lerinde App Groups yeteneğine bu grubu atayın ve
iş akışını yeniden çalıştırın.

## Derleme kontrolü (imzasız, secret gerektirmez)

`iOS derleme ve simülatör testi` iş akışı, `ios/` değişikliği olan her Pull Request'te ve `main` dışındaki dallara
yapılan gönderimlerde çalışır. Çekirdek testleri (`swift test`) koşar, uygulamayı simülatör için derler, paylaşım
uzantısının gömüldüğünü denetler, uygulamayı açar ve çökmediğini kontrol eder.

## Sorun giderme

| Hata | Çözüm |
|---|---|
| `GitHub secret eksik` | 1. adımdaki dört secret'ı kontrol edin |
| `ASC_KEY_P8 geçerli bir özel anahtar değil` | `.p8` dosyasının tamamını, BEGIN/END satırlarıyla birlikte yapıştırın |
| `No Accounts` / `Authentication failed` | Key ID / Issuer ID / .p8 birbirini tutmuyor ya da anahtar iptal edilmiş |
| `Cloud signing permission error` | API anahtarının rolü **Admin** olmalı |
| App Group uyarısı | Yukarıdaki "App Group" bölümü |
| `The bundle version must be higher` | İş akışındaki `BUILD_NUMBER_OFFSET` değerini büyütün |
| `App record not found` / yükleme reddi | 2. adımdaki uygulama kaydını oluşturun |
| İş akışı hiç başlamıyor | 3. adım: Actions açık mı, depo herkese açık mı ya da ödeme ayarı düzgün mü |
