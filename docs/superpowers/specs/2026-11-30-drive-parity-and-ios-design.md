# OwnFiles — Google Drive Eşdeğerliği (Web) ve iOS Uygulaması

Hazırlayan: Mehmet BALKAY
Tarih: 2026-11-30 · Durum: Sahibin talebiyle (2026-11-30: "Google Drive özelliklerini %100 uygula, mobil uygulamayı başlat, soru sormadan TestFlight'a kadar tamamla")

## 1. Amaç

OwnFiles'ın işlevselliği Google Drive ile aynı olsun; yalnız adı ve görünümü farklı. Aynı anda iPhone uygulaması
(Google Drive iOS uygulamasının işlevleri) başlatılır ve GitHub Actions ile TestFlight'a gönderilir.

Temel tasarım (`2026-11-30-ownfiles-design.md`) ve sözleşme (`docs/ARCHITECTURE.md`) geçerlidir; bu belge onları genişletir.

## 2. Kapsam — Web (Drive web işlevleri)

| # | Drive işlevi | OwnFiles karşılığı |
|---|---|---|
| W1 | Kişilerle paylaşma (Görüntüleyen / Yorumcu / Düzenleyen), "Benimle paylaşılanlar" | OwnFiles kullanıcıları arasında düğüm (dosya/klasör) paylaşımı; klasör paylaşımı alt öğelere miras kalır. Düzenleyen: yükleme, yeni klasör, yeniden adlandırma, taşıma (paylaşılan ağaç içinde), çöpe atma. Sahibin kotası kullanılır. Sahiplik devri yok |
| W2 | Ayrıntılar ve Etkinlik paneli | Sağ panel: tür, boyut, konum, sahip, oluşturma/değiştirme, sürüm sayısı, kimlerle paylaşıldığı, açıklama; Etkinlik: kim ne zaman ne yaptı |
| W3 | Yorumlar | Dosyalara yorum (önizleyicide yan panel); yorumcu ve üstü yazabilir; yorum sahibi ve dosya sahibi silebilir |
| W4 | Kısayol ekle | `kind = 'shortcut'` düğüm, hedef düğüme işaret eder; açınca hedef açılır; hedef silinirse "bulunamadı" |
| W5 | Klasör rengi, açıklama | `color` (Drive'daki 24 renkten 12'si), `description` (≤ 1000) |
| W6 | Gelişmiş arama | Tür (klasör, belge, e-tablo, sunum, PDF, resim, video, ses, arşiv, kısayol), değiştirilme tarihi (bugün, 7 gün, 30 gün, bu yıl, geçen yıl, aralık), sahip (ben / başkaları), yıldızlı, konum (klasör içinde); arama kutusunda öneri listesi ve filtre çipleri |
| W7 | Depolama sayfası | Kota kullanımı + en büyük dosyalar (boyuta göre, sayfalı), çöpün ve eski sürümlerin kapladığı yer, "Çöpü boşalt" |
| W8 | Ana sayfa (Önerilen) | Son açılan/düzenlenen dosyalar ve sık kullanılan klasörler (son 30 günün etkinliğinden) |
| W9 | Yeni → Metin belgesi | Tarayıcıda düzenlenen `.txt`/`.md` belgesi; otomatik kaydetme her kaydetmede sürüm oluşturur (aynı dakikadakiler birleşir). Google Dokümanlar/E-Tablolar/Slaytlar düzenleyicileri **kapsam dışı** (bkz. §5) |
| W10 | Önizleyici | Yakınlaştırma (resim), tam ekran, yazdır (PDF/resim/metin), ayrıntılar ve yorumlar paneli, klavye ile önceki/sonraki |
| W11 | Seçim ve klavye | Fareyle alan seçimi (lasso), Drive kısayolları (`/` ara, `Shift+F` yeni klasör, `U` dosya yükle, `I` klasör yükle, `S` yıldız, `Z` taşı, `N` yeniden adlandır, `Shift+Z` kısayol ekle, `Delete` çöp, `Ctrl+C`/`Ctrl+V` kopyala/yapıştır klasöre, `?` kısayol listesi) |
| W12 | Sürümleri yönet → Yeni sürüm yükle | Sürümler penceresinde dosya seçip aynı düğüme yeni sürüm |
| W13 | Kopyasını oluştur | Tek tıkla aynı klasörde "ad kopyası" |
| W14 | Bağlantıyı kopyala | Menüde hızlı bağlantı oluşturma ve panoya kopyalama |
| W15 | Klasör olarak indir | Var (zip) |

## 3. Kapsam — iOS (Drive iOS işlevleri)

SwiftUI, iOS 17+, XcodeGen, bundle `net.balkay.ownfiles`, OwnMemories'in iOS düzeni (`ios/project.yml`, `ios/OwnFiles`,
`ios/Core` Swift paketi + testler, `ios/scripts`). Türkçe arayüz.

