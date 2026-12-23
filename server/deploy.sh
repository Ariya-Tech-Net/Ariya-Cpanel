#!/usr/bin/env bash
# Ariya Panel — deploy / update, as the panel user (no root needed).
#   bash server/deploy.sh
# Needs server/panel.env and one run of `sudo bash server/setup-root.sh`.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
DIR=$(dirname "$HERE")
[ -f "$HERE/panel.env" ] || { echo "Missing $HERE/panel.env — copy panel.env.example and edit it."; exit 1; }
# shellcheck disable=SC1091
. "$HERE/panel.env"
BASE=${BASE_DOMAIN:?BASE_DOMAIN is not set in panel.env}
SERVER_IP=${SERVER_IP:-$(hostname -I | awk '{print $1}')}
MAIL_HOST=${MAIL_HOST:-mail.$BASE}
API=${API_DOMAIN:-api.$BASE}
export NUXT_PORT=${NUXT_PORT:-3120} PANEL_PM2_NAME=${PANEL_PM2_NAME:-AriyaCpanel}
[ -s "$HOME/.nvm/nvm.sh" ] && { export NVM_DIR="$HOME/.nvm"; . "$NVM_DIR/nvm.sh" >/dev/null; }

# Private DynamicUI packages: point git at the credentialed URLs for this run only
# (nothing is written to ~/.gitconfig). Both the https and ssh spellings are mapped.
n=0
map() { export "GIT_CONFIG_KEY_$n=url.$1.insteadOf" "GIT_CONFIG_VALUE_$n=$2"; n=$((n+1)); }
if [ -n "${DYNAMIC_UI_PHP_GIT_URL:-}" ]; then
  map "$DYNAMIC_UI_PHP_GIT_URL" "https://gitlab.com/ariya-projects/dynamicui/php.git"
fi
if [ -n "${DYNAMIC_UI_NUXT_GIT_URL:-}" ]; then
  map "$DYNAMIC_UI_NUXT_GIT_URL" "https://gitlab.com/ariya-projects/dynamicui/nuxt.git"
  map "$DYNAMIC_UI_NUXT_GIT_URL" "git@gitlab.com:ariya-projects/dynamicui/nuxt.git"
  map "$DYNAMIC_UI_NUXT_GIT_URL" "ssh://git@gitlab.com/ariya-projects/dynamicui/nuxt.git"
fi
export GIT_CONFIG_COUNT=$n

setenv() { # setenv <file> <KEY> <value>
  if grep -q "^$2=" "$1"; then sed -i "s|^$2=.*|$2=$3|" "$1"; else echo "$2=$3" >> "$1"; fi
}

# ---- API ------------------------------------------------------------------------
cd "$DIR/api"
composer install --no-dev --optimize-autoloader --no-interaction --quiet

