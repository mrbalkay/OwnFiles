#!/usr/bin/env bash
# OwnFiles — Ubuntu Server kurulum betiği (root olarak çalıştırın). OwnMemories ile AYNI sunucuya kurulur ve
# ona dokunmaz: ayrı kod klasörü, ayrı veritabanı/kullanıcı, ayrı depo, ayrı Apache sitesi (yalnız 127.0.0.1:8092),
# ayrı systemd birimleri.
#   sudo bash server/install-ubuntu.sh [--with-office]
# --with-office: Office belgelerinin önizlemesi için LibreOffice (~400 MB) kurar.
set -euo pipefail

if [[ $EUID -ne 0 ]]; then echo "root olarak çalıştırın: sudo bash $0" >&2; exit 1; fi
SRC="$(cd "$(dirname "$0")/.." && pwd)"
DEST="${OF_DEST:-/var/www/ownfiles}"
STORAGE="${OF_STORAGE:-/srv/ownfiles}"
PORT="${OF_PORT:-8092}"
TS_PORT="${OF_TS_PORT:-8444}"
DB_NAME="${OF_DB_NAME:-ownfiles}"
DB_USER="${OF_DB_USER:-ownfiles}"
DB_PASS="${OF_DB_PASS:-$(openssl rand -hex 16)}"
WITH_OFFICE=0
[[ "${1:-}" == "--with-office" ]] && WITH_OFFICE=1

echo "==> Sistem: $(. /etc/os-release && echo "$PRETTY_NAME")"
echo "==> Paketler"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
has_pkg() { apt-cache show "$1" >/dev/null 2>&1; }
DB_PKG=""
command -v mysql >/dev/null || { DB_PKG=mysql-server; has_pkg mysql-server || DB_PKG=mariadb-server; }
HEIF_PKG=""
has_pkg libheif-plugin-libde265 && HEIF_PKG=libheif-plugin-libde265
apt-get install -y -qq apache2 $DB_PKG php libapache2-mod-php php-cli php-mysql php-gd php-zip php-intl php-mbstring php-xml \
  ffmpeg libvips-tools $HEIF_PKG poppler-utils libimage-exiftool-perl util-linux rsync openssl curl
if (( WITH_OFFICE )); then
  apt-get install -y -qq --no-install-recommends libreoffice-core-nogui libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-impress-nogui fonts-dejavu \
    || echo "UYARI: LibreOffice kurulamadı; Office önizlemesi yerine indirme sunulur." >&2
fi

PHPV="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
php -r 'exit(version_compare(PHP_VERSION, "8.1.0", ">=") ? 0 : 1);' || { echo "PHP $PHPV; OwnFiles en az PHP 8.1 ister." >&2; exit 1; }

echo "==> Dosyalar: $DEST"
mkdir -p "$DEST"
rsync -a --exclude '.git' --exclude '.superpowers' --exclude 'web/config/config.php' --exclude 'web/config/installed.lock' --exclude 'storage/' "$SRC/" "$DEST/"
chown -R www-data:www-data "$DEST/web/config"
chown -R root:root "$DEST/server" && chmod -R go-w "$DEST/server"

echo "==> Depo klasörü: $STORAGE"
if [[ -d /srv && "$(findmnt -n -o TARGET --target "$(dirname "$STORAGE")" 2>/dev/null)" == "/" ]]; then
  echo "    Not: $STORAGE kök diskte. Veri diski /srv'ye bağlıysa sorun yok; değilse önce diski bağlayın."
fi
mkdir -p "$STORAGE"/{blobs,derived,uploads,logs,sessions,tmp}
chown -R www-data:www-data "$STORAGE"
chmod 750 "$STORAGE"

echo "==> PHP ayarları (OwnMemories'inkiyle aynı sınırlar)"
INI="/etc/php/$PHPV/apache2/conf.d/90-ownfiles.ini"
[[ -f "/etc/php/$PHPV/apache2/conf.d/90-ownmemories.ini" ]] || cat > "$INI" <<INI
upload_max_filesize = 64M
post_max_size = 64M
memory_limit = 512M
max_execution_time = 300
INI

echo "==> Apache (yalnız 127.0.0.1:$PORT; OwnMemories sitesine dokunulmaz)"
sed -e "s#__DEST__#$DEST#g" -e "s#__PORT__#$PORT#g" "$SRC/server/apache-ownfiles.conf" > /etc/apache2/sites-available/ownfiles.conf
a2enmod -q rewrite headers >/dev/null
a2ensite -q ownfiles >/dev/null
apache2ctl configtest
systemctl reload apache2

echo "==> Veritabanı: $DB_NAME"
mysql -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -e "CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS'; ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS'; GRANT ALL ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost'; FLUSH PRIVILEGES;"

echo "==> systemd birimleri"
for u in ownfiles-worker.service ownfiles-cron.service ownfiles-cron.timer; do
  install -m 0644 "$SRC/server/$u" "/etc/systemd/system/$u"
done
install -m 0644 "$SRC/server/ownfiles-office.service" /etc/systemd/system/ownfiles-office.service
install -m 0644 "$SRC/server/ownfiles-video.service" /etc/systemd/system/ownfiles-video.service
systemctl daemon-reload
systemctl enable --now ownfiles-cron.timer
systemctl enable ownfiles-worker.service
# Office önizlemesi ayrı, ağsız işçide (PrivateNetwork=yes); LibreOffice yoksa kurulmaz.
if command -v soffice >/dev/null; then systemctl enable ownfiles-office.service; fi
# Uzun video kodlamaları ayrı işçide; önizlemeler onların arkasında beklemez.
if command -v ffmpeg >/dev/null; then systemctl enable ownfiles-video.service; fi

echo "==> Tailscale (https://<makine>.<tailnet>.ts.net:$TS_PORT → 127.0.0.1:$PORT)"
if command -v tailscale >/dev/null && tailscale status >/dev/null 2>&1; then
  tailscale serve --bg --https="$TS_PORT" "http://127.0.0.1:$PORT" && tailscale serve status | sed 's/^/    /'
  NAME="$(tailscale status --json 2>/dev/null | php -r '$j = json_decode(stream_get_contents(STDIN), true); echo rtrim($j["Self"]["DNSName"] ?? "", ".");')"
else
  echo "    UYARI: tailscale bağlı değil. Sonra çalıştırın: sudo tailscale serve --bg --https=$TS_PORT http://127.0.0.1:$PORT" >&2
  NAME="<makine>.<tailnet>.ts.net"
fi

cat <<DONE

Kurulum hazır. Sıradaki adımlar:
  1) Tarayıcıda açın: https://$NAME:$TS_PORT/setup.php
       Veritabanı: $DB_NAME   Kullanıcı: $DB_USER   Parola: $DB_PASS
       Depolama klasörü: $STORAGE
       Uygulama adresi: https://$NAME:$TS_PORT
  2) Kurulumdan sonra işçileri başlatın:  sudo systemctl start ownfiles-worker ownfiles-video ownfiles-office
  3) Bağlantıyla paylaşım (Tailscale kullanmayanlar için):  sudo bash $DEST/server/setup-share.sh
  4) YEDEK (ÖNEMLİ): OwnFiles'ı OwnMemories yedeğine ekleyin → docs/INSTALL.md "Yedek"
Bu parolayı not alın; tekrar gösterilmeyecek.
DONE
