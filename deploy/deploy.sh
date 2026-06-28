#!/usr/bin/env bash
# ============================================================================
# Deploy SkyD v3 (Project Console) to the DigitalOcean droplet.
#
#   Target:  root@68.183.208.213 : /var/www/skydv3   (domain: app.skyd.om)
#
# ISOLATION GUARANTEE — this deploy NEVER touches the other apps on the box.
# It only writes to:
#   - /var/www/skydv3                         (this app's code)
#   - /etc/nginx/sites-available/app.skyd.om  (this app's vhost)
#   - /etc/nginx/sites-enabled/app.skyd.om    (symlink)
#   - the `skydv3` MySQL database + `skydv3` MySQL user
#   - /etc/cron.d/skydv3                       (this app's scheduler)
#   - a Let's Encrypt cert for app.skyd.om only
# Shared services (nginx, php-fpm) are *reloaded* (config-validated first),
# never restarted/reconfigured globally. /var/www/interview etc. are left alone.
#
# Usage:
#   ./deploy/deploy.sh                 # build + rsync + remote setup (migrate only, NO seed)
#   ./deploy/deploy.sh --seed=ref      # + seed reference data (TSR catalog + Gold template + 1 admin)
#   ./deploy/deploy.sh --seed=users    # + seed the staff roster (UserSeeder, password 'password')
#   ./deploy/deploy.sh --seed=full     # + full demo seed (php artisan db:seed)
#   ./deploy/deploy.sh --no-build      # skip the local vite build
#   ./deploy/deploy.sh --dry-run       # rsync preview only, no remote changes
# ============================================================================
set -euo pipefail

REMOTE_USER="root"
REMOTE_HOST="68.183.208.213"
REMOTE_PATH="/var/www/skydv3"
DOMAIN="app.skyd.om"
DB_NAME="skydv3"
DB_USER="skydv3"
LE_EMAIL="packinoman@gmail.com"      # Let's Encrypt registration / expiry notices
ADMIN_EMAIL="admin@skyd.om"          # admin login created in --seed=ref mode
SSH_TARGET="${REMOTE_USER}@${REMOTE_HOST}"

BUILD=1
SEED_MODE="none"          # none | ref | full
RSYNC_EXTRA=()
DRY=0
for arg in "$@"; do
    case "$arg" in
        --no-build)   BUILD=0 ;;
        --dry-run)    RSYNC_EXTRA+=("--dry-run"); DRY=1 ;;
        --seed=ref)   SEED_MODE="ref" ;;
        --seed=users) SEED_MODE="users" ;;
        --seed=full)  SEED_MODE="full" ;;
        --seed=none)  SEED_MODE="none" ;;
        --admin-email=*) ADMIN_EMAIL="${arg#*=}" ;;
        --le-email=*)    LE_EMAIL="${arg#*=}" ;;
        *) echo "Unknown flag: $arg" >&2; exit 2 ;;
    esac
done

cd "$(dirname "$0")/.."   # repo root

# ----------------------------------------------------------------------------
# 1. Build Vite assets locally (server has no node toolchain — same as the
#    interview app's deploy). The built public/build/ is rsynced up.
# ----------------------------------------------------------------------------
if [[ $BUILD -eq 1 ]]; then
    echo "==> Building Vite assets locally"
    if [[ -s "$HOME/.nvm/nvm.sh" ]]; then
        # shellcheck disable=SC1091
        . "$HOME/.nvm/nvm.sh"
        nvm use --lts >/dev/null 2>&1 || true
    fi
    [[ -d node_modules ]] || npm ci
    npm run build
    test -f public/build/manifest.json
fi

# ----------------------------------------------------------------------------
# 2. Rsync the working tree into /var/www/skydv3.
#    --delete-after keeps the remote tree exactly in sync, scoped to this dir.
#    .env / .env.* are NEVER shipped, so the production env file is preserved.
# ----------------------------------------------------------------------------
echo "==> Rsync to ${SSH_TARGET}:${REMOTE_PATH}"
rsync -avz --progress --delete-after "${RSYNC_EXTRA[@]}" \
    --exclude='.git/' \
    --exclude='node_modules/' \
    --exclude='vendor/' \
    --include='.env.example' \
    --exclude='.env' \
    --exclude='.env.*' \
    --exclude='.idea/' \
    --exclude='.vscode/' \
    --exclude='.claude/' \
    --exclude='.fleet/' \
    --exclude='.zed/' \
    --exclude='.nova/' \
    --exclude='tests/' \
    --exclude='deploy/' \
    --exclude='database/migrations/*telescope*' \
    --exclude='app/Providers/TelescopeServiceProvider.php' \
    --exclude='config/telescope.php' \
    --exclude='public/vendor/telescope/' \
    --exclude='storage/logs/*' \
    --exclude='storage/framework/cache/*' \
    --exclude='storage/framework/sessions/*' \
    --exclude='storage/framework/views/*' \
    --exclude='storage/framework/testing/*' \
    --exclude='storage/app/caddy/' \
    --exclude='storage/app/private/' \
    --exclude='storage/app/public/' \
    --exclude='/public/hot' \
    --exclude='/public/storage' \
    --exclude='/database/database.sqlite' \
    ./ "${SSH_TARGET}:${REMOTE_PATH}/"