if [ ! -f .env ]; then
  cp .env.example .env
  php artisan key:generate --force
  # shellcheck disable=SC1091
  . "$DIR/.panel-secrets"
  setenv .env BASE_DOMAIN "$BASE"
  setenv .env DB_PASSWORD "$DB_PASSWORD"
  setenv .env PANEL_SERVER_IP "$SERVER_IP"
  setenv .env PANEL_MAIL_HOST "$MAIL_HOST"
  setenv .env PANEL_CERTBOT_EMAIL "${CERTBOT_EMAIL:-}"
  setenv .env PANEL_SITES_ROOT "${SITES_ROOT:-/var/www/hosted}"
  # The Postfix SQL user (it owns the mailserver tables the panel edits).
  if [ -r /etc/postfix/mysql-virtual-domains.cf ]; then
    MAILPW=$(awk -F' *= *' '/^password/{print $2}' /etc/postfix/mysql-virtual-domains.cf)
    setenv .env MAIL_DB_PASSWORD "$MAILPW"
  fi
  ADMINPW=$(openssl rand -base64 12 | tr -d '/+=')
  setenv .env PANEL_ADMIN_EMAIL "admin@$BASE"
  setenv .env PANEL_ADMIN_PASSWORD "$ADMINPW"
  # Payload encryption: private half here, public half to the Nuxt .env below.
  KEYS=$(php artisan dynamic-ui:encryption-keys --no-interaction)
  PRIV=$(echo "$KEYS" | sed -n 's/^DYNAMIC_UI_ENCRYPTION_PRIVATE_KEY=//p')
  PUB=$(echo "$KEYS" | sed -n 's/^NUXT_PUBLIC_DYNAMIC_UI_ENCRYPTION_PUBLIC_KEY=//p')
  setenv .env DYNAMIC_UI_ENCRYPTION_PRIVATE_KEY "$PRIV"
  [ -f "$DIR/nuxt/.env" ] || cp "$DIR/nuxt/.env.example" "$DIR/nuxt/.env"
  setenv "$DIR/nuxt/.env" BASE_DOMAIN "$BASE"
  setenv "$DIR/nuxt/.env" NUXT_PUBLIC_DYNAMIC_UI_ENCRYPTION_PUBLIC_KEY "$PUB"
  (umask 077; echo "First admin: admin@$BASE / ${ADMINPW}" > "$DIR/.first-admin")
  chmod 600 .env
fi

# Refreshed on every deploy: the API's own address (panel.env API_DOMAIN, default api.BASE_DOMAIN).
setenv .env APP_URL "https://$API"
setenv .env API_DOMAIN "$API"

# Refreshed on every deploy: email on or off (panel.env PANEL_MAIL, default true).
setenv .env PANEL_MAIL "${PANEL_MAIL:-true}"

# Refreshed on every deploy: where this user's pm2 lives (Services → Node apps).
setenv .env PANEL_PM2_BIN "$(command -v pm2 || echo pm2)"
setenv .env PANEL_PM2_HOME "${PM2_HOME:-$HOME/.pm2}"
setenv .env PANEL_PM2_SELF "$PANEL_PM2_NAME:$NUXT_PORT"

php artisan migrate --force
php artisan db:seed --force
php artisan config:cache
php artisan route:cache
php artisan view:cache >/dev/null 2>&1 || true
chmod -R ug+rwX storage bootstrap/cache

# ---- Nuxt -----------------------------------------------------------------------
cd "$DIR/nuxt"
if [ ! -f .env ]; then cp .env.example .env; setenv .env BASE_DOMAIN "$BASE"; fi
setenv .env NUXT_PUBLIC_API_BASE "https://$API"
setenv .env NUXT_PUBLIC_DYNAMIC_UI_API_BASE "https://$API"
setenv .env NUXT_PUBLIC_DYNAMIC_UI_PLATFORM_URL "https://$API/api/platform"
pnpm install --frozen-lockfile --silent
rm -rf .output.new
LOG=$(mktemp)
NITRO_OUTPUT_DIR=.output.new pnpm build >"$LOG" 2>&1 || { tail -30 "$LOG"; exit 1; }
rm -f "$LOG"
rm -rf .output.old; [ -d .output ] && mv .output .output.old; mv .output.new .output
# Older installs ran under the name "cpanel-nuxt".
pm2 describe cpanel-nuxt >/dev/null 2>&1 && pm2 delete cpanel-nuxt >/dev/null
pm2 startOrReload ecosystem.config.cjs --update-env
pm2 save >/dev/null

# Laravel's scheduler (hourly update check, nightly automatic update) via this user's
# crontab — no root needed. Idempotent: the line is identified by its marker.
CRON="* * * * * cd $DIR/api && $(command -v php) artisan schedule:run >/dev/null 2>&1 # ariya-cpanel"
( crontab -l 2>/dev/null | grep -v '# ariya-cpanel$' ; echo "$CRON" ) | crontab -

curl -s -o /dev/null -w "api   %{http_code}\n" "https://$API/up" || true
curl -s -o /dev/null -w "panel %{http_code}\n" "https://$BASE/login" || true