| # | İşlev |
|---|---|
| M1 | Giriş: sunucu adresi (varsayılan `https://<makine>.<tailnet>.ts.net:8444`), e-posta, parola → `auth/login` (platform `ios`), jeton Keychain'de; çıkış |
| M2 | Sekmeler: Ana sayfa (önerilen), Yıldızlı, Paylaşılanlar (benimle paylaşılanlar), Dosyalar; arama tüm ekranlarda |
| M3 | Klasörde gezinme: liste/ızgara, sıralama, küçük resimler, aşağı çekip yenileme, ekmek kırıntısı başlığı |
| M4 | Önizleme: QuickLook ile tüm türler (PDF, Office, resim, video, ses, metin); resimde yakınlaştırma; önceki/sonraki |
| M5 | Paylaş: dosyanın kendisini iOS paylaşım menüsüyle (WhatsApp vb.); bağlantı oluştur/kopyala (süre, parola); kişilerle paylaş (W1) |
| M6 | Yükleme: Fotoğraflar'dan (PhotosPicker, çoklu), Dosyalar'dan (fileImporter), kamera, **belge tara** (VisionKit → PDF); parçalı ve kaldığı yerden devam eden yükleme, ilerleme |
| M7 | Düzenleme: yeni klasör, yeniden adlandır, taşı, kopyala, yıldızla, çöpe at, çöpten geri yükle/kalıcı sil, ayrıntılar, sürümler, yorumlar (okuma/yazma) |
| M8 | Çevrimdışı kullanılabilir yap: dosyayı uygulama kapsayıcısına indirir, rozet gösterir, açılışta günceller |
| M9 | Paylaşım uzantısı: başka uygulamadan "OwnFiles'a kaydet" (klasör seçerek yükleme) |
| M10 | Tailscale bağlı değilse anlaşılır uyarı |

Kapsam dışı (sonraki adım): iOS "Dosyalar" uygulaması entegrasyonu (File Provider), Windows uygulaması.

## 4. API sözleşmesi eklemeleri (web ve iOS aynı sözleşmeyi kullanır)

Node nesnesine eklenen alanlar: `owner:{id,name}`, `access:"owner"|"editor"|"commenter"|"viewer"`, `shared:bool`
(sahibin düğümü en az bir kişiyle paylaşılmış mı), `color:string|null`, `description:string|null`,
`shortcut_target_id:string|null` (`kind:"shortcut"` için), `comment_count:int`.

| Metot | Yol | Gövde | Yanıt |
|---|---|---|---|
| GET | `nodes/{id}/members` | – | `{owner:{id,name,email}, members:[{user_id,name,email,role,inherited_from:null\|id}]}` |
| POST | `nodes/{id}/members` | `{email, role:"viewer"\|"commenter"\|"editor"}` | 201 `{member}`; kullanıcı yoksa 404 `user_not_found`; yalnız sahip ya da düzenleyen |
| PATCH · DELETE | `nodes/{id}/members/{userId}` | `{role}` | `{member}` / `{ok}`; üye kendini çıkarabilir |
| GET | `shared-with-me` | – | `{nodes:[Node]}` (bana doğrudan paylaşılan kökler) |
| GET · POST | `nodes/{id}/comments` | `{body}` (≤ 4000) | `{comments:[{id,user:{id,name},body,created_at}]}` / 201 `{comment}` |
| DELETE | `comments/{id}` | – | `{ok}` |
| GET | `nodes/{id}/activity` | `limit≤200` | `{activity:[{at,user:{id,name},action,detail,node:{id,name}}]}` (`node`: etkinliğin ait olduğu öğe; klasörde alt öğe olabilir) |
| GET | `search` | `q`, `type`, `modified` (`today\|7d\|30d\|this_year\|last_year`), `after`, `before`, `owner=me\|others`, `starred=1`, `in=<klasör>` | `{nodes}` |
| GET | `storage` | `limit≤200`, `offset` | `{used_bytes, quota_bytes, trash_bytes, versions_bytes, files:[Node]}` (boyuta göre) |
| GET | `home` | – | `{recent:[Node], folders:[Node]}` |
| POST | `shortcuts` | `{target_id, parent_id}` | 201 `{node}` |
| POST | `files/text` | `{parent_id, name, content}` | 201 `{node}` |
| GET · PUT | `nodes/{id}/text` | PUT `{content, if_version}` | `{content, node}` / `{node}` (≤ 5 MB metin) |
| PATCH | `nodes/{id}` | ek alanlar: `color`, `description` | `{node}` |
| POST | `nodes/{id}/copy-here` | – | 201 `{node}` ("ad kopyası") |

Yetki kuralı: bir düğüme erişim = sahibi olmak ya da kendisine veya bir üst klasörüne üyelik (en yüksek rol geçerli).
Başkasının erişemediği düğüm 404. Paylaşılan ağaçta düzenleyenin oluşturduğu düğümün sahibi ağacın sahibidir
(Drive'ın paylaşılan klasör davranışı), `created_by` ayrıca saklanır.

## 5. Bilerek kapsam dışı (dürüst sınırlar)

- **Google Dokümanlar / E-Tablolar / Slaytlar düzenleyicileri:** bunlar başlı başına büyük ürünler. Office dosyaları
  önizlenir ve indirilir; tarayıcıda düzenleme için sonraki adımda kendi sunucunda çalışan Collabora Online veya
  OnlyOffice entegrasyonu önerilir (WOPI). W9 basit metin belgesi sunar.
- E-posta bildirimleri, Gmail/Takvim entegrasyonu, yapay zekâ özetleri, kurumsal etiketler/onaylar, spam klasörü.
- Sahiplik devri.

## 6. Kısıtlar ve teslim

- Sunucu: saf PHP, mevcut düzen; her yeni uç TDD (`php tests/run.php`, MySQL). Web: saf JS, mevcut modüller.
- iOS derleme ve TestFlight: OwnMemories'teki iş akışlarının uyarlaması (`ios-build-check.yml`, `ios-testflight.yml`,
  `ios/scripts/asc_*.py`). TestFlight için sahibin yapması gerekenler: OwnFiles deposuna `APPLE_TEAM_ID`, `ASC_ISSUER_ID`,
  `ASC_KEY_ID`, `ASC_KEY_P8` secret'ları (OwnMemories'teki değerlerle aynı), App Store Connect'te `net.balkay.ownfiles`
  uygulama kaydı ve GitHub Actions'ın çalışması (depo herkese açık ya da faturalama düzeltilmiş).
