# OwnFiles — Kurulum ve İşletim

Hazırlayan: Mehmet BALKAY

OwnFiles, OwnMemories ile **aynı Ubuntu sunucusuna** kurulur ve ona dokunmaz: ayrı kod klasörü (`/var/www/ownfiles`),
ayrı veritabanı (`ownfiles`), ayrı depo (`/srv/ownfiles`), ayrı Apache sitesi (yalnız `127.0.0.1:8092`) ve ayrı
systemd birimleri. Erişim yalnız Tailscale üzerindendir; yedeği OwnMemories'in yedek sistemi alır.

| | Adres |
|---|---|
| OwnMemories (değişmez) | `https://<makine>.<tailnet>.ts.net` |
| **OwnFiles** | `https://<makine>.<tailnet>.ts.net:8444` |
| OwnMemories paylaşım (Funnel) | `https://<makine>.<tailnet>.ts.net:8443/s/…` |
| **OwnFiles paylaşım (Funnel)** | `https://<makine>.<tailnet>.ts.net:10000/f/…` |

## A. Kurulum

1. Disk: veri diski `/srv`'ye bağlı olmalı (OwnMemories ile aynı disk; `findmnt /srv`).
2. Kodu alın ve kurun:
   ```bash
   cd ~ && git clone https://github.com/mrbalkay/OwnFiles.git && cd OwnFiles
   sudo bash server/install-ubuntu.sh --with-office
   ```
   `--with-office` Word/Excel/PowerPoint önizlemesi için LibreOffice'i (~400 MB) kurar; istemezseniz yazmayın
   (Office dosyaları yine indirilebilir, iPhone'da zaten açılır).
3. Betiğin sonunda yazan adresi açın (`https://<makine>…:8444/setup.php`) ve veritabanı parolasını, depo klasörünü
   (`/srv/ownfiles`) ve uygulama adresini girin; yönetici hesabınızı oluşturun.
4. İşçileri başlatın: `sudo systemctl start ownfiles-worker ownfiles-video ownfiles-office` (`ownfiles-video` uzun video
   kodlamalarını ayrı yapar; `ownfiles-office` yalnız `--with-office` ile; Office belgelerini **ağ bağlantısı olmadan** PDF'e
   çevirir, veritabanına Unix soketiyle bağlanır)
5. Yönetim → Sistem'de araçların (vips, ffmpeg, ffprobe, pdftoppm, pdfinfo, exiftool, soffice) "var" olduğunu görün.

### Hızlı video oynatma (büyük videolar, HEVC/H.265)

100–200 MB'lık videoların geç açılmasının iki nedeni vardır: telefon/araç kamerası MP4'lerinde "moov" bilgisinin dosyanın
**sonunda** olması (tarayıcı oynatmaya başlamadan dosyanın sonunu ister) ve evdeki bağlantının sınırlı **yükleme hızı**.
İşçi her yeni videoyu `ffprobe` ile yoklar ve düşük öncelikle (`nice`) şu kopyaları üretir (`/srv/ownfiles/derived/video/`):

- **720p akış kopyası** (`<sha256>-720.mp4`): H.264 ~2,5 Mbps + AAC, `+faststart`. Görüntüleyici ve paylaşım sayfası varsayılan
  olarak ("Otomatik" kalite) bunu oynatır; 200 MB'lık bir video tipik olarak birkaç kat küçülür ve hemen başlar. Tarayıcının
  oynatamadığı HEVC/H.265 (ya da PCM sesli) videolar da böylece oynar. Zaten küçük ve düşük bit hızlı videolar için üretilmez.
- **Kayıpsız faststart kopyası** (`<sha256>-fs.mp4`): oynatılabilir ama moov'u sonda olan MP4/MOV için yeniden kodlamadan
  (`-c copy -movflags +faststart`) birkaç saniyede üretilir; "Orijinal" kalite bununla anında başlar.
- **Tam çözünürlüklü web kopyası** (`<sha256>.mp4`, ≤ 1920 px): yalnız oynatılamayan bir video "Orijinal" kalitede
  istenince üretilir.

Kopya hazırlanırken görüntüleyici "Video tarayıcı için hazırlanıyor…" gösterir (oynatılabilir videolar beklemeden orijinalden
oynar); "İndir" her zaman orijinali verir. Uzun bir video dakikalarca CPU kullanabilir; kodlamayı ayrı `ownfiles-video` işçisi (yoksa `ownfiles-worker`
ya da cron) yapar, böylece yeni yüklemelerin önizlemeleri kodlamanın bitmesini beklemez. Güncellemeden önce yüklenmiş videolar için işler, güncellemeden sonra işçi tarafından **bir kez kendiliğinden**
kuyruğa konur; elle de çalıştırılabilir:

```bash
sudo -u www-data php /var/www/ownfiles/bin/transcode-videos.php --dry-run   # kaç iş konacak
sudo -u www-data php /var/www/ownfiles/bin/transcode-videos.php             # işleri kuyruğa koy
```

(Yönetim → "Önizlemeleri yeniden üret" de aynısını yapar.) Kopyalar yeniden üretilebilir; yedeğe girmeleri gerekmez. Disk:
720p kopya genelde orijinalin %10–30'u kadardır; faststart kopyası orijinal boyutundadır (yalnız moov'u sonda olan oynatılabilir
videolar için).

