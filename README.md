# OwnFiles

Hazırlayan: Mehmet BALKAY

Kendi sunucunuzda çalışan, Google Drive alternatifi kişisel dosya deposu: saf PHP + MySQL sunucu,
web uygulaması, yönetim paneli; sonraki aşamalarda iPhone ve Windows uygulamaları.
OwnCalendar ve OwnMemories'in kardeş uygulamasıdır.

| Klasör | İçerik |
|---|---|
| `web/` | Document root: kurulum (`setup.php`), web uygulaması (`/app/`), yönetim (`/admin/`), REST API (`/api/v1/`), paylaşım (`/f/`) |
| `bin/` | `worker.php` (iş kuyruğu), `cron.php`, `export.php` (klasör yapısıyla dışa aktarma) |
| `server/` | Ubuntu kurulum betiği, Apache ve systemd birimleri, Tailscale paylaşım kurulumu |
| `docs/` | `ARCHITECTURE.md` (sözleşme), `INTEGRATION.md` (uygulamalar arası bağlantı, QR ile eşleştirme), `INSTALL.md` (kurulum), tasarım ve planlar |
| `tests/` | `php tests/run.php` |

Yerel geliştirme: `php -S 127.0.0.1:8080 -t web web/router-dev.php`

Testler: `php tests/run.php` — veritabanı testleri için `OF_TEST_DB_HOST`, `OF_TEST_DB_USER`,
`OF_TEST_DB_PASS` ortam değişkenleri verilir.