if [[ $DRY -eq 1 ]]; then echo "Dry run complete — no remote changes made."; exit 0; fi

# ----------------------------------------------------------------------------
# 3. Remote post-deploy. Everything below runs on the droplet.
# ----------------------------------------------------------------------------
ssh "$SSH_TARGET" \
    REMOTE_PATH="$REMOTE_PATH" DOMAIN="$DOMAIN" \
    DB_NAME="$DB_NAME" DB_USER="$DB_USER" \
    LE_EMAIL="$LE_EMAIL" SEED_MODE="$SEED_MODE" ADMIN_EMAIL="$ADMIN_EMAIL" \
    bash -s <<'REMOTE'
set -euo pipefail
cd "$REMOTE_PATH"

echo "==> [remote] Detecting PHP-FPM socket"
FPM_SOCK="$(ls /run/php/php*-fpm.sock 2>/dev/null | sort -V | tail -1 || true)"
[[ -n "$FPM_SOCK" ]] || { echo "!! No php-fpm socket found in /run/php/"; exit 1; }
PHP_VER="$(basename "$FPM_SOCK" | sed -E 's/php(.*)-fpm.sock/\1/')"
echo "    using $FPM_SOCK (php${PHP_VER}-fpm)"

chown -R www-data:www-data "$REMOTE_PATH"

# --- .env + database: create once, BEFORE composer install ----------------
# AppServiceProvider::boot() reads the factor cache on every boot (including
# composer's package:discover and the very first migrate). So .env must exist
# and point at a usable cache/DB *before* composer runs. We use a FILE cache:
# the DB-backed cache table doesn't exist until migrations run, so a database
# cache would make the first boot fail. .env is never overwritten later.
FIRST_DEPLOY=0
if [[ ! -f .env ]]; then
    FIRST_DEPLOY=1
    echo "==> [remote] First deploy — generating .env + database"
    sudo -u www-data cp .env.example .env

    DB_PASS="$(openssl rand -base64 24 | tr -d '/+=' | head -c 24)"
    APP_KEY_VAL="base64:$(openssl rand -base64 32)"

    # Create the database + a dedicated, scoped user (root via auth_socket).
    mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
FLUSH PRIVILEGES;
SQL

    # Patch .env: production hardening, generated app key, DB creds, file cache.
    sed -i \
        -e "s|^APP_NAME=.*|APP_NAME=\"SkyD Console\"|" \
        -e "s|^APP_ENV=.*|APP_ENV=production|" \
        -e "s|^APP_DEBUG=.*|APP_DEBUG=false|" \
        -e "s|^APP_URL=.*|APP_URL=https://${DOMAIN}|" \
        -e "s|^APP_KEY=.*|APP_KEY=${APP_KEY_VAL}|" \
        -e "s|^CACHE_STORE=.*|CACHE_STORE=file|" \
        -e "s|^DB_DATABASE=.*|DB_DATABASE=${DB_NAME}|" \
        -e "s|^DB_USERNAME=.*|DB_USERNAME=${DB_USER}|" \
        -e "s|^DB_PASSWORD=.*|DB_PASSWORD=${DB_PASS}|" \
        .env
    chown www-data:www-data .env
    echo "    .env created (APP_ENV=production, CACHE_STORE=file, DB=${DB_NAME}, DB_USER=${DB_USER})"
fi

echo "==> [remote] composer install (no-dev)"
sudo -u www-data composer install --no-dev --optimize-autoloader --no-interaction

# --- migrate + seed (per policy) ------------------------------------------
echo "==> [remote] migrate --force"
sudo -u www-data php artisan migrate --force

