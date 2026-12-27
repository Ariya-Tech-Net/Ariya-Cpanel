#!/usr/bin/env bash
# Ariya Panel — one-time ROOT setup.   Run:  sudo bash server/setup-root.sh
#
# Reads server/panel.env (copy it from panel.env.example first). Safe to re-run. It
#   1. creates the panel database + user (password kept in <panel dir>/.panel-secrets)
#   2. installs the root helper /usr/local/sbin/cpanel-helper and a sudoers rule that
#      lets ONLY that helper run as root for the panel user
#   3. creates the hosted-sites root and /etc/nginx/sites-available/cpanel
#   4. issues the panel's own certificate and writes its nginx vhosts
set -euo pipefail

[ "$(id -u)" = 0 ] || { echo "Run with sudo."; exit 1; }
HERE=$(cd "$(dirname "$0")" && pwd)
DIR=$(dirname "$HERE")
[ -f "$HERE/panel.env" ] || { echo "Missing $HERE/panel.env — copy panel.env.example and edit it."; exit 1; }
# shellcheck disable=SC1091
. "$HERE/panel.env"

BASE=${BASE_DOMAIN:?BASE_DOMAIN is not set in panel.env}
API=${API_DOMAIN:-api.$BASE}
OWNER=${PANEL_USER:-${SUDO_USER:-}}
[ -n "$OWNER" ] && [ "$OWNER" != root ] || { echo "Set PANEL_USER in panel.env (a non-root user)."; exit 1; }
id "$OWNER" >/dev/null
NUXT_PORT=${NUXT_PORT:-3120}
PHP_SOCKET=${PHP_SOCKET:-/run/php/php8.2-fpm.sock}
ACME_WEBROOT=${ACME_WEBROOT:-/var/www/html}
SITES_ROOT=${SITES_ROOT:-/var/www/hosted}
CERTBOT_EMAIL=${CERTBOT_EMAIL:?CERTBOT_EMAIL is not set in panel.env}
SECRETS=$DIR/.panel-secrets
[ -f "$DIR/.uat-secrets" ] && [ ! -f "$SECRETS" ] && mv "$DIR/.uat-secrets" "$SECRETS"

# ---- 1. database ---------------------------------------------------------------
if [ ! -f "$SECRETS" ]; then
  (umask 077; echo "DB_PASSWORD=$(openssl rand -hex 20)" > "$SECRETS")
  chown "$OWNER:$OWNER" "$SECRETS"
fi
# shellcheck disable=SC1090
. "$SECRETS"
# Find a working admin login: Debian maintenance account, root's own login,
# then ask for the MySQL root password.
MYSQL_CMD=""
# Already set up (a re-run, e.g. to install a new helper): the panel's own login works,
# so MySQL root is not needed. Its password may not be known on every server.
if MYSQL_PWD="$DB_PASSWORD" mysql --no-defaults -h 127.0.0.1 -u cpanel cpanel -e 'SELECT 1' >/dev/null 2>&1; then
  MYSQL_CMD=skip
fi
[ -n "$MYSQL_CMD" ] || for c in "mysql --defaults-file=/etc/mysql/debian.cnf" "mysql --no-defaults -u root" "mysql"; do
  if $c -e 'SELECT 1' >/dev/null 2>&1; then MYSQL_CMD="$c"; break; fi
done
if [ -z "$MYSQL_CMD" ]; then
  [ -t 0 ] || { echo "✘ cannot log in to MySQL as root (run this script in a terminal to type its password)"; exit 1; }
  read -rsp "MySQL root password: " MYSQL_ROOT_PW; echo
  export MYSQL_PWD="$MYSQL_ROOT_PW"
  mysql --no-defaults -u root -e 'SELECT 1' >/dev/null || { echo "✘ cannot log in to MySQL as root"; exit 1; }
  MYSQL_CMD="mysql --no-defaults -u root"
fi
if [ "$MYSQL_CMD" = skip ]; then
  echo "✔ database cpanel (already set up)"
else
$MYSQL_CMD <<SQL
CREATE DATABASE IF NOT EXISTS cpanel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'cpanel'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';
ALTER USER 'cpanel'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';
GRANT ALL PRIVILEGES ON cpanel.* TO 'cpanel'@'localhost';
FLUSH PRIVILEGES;
SQL
unset MYSQL_PWD
echo "✔ database cpanel"
fi

# ---- 2. helper + sudoers -------------------------------------------------------
install -o root -g root -m 0755 "$HERE/cpanel-helper" /usr/local/sbin/cpanel-helper
[ -f /etc/cpanel-helper.conf ] || cat > /etc/cpanel-helper.conf <<CONF
# Overrides for /usr/local/sbin/cpanel-helper (key = value).
sites_root = $SITES_ROOT
site_owner = $OWNER
certbot_email = $CERTBOT_EMAIL
php_socket = $PHP_SOCKET
acme_root = $ACME_WEBROOT
CONF
SUDOERS=/etc/sudoers.d/cpanel-helper
echo "$OWNER ALL=(root) NOPASSWD: /usr/local/sbin/cpanel-helper" > $SUDOERS.tmp
chmod 0440 $SUDOERS.tmp
visudo -cf $SUDOERS.tmp >/dev/null && mv $SUDOERS.tmp $SUDOERS
echo "✔ helper + sudoers ($OWNER)"

