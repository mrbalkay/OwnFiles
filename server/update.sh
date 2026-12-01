#!/usr/bin/env bash
# OwnFiles güncelleme: depodaki son kodu çalışan kuruluma kopyalar ve işçiyi yeniden başlatır.
#   cd ~/OwnFiles && git pull && sudo bash server/update.sh
# Yapılandırma (web/config) ve depo korunur; veritabanı migrasyonları ilk istekte kendiliğinden uygulanır.
set -euo pipefail
if [[ $EUID -ne 0 ]]; then echo "root olarak çalıştırın: sudo bash $0" >&2; exit 1; fi
SRC="$(cd "$(dirname "$0")/.." && pwd)"
DEST="${OF_DEST:-/var/www/ownfiles}"
[[ -f "$DEST/web/config/config.php" ]] || { echo "Kurulum bulunamadı: $DEST (önce install-ubuntu.sh)" >&2; exit 1; }
rsync -a --delete --exclude '.git' --exclude '.superpowers' --exclude 'web/config/config.php' --exclude 'web/config/installed.lock' \
  --exclude 'storage/' --exclude 'web/storage/' --exclude 'tests/e2e/screens/' "$SRC/" "$DEST/"
chown -R www-data:www-data "$DEST/web/config"
chown -R root:root "$DEST/server" && chmod -R go-w "$DEST/server"
for u in ownfiles-worker.service ownfiles-office.service ownfiles-video.service ownfiles-cron.service ownfiles-cron.timer; do install -m 0644 "$DEST/server/$u" "/etc/systemd/system/$u"; done
systemctl daemon-reload
PORT="$(sed -n 's/^Listen 127\.0\.0\.1:\([0-9]*\).*/\1/p' /etc/apache2/sites-available/ownfiles.conf | head -1)"
sed -e "s#__DEST__#$DEST#g" -e "s#__PORT__#${PORT:-8092}#g" "$DEST/server/apache-ownfiles.conf" > /etc/apache2/sites-available/ownfiles.conf
if [[ -f /etc/apache2/sites-enabled/ownfiles-share.conf ]]; then
  SPORT="$(sed -n 's/^Listen 127\.0\.0\.1:\([0-9]*\).*/\1/p' /etc/apache2/sites-available/ownfiles-share.conf | head -1)"
  sed -e "s#__DEST__#$DEST#g" -e "s#__PORT__#${SPORT:-8093}#g" "$DEST/server/apache-ownfiles-share.conf" > /etc/apache2/sites-available/ownfiles-share.conf
fi
apache2ctl configtest && systemctl reload apache2
systemctl restart ownfiles-worker 2>/dev/null || true
if command -v ffmpeg >/dev/null; then systemctl enable --now ownfiles-video.service 2>/dev/null || true; systemctl restart ownfiles-video 2>/dev/null || true; fi
if command -v soffice >/dev/null; then systemctl enable --now ownfiles-office.service 2>/dev/null || true; systemctl restart ownfiles-office 2>/dev/null || true; fi
echo "Güncellendi: $(git -C "$SRC" log -1 --format='%h %s')"
