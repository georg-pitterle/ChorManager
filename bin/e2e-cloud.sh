#!/usr/bin/env bash
#
# Führt die E2E-Suite im Cloud-Container aus, wo es kein ddev gibt.
#
#   bash bin/e2e-cloud.sh                              alle Szenarien
#   bash bin/e2e-cloud.sh scenarios/polls.e2e.test.mjs nur eines; Argumente gehen an Playwright
#
# Die Suite selbst weiß davon nichts: Das Skript stellt dieselbe Umgebung her wie ddev -
# dieselben Adressen, dieselbe nginx-Konfiguration aus .ddev/nginx_full, ein Mailpit und
# einen Ersatz für den ddev-Befehl (tests/e2e/cloud/ddev). Lokal ändert sich nichts.
set -euo pipefail

if [ "${CLAUDE_CODE_REMOTE:-}" != "true" ]; then
    echo "[e2e-cloud] Nur für den Cloud-Container. Lokal: npm run e2e" >&2
    exit 1
fi

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RUN_DIR="/run/chormanager-e2e"
WEB_ROOT="/var/www/html"
MAILPIT_CONTAINER="chormanager-e2e-mailpit"
MAILPIT_IMAGE="axllent/mailpit:v1.35"
cd "$PROJECT_DIR"

log() { printf '[e2e-cloud] %s\n' "$1"; }

# Was in ddev die .env des Entwicklers einschaltet. Webmail, Office und OIDC brauchen eigene
# Dienste und kommen in den Szenarien nicht vor.
APP_ENVIRONMENT=(
    FEATURE_SHEET_ARCHIVE=true
    FEATURE_NEWSLETTER=true
    FEATURE_FINANCE=true
    FEATURE_BUDGET=true
    FEATURE_SPONSORING=true
    FEATURE_TASKS=true
    FEATURE_REGISTRATION=true
    FEATURE_POLLS=true
    FEATURE_PROGRAMS=true
    FEATURE_GRANTS=true
    FEATURE_FILES=true
    DISABLE_MAIL_SEND=false
    SMTP_HOST=127.0.0.1
    SMTP_PORT=1025
)

install_packages() {
    local missing=()
    command -v nginx >/dev/null || missing+=(nginx-light)
    command -v php-fpm8.5 >/dev/null || missing+=(php8.5-fpm)
    command -v certutil >/dev/null || missing+=(libnss3-tools)
    if [ "${#missing[@]}" -gt 0 ]; then
        log "Pakete installieren: ${missing[*]}"
        apt-get install -y "${missing[@]}" >"$RUN_DIR/apt.log" 2>&1 \
            || { apt-get update >>"$RUN_DIR/apt.log" 2>&1 && apt-get install -y "${missing[@]}" >>"$RUN_DIR/apt.log" 2>&1; }
    fi
    if [ ! -d node_modules/@playwright/test ]; then
        log "Playwright installieren"
        npm ci --no-audit --no-fund >"$RUN_DIR/npm.log" 2>&1
    fi
}

# Die nginx-Konfiguration und die Suite nennen feste Pfade und Namen; sie bekommen hier ihr Ziel.
prepare_paths() {
    if [ "$(readlink -f "$WEB_ROOT")" != "$PROJECT_DIR" ]; then
        # Nur die Begrüßungsseite des nginx-Pakets weicht. Liegt dort noch etwas anderes,
        # bricht rmdir ab, statt es zu löschen.
        rm -f "$WEB_ROOT/index.nginx-debian.html"
        [ ! -d "$WEB_ROOT" ] || rmdir "$WEB_ROOT"
        mkdir -p "$(dirname "$WEB_ROOT")"
        ln -s "$PROJECT_DIR" "$WEB_ROOT"
    fi

    local host
    for host in db webmail chormanager.ddev.site e2e.chormanager.ddev.site; do
        grep -qE "[[:space:]]${host}\$" /etc/hosts || echo "127.0.0.1 $host" >>/etc/hosts
    done

    install -d -o www-data -g www-data var/files-e2e
    install -m 755 tests/e2e/cloud/ddev /usr/local/bin/ddev
    mkdir -p /etc/nginx/common.d /mnt/ddev_config/nginx
    : >/etc/nginx/monitoring.conf

    # Ein Service Worker startet nur bei vertrautem Zertifikat; ignoreHTTPSErrors genügt ihm nicht.
    # Deshalb kommt es in den Zertifikatsspeicher, den Chromium liest.
    if [ ! -f /etc/ssl/certs/master.key ]; then
        openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=chormanager.ddev.site" \
            -addext "subjectAltName=DNS:chormanager.ddev.site,DNS:*.chormanager.ddev.site" \
            -keyout /etc/ssl/certs/master.key -out /etc/ssl/certs/master.crt 2>/dev/null
        chmod 600 /etc/ssl/certs/master.key
    fi
    mkdir -p "$HOME/.pki/nssdb"
    [ -f "$HOME/.pki/nssdb/cert9.db" ] || certutil -d "sql:$HOME/.pki/nssdb" -N --empty-password
    certutil -d "sql:$HOME/.pki/nssdb" -D -n chormanager-e2e 2>/dev/null || true
    certutil -d "sql:$HOME/.pki/nssdb" -A -t "CP,," -n chormanager-e2e -i /etc/ssl/certs/master.crt
}