# ---- 2b. PHP-FPM sandbox ----------------------------------------------------------
# The helper runs inside PHP-FPM's systemd sandbox (sudo does not leave it). Some
# distributions start PHP-FPM with ProtectSystem=full, which makes /etc read-only,
# so nginx configs and certificates could not be written. Keep the protection and
# open only the folders the helper writes.
FPM_UNIT=$(basename "$PHP_SOCKET" .sock).service
if systemctl cat "$FPM_UNIT" >/dev/null 2>&1; then
  PROTECT=$(systemctl show "$FPM_UNIT" -p ProtectSystem --value 2>/dev/null || true)
  DROPIN=/etc/systemd/system/$FPM_UNIT.d/ariya-panel.conf
  if [ -n "$PROTECT" ] && [ "$PROTECT" != no ]; then
    mkdir -p -m 700 /etc/ssl/ariya-panel   # the helper's own certificate store (Cloudflare origin certificates)
    RW="/etc/nginx /etc/letsencrypt /etc/ssl/ariya-panel"
    for d in /etc/postfix /etc/dovecot /etc/opendkim /etc/roundcube; do [ -d "$d" ] && RW="$RW $d"; done
    WANT="# Ariya Panel: let the root helper write nginx configs and certificates (written by setup-root.sh).
[Service]
ReadWritePaths=$RW"
    if [ "$(cat "$DROPIN" 2>/dev/null)" != "$WANT" ]; then
      mkdir -p "$(dirname "$DROPIN")"
      echo "$WANT" > "$DROPIN"
      systemctl daemon-reload
      systemctl restart "$FPM_UNIT"   # a new sandbox needs a restart, a reload is not enough
      echo "✔ $FPM_UNIT (ProtectSystem=$PROTECT) may write: $RW"
    fi
  fi
fi

# ---- 3. directories ------------------------------------------------------------
install -d -o "$OWNER" -g "$OWNER" -m 0755 "$SITES_ROOT"
install -d -o root -g root -m 0755 /etc/nginx/sites-available/cpanel "$ACME_WEBROOT"
echo "✔ $SITES_ROOT, /etc/nginx/sites-available/cpanel"

# ---- 4. the panel's own certificate + vhosts ------------------------------------
CONF_DIR=/etc/nginx/sites-available/cpanel-panel
CONF_FILE=$CONF_DIR/panel.conf
LINK=/etc/nginx/sites-enabled/ariya-panel.conf
mkdir -p $CONF_DIR

HTTP_BLOCK="# Ariya Panel itself (written by setup-root.sh — not managed by the panel).
server {
    listen 80;
    server_name $BASE $API;
    location ^~ /.well-known/acme-challenge/ { root $ACME_WEBROOT; }
    location / { return 301 https://\$host\$request_uri; }
}"

issue_cert() {
  certbot certonly --webroot -w "$ACME_WEBROOT" --cert-name $BASE -d $BASE -d $API \
    --non-interactive --agree-tos -m "$CERTBOT_EMAIL" "$@"
}
if [ ! -d /etc/letsencrypt/live/$BASE ]; then
  # Port 80 only, so Let's Encrypt can reach the challenge files.
  echo "$HTTP_BLOCK" > $CONF_FILE
  ln -sfn $CONF_FILE $LINK
  nginx -t && systemctl reload nginx
  issue_cert
  CERT_DONE=1
elif ! openssl x509 -in /etc/letsencrypt/live/$BASE/cert.pem -noout -ext subjectAltName 2>/dev/null | grep -q "DNS:$API\b"; then
  # API_DOMAIN changed: the vhosts below go live on the current certificate first
  # (port 80 then answers for the new name), then the certificate gets the new name.
  CERT_NEEDS_NAME=1
fi

SSL_OPTS=""
[ -f /etc/letsencrypt/options-ssl-nginx.conf ] && SSL_OPTS="include /etc/letsencrypt/options-ssl-nginx.conf;"

cat > $CONF_FILE <<NGINX
$HTTP_BLOCK

server {
    listen 443 ssl http2;
    server_name $API;
    ssl_certificate     /etc/letsencrypt/live/$BASE/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/$BASE/privkey.pem;
    $SSL_OPTS

    root $DIR/api/public;
    index index.php;
    client_max_body_size 20m;
    access_log /var/log/nginx/cpanel-api.access.log;
    error_log  /var/log/nginx/cpanel-api.error.log;

    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:$PHP_SOCKET;
        # Issuing a certificate waits for Let's Encrypt.
        fastcgi_read_timeout 300;
    }
    location ^~ /.well-known/acme-challenge/ { root $ACME_WEBROOT; }
    location ~ /\.(?!well-known) { deny all; }
}

server {
    listen 443 ssl http2;
    server_name $BASE;
    ssl_certificate     /etc/letsencrypt/live/$BASE/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/$BASE/privkey.pem;
    $SSL_OPTS
    access_log /var/log/nginx/cpanel.access.log;
    error_log  /var/log/nginx/cpanel.error.log;
    # Renewals behind Cloudflare's proxy may arrive on HTTPS.
    location ^~ /.well-known/acme-challenge/ { root $ACME_WEBROOT; }

    location / {
        proxy_pass http://127.0.0.1:$NUXT_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
    }
}
NGINX
ln -sfn $CONF_FILE $LINK
nginx -t
systemctl reload nginx
if [ -n "${CERT_NEEDS_NAME:-}" ]; then
  issue_cert --expand --force-renewal
  systemctl reload nginx
fi
echo "✔ https://$BASE and https://$API"
echo
echo "Done. Now run (as $OWNER):  bash $DIR/server/deploy.sh"
