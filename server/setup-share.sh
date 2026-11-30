#!/usr/bin/env bash
# OwnFiles — bağlantıyla paylaşım ucunu kurar: yalnız /f/<token> sunan ayrı Apache sitesi (127.0.0.1:8093) ve
# Tailscale Funnel ile yalnız bu portun internete açılması (https://<makine>.<tailnet>.ts.net:10000).
#   sudo bash server/setup-share.sh            # kur ve Funnel'ı sor
#   sudo bash server/setup-share.sh --funnel   # sormadan aç
#   sudo bash server/setup-share.sh --status | --off
# Not: OwnMemories Funnel'da 8443'ü kullanır; Funnel yalnız 443/8443/10000 açabildiği için OwnFiles 10000'i kullanır.
set -euo pipefail
if [[ $EUID -ne 0 ]]; then echo "root olarak çalıştırın: sudo bash $0" >&2; exit 1; fi

SRC="$(cd "$(dirname "$0")/.." && pwd)"
DEST="${OF_DEST:-/var/www/ownfiles}"
PORT="${OF_SHARE_PORT:-8093}"
FPORT="${OF_FUNNEL_PORT:-10000}"
SITE=/etc/apache2/sites-available/ownfiles-share.conf
MODE="ask"
case "${1:-}" in
  --funnel) MODE="on" ;; --status) MODE="status" ;; --off) MODE="disable" ;; "") ;;
  *) echo "Bilinmeyen seçenek: $1 (--funnel | --status | --off)" >&2; exit 1 ;;
esac
say() { printf '\n\033[1m%s\033[0m\n' "$*"; }
ok() { printf '  \033[32m✓\033[0m %s\n' "$*"; }
warn() { printf '  \033[33m!\033[0m %s\n' "$*"; }

[[ -f "$DEST/web/config/config.php" ]] || { echo "Kurulum bulunamadı (önce install-ubuntu.sh ve setup.php)" >&2; exit 1; }
[[ "$FPORT" =~ ^(8443|10000)$ ]] || { echo "Funnel portu 8443 veya 10000 olmalı (443 tüm uygulamayı açar)." >&2; exit 1; }

ts_name() {
  command -v tailscale >/dev/null || return 1
  tailscale status --json 2>/dev/null | php -r '$j = json_decode(stream_get_contents(STDIN), true); $n = rtrim($j["Self"]["DNSName"] ?? "", "."); if ($n === "") exit(1); echo $n;'
}
set_base_url() {  # $1 = adres
  OF_URL="$1" sudo -u www-data -E php -r 'require $argv[1] . "/web/includes/core.php"; site_setting_set("share.base_url", getenv("OF_URL") ?: null); echo "  share.base_url = " . (getenv("OF_URL") ?: "(app.url)") . "\n";' "$DEST"
}

if [[ "$MODE" == "status" ]]; then
  [[ -f /etc/apache2/sites-enabled/ownfiles-share.conf ]] && ok "paylaşım sitesi etkin (127.0.0.1:$PORT)" || warn "paylaşım sitesi kurulu değil"
  command -v tailscale >/dev/null && tailscale funnel status 2>&1 | sed 's/^/  /'
  exit 0
fi
if [[ "$MODE" == "disable" ]]; then
  tailscale funnel --https="$FPORT" off 2>/dev/null || true
  set_base_url ""
  ok "Funnel kapatıldı; yeni bağlantılar yalnız tailnet içinde açılır."
  exit 0
fi

say "1/3 Apache paylaşım sitesi (yalnız 127.0.0.1:$PORT)"
a2enmod -q rewrite remoteip headers >/dev/null
sed -e "s#__DEST__#$DEST#g" -e "s#__PORT__#$PORT#g" "$SRC/server/apache-ownfiles-share.conf" > "$SITE"
a2ensite -q ownfiles-share >/dev/null
apache2ctl configtest >/dev/null 2>&1 || { apache2ctl configtest; a2dissite -q ownfiles-share; exit 1; }
systemctl reload apache2
sleep 1
c1=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/f/AAAAAAAAAAAAAAAAAAAAAA" || true)
c2=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/api/v1/ping" || true)
c3=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/login.php" || true)
c4=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/app/" || true)
[[ "$c1" == "404" ]] && ok "paylaşım sayfası yanıt veriyor (geçersiz bağlantı → 404)" || warn "paylaşım sayfası HTTP $c1 döndü (beklenen 404)"
if [[ "$c2" == "200" || "$c3" == "200" || "$c4" == "200" ]]; then
  echo "GÜVENLİK: uygulama paylaşım portundan açılıyor (API $c2, giriş $c3, app $c4)! Site kapatılıyor." >&2
  a2dissite -q ownfiles-share; systemctl reload apache2; exit 1
fi
ok "uygulama, giriş ve API bu porttan erişilemiyor"

say "2/3 Paylaşım adresi"
if name="$(ts_name)"; then set_base_url "https://$name:$FPORT"; else warn "Tailscale adı bulunamadı; adres yazılmadı."; fi

say "3/3 Tailscale Funnel (yalnız $FPORT → 127.0.0.1:$PORT)"
if [[ "$MODE" == "ask" ]]; then
  read -r -p "  Paylaşım ucu şimdi internete açılsın mı? [e/H] " ans || ans=""
  [[ "$ans" =~ ^[eEyY] ]] && MODE="on" || MODE="off"
fi
if [[ "$MODE" == "on" ]]; then
  if tailscale funnel --bg --https="$FPORT" "http://127.0.0.1:$PORT"; then
    ok "Funnel açık. Telefonda Wi-Fi ve Tailscale kapalıyken bir bağlantıyı açarak deneyin."
  else
    warn "Funnel açılamadı. Tailscale yönetim panelinde Funnel iznini verin (docs/INSTALL.md → Paylaşım) ve tekrar çalıştırın."
  fi
else
  ok "Funnel kapalı bırakıldı; bağlantılar yalnız tailnet içinde açılır. Açmak için: sudo bash $0 --funnel"
fi
