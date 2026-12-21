#!/usr/bin/env bash
set -euo pipefail

resume=false
if [[ ${1:-} == --resume ]]; then
    resume=true
    shift
fi

if [[ $(id -u) -ne 0 || $# -ne 2 ]]; then
    printf 'Usage: sudo bash install.sh [--resume] /path/to/plants-app.tar.gz LAN_IP\n' >&2
    exit 2
fi

archive=$(realpath "$1")
lan_ip=$2
[[ -f "$archive" ]]
lan_address=$(ip -4 -o addr show scope global | awk -v address="$lan_ip" '
    { split($4, interface, "/"); if (interface[1] == address) { print $4; exit } }
')
if [[ -z "$lan_address" ]]; then
    printf 'The LAN IP must be assigned to this host.\n' >&2
    exit 1
fi
lan_network=$(python3 -c 'from ipaddress import ip_interface; import sys; print(ip_interface(sys.argv[1]).network)' "$lan_address")

app=/opt/plants-app
data=/var/lib/plants-app
settings=/etc/plants-app
account=plants-app

run_app() {
    runuser -u "$account" -- env HOME="$data" "$@"
}

prepare_installation() {
    [[ ! -e "$app" && ! -e "$settings" ]] || {
        printf 'A plants-app installation or partial setup already exists. Inspect it before continuing.\n' >&2
        exit 1
    }

    apt-get update
    apt-get install -y --no-install-recommends \
        ca-certificates composer curl ffmpeg i965-va-driver intel-media-va-driver libgl1 nodejs npm postgresql python3-venv \
        php8.5-cli php8.5-curl php8.5-fpm php8.5-mbstring php8.5-pgsql php8.5-xml php8.5-zip

    work=$(mktemp -d)
    chmod 0755 "$work"
    (
        cd "$work"
        apt-get download caddy
        dpkg-deb -x ./caddy_*.deb caddy
        curl --fail --silent --show-error --location --retry 2 \
            https://github.com/bluenviron/mediamtx/releases/download/v1.21.4/mediamtx_v1.21.4_linux_amd64.tar.gz \
            --output mediamtx.tar.gz
        printf '%s  %s\n' be0c05d9c8af8338116977e7f1c3fcb409fbf882075e5ab075cf8baad76a59d2 mediamtx.tar.gz | sha256sum -c
        tar -xzf mediamtx.tar.gz mediamtx
    )

    getent passwd "$account" >/dev/null || useradd --system --home-dir "$data" --shell /usr/sbin/nologin "$account"
    install -d -m 0750 -o "$account" -g "$account" "$app" "$data" "$data/recordings" "$data/clips" "$data/caddy" "$data/detector"
    install -d -m 0750 -o root -g "$account" "$settings"
    install -m 0640 -o root -g "$account" "$archive" "$work/source.tar.gz"
    runuser -u "$account" -- tar -xzf "$work/source.tar.gz" -C "$app" --no-same-owner

    install -d -m 0755 "$app/bin"
    install -m 0755 "$work/caddy/usr/bin/caddy" "$app/bin/caddy"
    install -m 0755 "$work/mediamtx" "$app/bin/mediamtx"
    rm -- "$work/source.tar.gz"

    systemctl start postgresql
    if ! runuser -u postgres -- psql -Atqc "SELECT 1 FROM pg_roles WHERE rolname = 'plants-app'" | grep -qx 1; then
        runuser -u postgres -- createuser --no-superuser --no-createdb --no-createrole "$account"
    fi
    if ! runuser -u postgres -- psql -Atqc "SELECT 1 FROM pg_database WHERE datname = 'plants_app'" | grep -qx 1; then
        runuser -u postgres -- createdb --owner="$account" plants_app
    else
        printf 'The target database already exists. Inspect it before continuing.\n' >&2
        exit 1
    fi

    cd "$app"
    umask 027
    cat > .env <<ENV
APP_NAME="Plants"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=https://$lan_ip:8443
APP_LOCALE=en
DB_CONNECTION=pgsql
DB_HOST=/var/run/postgresql
DB_DATABASE=plants_app
DB_USERNAME=plants-app
CACHE_STORE=database
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=360
MAIL_MAILER=log
DEER_CLIPS_PATH=$data/clips
DEER_TRAINING_FRAMES_PATH=$data/detector/training-frames
DEER_INGEST_TOKEN=$(openssl rand -hex 32)
DEER_TELEGRAM_ENABLED=false
ENV
    chown "$account:$account" .env
    chmod 0600 .env

    run_app composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
    run_app php artisan key:generate --force --no-interaction
    run_app php artisan migrate --force --no-interaction
    run_app php artisan db:seed --class=DeerCameraSeeder --force --no-interaction
}

if [[ $resume == true ]]; then
    if [[ ! -d "$settings" || ! -s "$app/vendor/autoload.php" || ! -x "$app/bin/caddy" ]] ||
        systemctl is-active --quiet plants-app-web.service; then
        printf 'Resume requires a partial installation with PHP dependencies and an inactive web service.\n' >&2
        exit 1
    fi

    cd "$app"
    grep -q '^APP_KEY=base64:.' .env
    grep -Fxq "APP_URL=https://$lan_ip:8443" .env
    tar -xOzf "$archive" package.json | cmp -s - package.json
    tar -xOzf "$archive" package-lock.json | run_app tee package-lock.json >/dev/null
else
    prepare_installation
fi

run_app npm install --prefix "$data/npm-toolchain" --no-save --no-package-lock --no-audit --no-fund npm@11.19.1
npm_cli="$data/npm-toolchain/node_modules/.bin/npm"
run_app "$npm_cli" ci --include=dev
run_app "$npm_cli" run build

chown -R root:"$account" "$app"
chmod -R go-w "$app"
chmod 0640 .env
chown -R "$account:$account" "$app/storage" "$app/bootstrap/cache"

cat > "$settings/Caddyfile" <<CADDY
{
    admin off
    auto_https disable_redirects
    skip_install_trust
}

https://$lan_ip:8443 {
    bind $lan_ip
    tls internal
    @other not remote_ip $lan_network
    respond @other 403
    respond /api/internal/* 404
    root * $app/public
    php_fastcgi unix//run/plants-app/php.sock
    file_server
}

http://127.0.0.1:18443 {
    bind 127.0.0.1
    handle /api/internal/deer/events {
        root * $app/public
        php_fastcgi unix//run/plants-app/php.sock
    }
    handle {
        respond 404
    }
}
CADDY
chgrp "$account" "$settings/Caddyfile"

cat > "$settings/php-fpm.conf" <<FPM
[global]
error_log = syslog
[plants]
user = $account
group = $account
listen = /run/plants-app/php.sock
listen.owner = $account
listen.group = $account
listen.mode = 0660
pm = ondemand
pm.max_children = 5
pm.process_idle_timeout = 15s
catch_workers_output = yes
FPM

for unit in "$app"/deploy/systemd/*.service; do
    [[ $(basename "$unit") != plants-app-deploy.service ]] || continue
    install -m 0644 "$unit" "/etc/systemd/system/$(basename "$unit")"
done
systemctl daemon-reload
systemctl enable --now plants-app-php.service plants-app-web.service 'plants-app-queue@deer-alerts.service' 'plants-app-queue@deer-clips.service' 'plants-app-queue@deer-deterrents.service' 'plants-app-queue@deer-fence.service'
local_ca="$data/caddy/caddy/pki/authorities/local/root.crt"
curl --silent --show-error --fail --max-time 10 \
    --retry 10 --retry-all-errors --retry-delay 1 --retry-max-time 20 \
    --cacert "$local_ca" \
    "https://$lan_ip:8443/up" >/dev/null
if [[ -n ${SUDO_USER:-} ]]; then
    install -m 0644 -o "$SUDO_USER" "$local_ca" \
        "$(dirname "$archive")/plants-local-ca.crt"
fi
printf 'Plants is ready at https://%s:8443/login\n' "$lan_ip"
printf 'The local TLS CA certificate is %s\n' "$local_ca"