### Dosyaların kendi tarihi

Listelerde "Tarih" dosyanın kopyalandığı gün değil, **kendi tarihidir**: fotoğrafın EXIF çekim tarihi (HEIC dahil), videonun
kayıt zamanı, PDF/Office belgesinin oluşturulma tarihi; bunlar yoksa dosya adındaki tarih (`FILE220308-184825…`,
`IMG_20220308_184825…`), yoksa yüklerken tarayıcının/telefonun bildirdiği dosya tarihi, en son yükleme zamanı. Saat bilgisi
olmayan tarihler Türkiye saati sayılır (başka bir saat dilimi için `web/config/config.php` içinde `'dates' => ['timezone' => 'Europe/Berlin']`).
`exiftool` (kurulum betiği `libimage-exiftool-perl` paketini kurar) en geniş desteği verir; yoksa PHP ve yerleşik okuyucu
kullanılır. Güncellemeden önce yüklenmiş dosyaların tarihleri güncellemeden sonra işçi tarafından bir kez kendiliğinden
doldurulur; elle:

```bash
sudo -u www-data php /var/www/ownfiles/bin/backfill-dates.php --dry-run
sudo -u www-data php /var/www/ownfiles/bin/backfill-dates.php
```

Betik `tailscale serve --bg --https=8444 http://127.0.0.1:8092` komutunu kendisi çalıştırır. OwnMemories'in 443
portundaki yayını etkilenmez; kontrol: `tailscale serve status`.

## B. Bağlantıyla paylaşım (Tailscale kullanmayanlar için)

```bash
sudo bash /var/www/ownfiles/server/setup-share.sh
```
Yalnız `/f/<token>` sunan ayrı bir Apache sitesi (`127.0.0.1:8093`) kurulur, uygulamanın ve API'nin bu porttan
**açılmadığını** betik kendisi dener, sonra yalnız bu port Tailscale Funnel ile `10000` portundan internete açılır.
Funnel izni OwnMemories için zaten verildiyse ek işlem gerekmez; verilmediyse OwnMemories `docs/INSTALL.md` →
"Bağlantıyla paylaş" bölümündeki izin adımını uygulayın. Durum: `--status`, kapatma: `--off`.

Bağlantılar: süre (1/7/30/90 gün ya da süresiz), isteğe bağlı parola, "indirmeye izin ver". Bağlantı yalnız
oluşturulurken gösterilir (sunucuda yalnız özeti saklanır). Klasör paylaşımında yalnız o klasörün altı görünür.

## C. Yedek (ÖNEMLİ)

OwnFiles'ın kendi yedek sistemi yoktur; **OwnMemories'in yedek sistemi** (restic, aynı hedefler, panel, geri yükleme
testi) OwnFiles'ı da kapsar. OwnMemories'te ek uygulama desteği geldikten sonra bir kez:

```bash
echo 'BACKUP_EXTRA_APPS="ownfiles:/var/www/ownfiles/web/config/config.php"' | sudo tee -a /etc/ownmemories/backup.env
sudo systemctl start ownmemories-backup.service
```
Her gece aynı yedekte: `ownfiles` veritabanı dökümü + `/srv/ownfiles/blobs`. Küçük resimler (`derived/`) yeniden
üretilebildiği için yedeğe girmez. OwnFiles Yönetim → Genel bakış yedek durumunu gösterir; "OwnFiles henüz yedeğe
eklenmedi" uyarısı görünüyorsa yukarıdaki adım yapılmamıştır.