case "$SEED_MODE" in
    ref)
        echo "==> [remote] seeding reference data (TSR catalog + Gold template)"
        sudo -u www-data php artisan db:seed --class=TsrSeeder --force
        sudo -u www-data php artisan db:seed --class=WorkflowTemplateSeeder --force
        # Create the bootstrap admin ONLY if it doesn't already exist, so later
        # re-deploys never reset its password. Guarded by a DB-existence check
        # (not a marker file — rsync --delete-after would wipe one under the
        # synced tree). HOME is set writable so psysh/tinker runs headless;
        # values are interpolated straight into the PHP (alphanumeric only).
        ADMIN_PASS="$(openssl rand -base64 18 | tr -d '/+=' | head -c 18)"
        sudo -u www-data env HOME=/tmp php artisan tinker --execute="
            if (\App\Models\User::where('email', '${ADMIN_EMAIL}')->exists()) {
                fwrite(STDERR, 'ADMIN_EXISTS|${ADMIN_EMAIL}'.PHP_EOL);
            } else {
                \App\Models\User::create([
                    'name' => 'Administrator', 'email' => '${ADMIN_EMAIL}',
                    'role' => 'admin',
                    'password' => \Illuminate\Support\Facades\Hash::make('${ADMIN_PASS}'),
                ]);
                fwrite(STDERR, 'ADMIN_READY|${ADMIN_EMAIL}|${ADMIN_PASS}'.PHP_EOL);
            }
        " 2>&1 | grep -E "ADMIN_(READY|EXISTS)" || true
        ;;
    users)
        echo "==> [remote] seeding staff roster (UserSeeder — password 'password')"
        sudo -u www-data php artisan db:seed --class=UserSeeder --force
        ;;
    full)
        echo "==> [remote] full demo seed (db:seed)"
        sudo -u www-data php artisan db:seed --force
        ;;
    none)
        echo "==> [remote] no seeding (migrate only)"
        ;;
esac

# --- caches + storage link -------------------------------------------------
echo "==> [remote] storage:link + config/route/view cache"
sudo -u www-data php artisan storage:link || true
sudo -u www-data php artisan config:cache
sudo -u www-data php artisan route:cache
sudo -u www-data php artisan view:cache

# --- permissions -----------------------------------------------------------
chown -R www-data:www-data storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 775 {} \;
find storage bootstrap/cache -type f -exec chmod 664 {} \;

# --- nginx vhost (isolated to this domain) ---------------------------------
NGINX_AVAIL="/etc/nginx/sites-available/${DOMAIN}"
NGINX_ENABLED="/etc/nginx/sites-enabled/${DOMAIN}"
if [[ ! -f "$NGINX_AVAIL" ]]; then
    echo "==> [remote] writing nginx vhost for ${DOMAIN}"
    cat > "$NGINX_AVAIL" <<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name ${DOMAIN};
    root ${REMOTE_PATH}/public;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    index index.php;
    charset utf-8;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php\$ {
        fastcgi_pass unix:${FPM_SOCK};
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }

    client_max_body_size 25M;
}
NGINX
    ln -sfn "$NGINX_AVAIL" "$NGINX_ENABLED"
fi

echo "==> [remote] nginx -t (validate ALL sites before reload)"
nginx -t
systemctl reload nginx
echo "    nginx reloaded"

# --- HTTPS via certbot (only for this domain, only if missing) -------------
if command -v certbot >/dev/null 2>&1; then
    if [[ ! -d "/etc/letsencrypt/live/${DOMAIN}" ]]; then
        echo "==> [remote] issuing Let's Encrypt cert for ${DOMAIN}"
        certbot --nginx -d "${DOMAIN}" --non-interactive --agree-tos -m "${LE_EMAIL}" --redirect || \
            echo "!! certbot failed — site is up on HTTP; re-run certbot manually."
    else
        echo "==> [remote] cert for ${DOMAIN} already present — skipping certbot"
    fi
else
    echo "!! certbot not installed — serving HTTP only for now."
fi

# --- scheduler cron (isolated cron.d file) ---------------------------------
CRON_FILE="/etc/cron.d/skydv3"
if [[ ! -f "$CRON_FILE" ]]; then
    echo "==> [remote] installing scheduler cron (holds:notify-expired etc.)"
    cat > "$CRON_FILE" <<CRON
# SkyD v3 Laravel scheduler — runs every minute, dispatches due commands.
* * * * * www-data cd ${REMOTE_PATH} && php artisan schedule:run >> /dev/null 2>&1
CRON
    chmod 644 "$CRON_FILE"
fi

# --- reload the app server -------------------------------------------------
# The app is served by FrankenPHP/Octane (skydv3-octane.service), NOT php-fpm.
# octane:reload does a zero-downtime worker swap that re-runs boot() (re-applies
# the factor overlay). queue:restart cycles the redis queue worker onto new code.
# php-fpm is kept installed only as a fast rollback path, so reloading it is a
# harmless no-op when nothing uses its socket.
if systemctl is-active --quiet skydv3-octane.service; then
    sudo -u www-data php artisan optimize >/dev/null 2>&1 || true
    sudo -u www-data php artisan queue:restart >/dev/null 2>&1 || true
    sudo -u www-data php artisan octane:reload >/dev/null 2>&1 || true
    echo "    octane reloaded (zero-downtime)"
else
    systemctl reload "php${PHP_VER}-fpm" 2>/dev/null || true
fi

echo "==> [remote] post-deploy done."
[[ $FIRST_DEPLOY -eq 1 ]] && echo "    (first deploy — DB '${DB_NAME}' + user '${DB_USER}' were created)"
REMOTE

echo "==> Deploy finished. Visit: https://${DOMAIN}"