write_config() {
    printf 'export %s\n' "${APP_ENVIRONMENT[@]}" >"$RUN_DIR/env.sh"

    # nginx sucht `include fastcgi_params` neben der eigenen Konfiguration.
    cp /etc/nginx/fastcgi_params "$RUN_DIR/fastcgi_params"
    local entry
    for entry in "${APP_ENVIRONMENT[@]}"; do
        printf 'fastcgi_param %s "%s";\n' "${entry%%=*}" "${entry#*=}" >>"$RUN_DIR/fastcgi_params"
    done

    cat >"$RUN_DIR/nginx.conf" <<EOF
user www-data;
pid $RUN_DIR/nginx.pid;
worker_processes 2;
events {}
http {
    include /etc/nginx/mime.types;
    # Wie in Dockerfile.web: Ohne diese Zuordnung verweigert der Browser pdf.js als Modul.
    types { application/javascript mjs; }
    client_max_body_size 100m;
    map \$https \$fcgi_https { default ""; on on; }
    include $PROJECT_DIR/.ddev/nginx_full/nginx-site.conf;
    # In ddev stellt der Router Mailpit unter dieser Adresse bereit.
    server {
        listen 8026 ssl;
        ssl_certificate /etc/ssl/certs/master.crt;
        ssl_certificate_key /etc/ssl/certs/master.key;
        location / { proxy_pass http://127.0.0.1:8025; }
    }
}
EOF
    cat >"$RUN_DIR/php-fpm.conf" <<EOF
[global]
pid = $RUN_DIR/php-fpm.pid
error_log = $RUN_DIR/php-fpm.log
[www]
user = www-data
group = www-data
listen = /run/php-fpm.sock
listen.owner = www-data
pm = static
pm.max_children = 8
catch_workers_output = yes
decorate_workers_output = no
php_admin_value[upload_max_filesize] = 100M
php_admin_value[post_max_size] = 100M
php_admin_value[max_file_uploads] = 50
EOF
}

stop_services() {
    local pid_file
    for pid_file in "$RUN_DIR/nginx.pid" "$RUN_DIR/php-fpm.pid"; do
        [ ! -s "$pid_file" ] || kill "$(cat "$pid_file")" 2>/dev/null || true
    done
    docker rm -f "$MAILPIT_CONTAINER" >/dev/null 2>&1 || true
}

start_services() {
    stop_services
    docker run -d --name "$MAILPIT_CONTAINER" \
        -p 127.0.0.1:8025:8025 -p 127.0.0.1:1025:1025 "$MAILPIT_IMAGE" >"$RUN_DIR/mailpit.log" 2>&1
    php-fpm8.5 --fpm-config "$RUN_DIR/php-fpm.conf"
    nginx -c "$RUN_DIR/nginx.conf" -e "$RUN_DIR/nginx.log" >"$RUN_DIR/nginx.log" 2>&1

    local url
    for url in https://e2e.chormanager.ddev.site/css/style.css https://chormanager.ddev.site:8026/api/v1/info; do
        curl -ksS -f -o /dev/null --noproxy '*' --retry 20 --retry-delay 1 --retry-all-errors "$url" \
            || { log "Nicht erreichbar: $url (Protokolle in $RUN_DIR)"; exit 1; }
    done
}

mkdir -p "$RUN_DIR"
install_packages
prepare_paths
write_config
trap stop_services EXIT
start_services
log "Umgebung steht, Suite startet"

# Ohne UTF-8 benennt Chromium einen Download mit Umlauten im Namen in "download" um.
export LANG=C.UTF-8 LC_ALL=C.UTF-8

# Der Browser spricht nur mit dem eigenen Container, nie über den Proxy der Sitzung.
export NO_PROXY="${NO_PROXY:-},.ddev.site" no_proxy="${no_proxy:-},.ddev.site"
export E2E_CHROMIUM_PATH="/opt/pw-browsers/chromium"
# Lokal gehen die Bausteine direkt per docker exec in den Web-Container; den gibt es hier nicht.
export E2E_CONTAINER_CLI=ddev
[ "$#" -gt 0 ] || set -- --project=scenarios
npx playwright test --config tests/e2e/playwright.config.mjs --trace off "$@"
