#!/bin/bash
# DomainDash deploy script (Ubuntu). Run from the app directory as root:
#   sudo bash deploy/deploy.sh
#
# Code stays root-owned (required by the Platform HTTPS helper, which runs as root);
# storage/ is handed back to the web user at the end so php-fpm can write logs,
# compiled views, sessions and cache. Override with WEB_USER / PHP_FPM_SERVICE.
set -euo pipefail
# Root on some servers has a restrictive umask (077), which makes generated files
# (bootstrap/cache/*.php, public/build, git checkouts) unreadable by php-fpm.
umask 022

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WEB_USER="${WEB_USER:-www-data}"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.3-fpm}"
# npm packages (and their install scripts) run as this unprivileged account, never as root and never as the
# web user: it can only write node_modules/, public/build/ and its own npm cache. Override with BUILD_USER.
BUILD_USER="${BUILD_USER:-domaindash-build}"
NPM_CACHE_DIR="${NPM_CACHE_DIR:-/var/cache/domaindash-npm}"

[ "$(id -u)" -eq 0 ] || { echo "Run as root: sudo bash deploy/deploy.sh" >&2; exit 1; }
cd "$APP_DIR"

echo "==> Pulling latest code"
git pull --ff-only

echo "==> Installing PHP dependencies"
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction

echo "==> Building front-end assets (as $BUILD_USER)"
if ! id "$BUILD_USER" >/dev/null 2>&1; then
    useradd --system --user-group --no-create-home --home-dir "$NPM_CACHE_DIR" --shell /usr/sbin/nologin "$BUILD_USER"
fi
install -d -o "$BUILD_USER" -g "$BUILD_USER" -m 700 "$NPM_CACHE_DIR"
# The build account may write only these two folders (and its cache). The rest of the code stays root-owned.
install -d node_modules public/build
chown -R "$BUILD_USER":"$BUILD_USER" node_modules public/build
as_build() {
    sudo --preserve-env=http_proxy,https_proxy,no_proxy,HTTP_PROXY,HTTPS_PROXY,NO_PROXY -u "$BUILD_USER" \
        env HOME="$NPM_CACHE_DIR" npm_config_cache="$NPM_CACHE_DIR" npm_config_update_notifier=false "$@"
}
as_build npm ci --no-fund --no-audit
as_build npm run build
# Hand the built files back to root so the build account cannot change what is served.
chown -R root:root public/build
rm -f public/hot

echo "==> Migrating and caching"
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache

echo "==> Fixing permissions"
# Code: owned by root, readable (not writable) by the web user.
chmod -R u=rwX,go=rX --preserve-root "$APP_DIR"
chown root:"$WEB_USER" .env && chmod 640 .env
# storage/: writable by the web user.
chown -R "$WEB_USER":"$WEB_USER" storage
chmod -R ug+rwX storage
# Secrets live here (Vocus certificate + key, backups, logs, SQLite database): nobody but the web user (and root).
chgrp -R "$WEB_USER" database
chmod -R o-rwx storage database
if compgen -G "database/*.sqlite" >/dev/null; then
    chmod -R g+rwX database   # SQLite needs the web user to write the file and its journal in this directory
fi
sudo -u "$WEB_USER" php artisan view:cache

echo "==> Restarting workers and php-fpm"
sudo -u "$WEB_USER" php artisan queue:restart
systemctl reload "$PHP_FPM_SERVICE"

echo "==> Done"