> OwnMemories tarafındaki destek ayrı bir PR'dır (bkz. OwnFiles planı, Görev 15). Gelene kadar ara çözüm:
> `sudo -u www-data php /var/www/ownfiles/bin/export.php --user=<e-posta> --to=/mnt/harici/ownfiles` ile düz kopya.

## D. Bir sorun olduğunda geri dönüş

| Durum | Ne yapılır | Süre |
|---|---|---|
| Yanlışlıkla silindi / taşındı / adı değişti | Alttaki bildirimde **Geri al** (10 sn) | anında |
| Silineli birkaç gün oldu | **Çöp kutusu** → Geri yükle (30 gün) | anında |
| Dosyanın eski hali lazım | Dosya → ⋯ → **Sürümler** → İndir / Geri yükle (son 30 gün + son 10 sürüm) | anında |
| Çöpten de silinmiş | Gece yedeğinden geri yükleme: OwnMemories `server/restore.sh --app ownfiles` | dakikalar |
| Disk bozuldu / sunucu gitti | Yeni sunucuda A bölümü + yedekten tam geri yükleme | saatler |
| Yedek sistemine erişilemiyor | `bin/export.php` ile alınmış düz kopyadan dosyalar doğrudan okunur | — |

Her gece **bütünlük denetimi** çalışır: veritabanındaki her içerik diskte mi, boyutu doğru mu; ayrıca her gece bir dilim
dosyanın SHA-256'sı yeniden hesaplanır. Sorun varsa Yönetim → Genel bakış kırmızı olur, Yönetim → Sistem etkilenen
dosyaları listeler; o dosyalar yedekten geri yüklenir.

## E. Güncelleme

```bash
cd ~/OwnFiles && git pull && sudo bash server/update.sh
```
Yapılandırma ve depo korunur; veritabanı değişiklikleri ilk istekte kendiliğinden uygulanır.

## F. Kullanıcılar ve kota

Yönetim → Kullanıcılar: kullanıcı ekleme (ör. eşiniz), parola sıfırlama, kota (GB; boş = sınırsız), askıya alma.
Kota; eski sürümleri ve çöpteki dosyaları da sayar (gerçek disk kullanımı). Aynı içerik birden çok yerde olsa da diskte
bir kez durur; kazanç Yönetim → Genel bakış'ta "Tek kopya kazancı" olarak görünür.

## G. Sorun giderme

| Belirti | Kontrol |
|---|---|
| Adres açılmıyor | Telefonda/bilgisayarda Tailscale bağlı mı? Sunucuda `tailscale serve status` 8444'ü gösteriyor mu? |
| 502 / boş sayfa | `sudo systemctl status apache2`, `/var/log/apache2/ownfiles-error.log` |
| Video oynatılamıyor / hep "hazırlanıyor" | `ffmpeg -version`; `sudo systemctl status ownfiles-worker`; Yönetim → İşler (`proxy`/`remux`/`transcode` başarısız mı?) |
| Video hâlâ yavaş açılıyor | Yönetim → İşler'de `proxy` işi bitti mi? `php bin/transcode-videos.php --dry-run`; tarayıcı geliştirici araçlarında yanıtın `X-Video-Variant: proxy` olduğunu görün |
| Dosya tarihleri yükleme günü görünüyor | Yönetim → İşler'de `meta` işleri bitti mi? `php bin/backfill-dates.php --dry-run`; Sistem → araçlarda `ffprobe`/`exiftool`/`pdfinfo` |
| Küçük resim yok | `sudo systemctl status ownfiles-worker`; Yönetim → İşler → başarısızlar; Yönetim → Sistem → araçlar |
| Office önizlemesi "yok" | `install-ubuntu.sh --with-office` ya da `sudo apt install libreoffice-core-nogui libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-impress-nogui`, sonra Sistem → "Araçları yeniden tara" |
| Paylaşım bağlantısı dışarıdan açılmıyor | `sudo bash /var/www/ownfiles/server/setup-share.sh --status` (Funnel 10000 açık mı?) |
| Çok giriş denemesi uyarısı | 15 dakika bekleyin (IP + e-posta başına 10 deneme) |
