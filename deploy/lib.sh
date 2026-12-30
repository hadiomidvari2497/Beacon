#!/usr/bin/env bash
# Shared helpers for deploy/install.sh and deploy/update.sh (sourced, not executed).

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$APP_DIR/.env"
DEPLOY_CONF="$APP_DIR/.env.deploy"

log()  { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33mWARN:\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31mERROR:\033[0m %s\n' "$*" >&2; exit 1; }

require_root() {
    [ "$(id -u)" -eq 0 ] || die "Run as root (sudo)."
}

# Load saved deployment settings without overriding variables set by the caller.
load_deploy_conf() {
    [ -f "$DEPLOY_CONF" ] || return 0
    local k v
    while IFS='=' read -r k v; do
        case "$k" in
            BEACON_MIRRORS|BEACON_PORT|BEACON_SERVER_NAME|SKIP_FRONTEND|PHP_VERSION)
                [ -z "${!k+x}" ] && export "$k=$v"
                ;;
        esac
    done <"$DEPLOY_CONF"
    return 0
}

save_deploy_conf() {
    cat >"$DEPLOY_CONF" <<CONF
BEACON_MIRRORS=$BEACON_MIRRORS
BEACON_PORT=$BEACON_PORT
BEACON_SERVER_NAME=$BEACON_SERVER_NAME
SKIP_FRONTEND=$SKIP_FRONTEND
PHP_VERSION=$PHP_VERSION
CONF
}

# Defaults + mirror presets. BEACON_MIRRORS=ir uses mirrors reachable from Iran.
resolve_settings() {
    : "${BEACON_MIRRORS:=none}"
    : "${BEACON_PORT:=80}"
    : "${BEACON_SERVER_NAME:=_}"
    : "${SKIP_FRONTEND:=0}"
    : "${PHP_VERSION:=8.3}"
    : "${NODE_VERSION:=22.12.0}"
    case "$BEACON_MIRRORS" in
        ir)
            : "${COMPOSER_REPO_URL:=https://mirrors.cloud.tencent.com/composer}"
            : "${NPM_REGISTRY:=https://registry.npmmirror.com}"
            : "${NODE_BASE_URL:=https://cdn.npmmirror.com/binaries/node}"
            ;;
        none)
            : "${COMPOSER_REPO_URL:=}"
            : "${NPM_REGISTRY:=}"
            : "${NODE_BASE_URL:=https://nodejs.org/dist}"
            ;;
        *) die "BEACON_MIRRORS must be 'none' or 'ir' (got '$BEACON_MIRRORS')." ;;
    esac
    export PHP_SOCK="/run/php/php${PHP_VERSION}-fpm.sock"
}

# ---- .env helpers (values must not contain backslashes) ----
env_get() {
    [ -f "$ENV_FILE" ] || return 0
    grep -m1 "^$1=" "$ENV_FILE" | cut -d= -f2- || true
}

env_set() {
    local key="$1" value="$2" tmp
    if grep -q "^${key}=" "$ENV_FILE"; then
        tmp="$(mktemp)"
        awk -v k="$key" -v v="$value" 'BEGIN{FS=OFS="="} $1==k{print k "=" v; next} {print}' "$ENV_FILE" >"$tmp"
        cat "$tmp" >"$ENV_FILE"
        rm -f "$tmp"
    else
        printf '%s=%s\n' "$key" "$value" >>"$ENV_FILE"
    fi
}

# Keep an existing real secret; otherwise generate one.
env_ensure_secret() {
    local key="$1" generator="$2" current
    current="$(env_get "$key")"
    case "$current" in
        ''|change-this*) env_set "$key" "$($generator)" ;;
    esac
}

gen_hex()    { openssl rand -hex 24; }
gen_appkey() { printf 'base64:%s' "$(openssl rand -base64 32)"; }

# Ensure Redis persistence directives are active, even when Ubuntu defaults are commented out.
# Keep one canonical directive and preserve unrelated settings. Back up the original once.
configure_redis_persistence() {
    local conf="${1:?Redis config path is required}" tmp
    [ -f "$conf" ] || die "Redis config not found: $conf"
    if [ ! -e "${conf}.beacon-backup" ]; then cp -a "$conf" "${conf}.beacon-backup"; fi
    tmp="$(mktemp "${conf}.XXXXXX")"
    if ! awk '
        /^[[:space:]]*#?[[:space:]]*appendonly[[:space:]]+/ { if (!appendonly++) print "appendonly yes"; next }
        /^[[:space:]]*#?[[:space:]]*appendfsync[[:space:]]+/ { if (!appendfsync++) print "appendfsync everysec"; next }
        { print }
        END { if (!appendonly) print "appendonly yes"; if (!appendfsync) print "appendfsync everysec" }
    ' "$conf" >"$tmp"; then
        rm -f "$tmp"
        die "Could not prepare Redis persistence configuration."
    fi
    chmod --reference="$conf" "$tmp"
    chown --reference="$conf" "$tmp"
    mv "$tmp" "$conf"
}

# Install a current MongoDB PHP driver compatible with mongodb/laravel-mongodb.
# Ubuntu 24.04's packaged extension is older than the supported Composer driver range,
# so build the current PECL release against the selected PHP API.
export MONGODB_EXTENSION_CHANGED=0
install_mongodb_extension() {
    local current
    current="$(php -r 'echo phpversion("mongodb") ?: "";')"
    if [ -n "$current" ] && php -r 'exit(version_compare(phpversion("mongodb"), "1.21.0", ">=") ? 0 : 1);'; then
        log "MongoDB PHP extension $current is already compatible"
        return 0
    fi

    log "Building MongoDB PHP extension from PECL"
    if ! printf '\n' | pecl install mongodb; then
        die "Could not install the MongoDB PHP extension. Check PECL connectivity and PHP development headers."
    fi
    printf 'extension=mongodb.so\n' >"/etc/php/${PHP_VERSION}/mods-available/mongodb.ini"
    phpenmod -v "$PHP_VERSION" mongodb

    php -r 'exit(extension_loaded("mongodb") && version_compare(phpversion("mongodb"), "1.21.0", ">=") ? 0 : 1);' \
        || die "MongoDB PHP extension is missing or too old after installation."
    MONGODB_EXTENSION_CHANGED=1
}

# ---- app tasks ----
artisan() { (cd "$APP_DIR" && runuser -u www-data -- php artisan "$@"); }

fix_permissions() {
    chown -R www-data:www-data "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"
    chmod -R ug+rwX "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"
    if [ -f "$ENV_FILE" ]; then
        chown root:www-data "$ENV_FILE"
        chmod 640 "$ENV_FILE"
    fi
}

configure_composer_mirror() {
    [ -n "${COMPOSER_REPO_URL:-}" ] || return 0
    log "Composer mirror: $COMPOSER_REPO_URL"
    composer config -g repo.packagist false
    composer config -g repo.packagist.org false
    composer config -g repo.beacon-mirror composer "$COMPOSER_REPO_URL"
}

composer_install() {
    export COMPOSER_ALLOW_SUPERUSER=1
    configure_composer_mirror
    local i
    # Some mirrors answer 404 for a file the first time they proxy it, so retry.
    for i in 1 2 3 4 5; do
        if (cd "$APP_DIR" && composer install --no-dev --prefer-dist --optimize-autoloader \
            --no-interaction --no-progress); then
            return 0
        fi
        warn "composer install failed (attempt $i/5); retrying in 5s..."
        sleep 5
    done
    die "composer install failed. Check connectivity or try BEACON_MIRRORS=ir."
}

node_ok() {
    command -v node >/dev/null 2>&1 || return 1
    node -e 'const [a,b]=process.versions.node.split(".").map(Number);process.exit((a>22||(a===22&&b>=12)||(a===20&&b>=19))?0:1)'
}

ensure_node() {
    node_ok && return 0
    local arch name file tmp
    case "$(uname -m)" in
        x86_64)  arch=x64 ;;
        aarch64) arch=arm64 ;;
        *) die "Unsupported CPU architecture for the Node.js download: $(uname -m)" ;;
    esac
    name="node-v${NODE_VERSION}-linux-${arch}"
    file="${name}.tar.xz"
    tmp="$(mktemp -d)"
    log "Installing Node.js ${NODE_VERSION} from ${NODE_BASE_URL}"
    curl -fL --retry 3 -o "$tmp/$file" "${NODE_BASE_URL}/v${NODE_VERSION}/${file}" \
        || die "Could not download Node.js. Set NODE_BASE_URL, or install Node >= 22.12 yourself, or use SKIP_FRONTEND=1."
    if curl -fsSL --retry 2 -o "$tmp/SHASUMS256.txt" "${NODE_BASE_URL}/v${NODE_VERSION}/SHASUMS256.txt"; then
        (cd "$tmp" && grep " ${file}\$" SHASUMS256.txt | sha256sum -c -) \
            || die "Node.js checksum mismatch."
    else
        warn "Could not fetch SHASUMS256.txt; skipping checksum verification."
    fi
    tar -xJf "$tmp/$file" -C /opt
    ln -sfn "/opt/${name}" /opt/node
    ln -sf /opt/node/bin/node /usr/local/bin/node
    ln -sf /opt/node/bin/npm /usr/local/bin/npm
    ln -sf /opt/node/bin/npx /usr/local/bin/npx
    rm -rf "$tmp"
    node_ok || die "Node.js installation failed."
}

build_frontend() {
    if [ "${SKIP_FRONTEND:-0}" = "1" ]; then
        log "SKIP_FRONTEND=1: not building the web console."
        return 0
    fi
    ensure_node
    log "Building the web console (frontend/dist)"
    local reg=()
    [ -n "${NPM_REGISTRY:-}" ] && reg=(--registry "$NPM_REGISTRY")
    (
        cd "$APP_DIR/frontend" || exit 1
        npm ci --no-audit --no-fund "${reg[@]}"
        npm run build
    )
}

INGEST_UNITS=(beacon-syslog-worker beacon-syslog-receiver)

# Syslog receiver + worker (systemd) and the Laravel scheduler (cron).
install_services() {
    local unit
    for unit in "${INGEST_UNITS[@]}"; do
        sed -e "s|__APP_DIR__|${APP_DIR}|g" \
            "$APP_DIR/deploy/systemd/${unit}.service" >"/etc/systemd/system/${unit}.service"
    done
    printf '* * * * * www-data cd %s && /usr/bin/php artisan schedule:run >/dev/null 2>&1\n' "$APP_DIR" \
        >/etc/cron.d/beacon-schedule
    chmod 644 /etc/cron.d/beacon-schedule
    systemctl daemon-reload
    systemctl enable "${INGEST_UNITS[@]}"
    systemctl restart "${INGEST_UNITS[@]}"
}

restart_services() {
    if [ -f "/etc/systemd/system/${INGEST_UNITS[0]}.service" ]; then
        systemctl restart "${INGEST_UNITS[@]}"
    else
        warn "Ingest services are not installed yet; run deploy/install.sh."
    fi
}

check_services() {
    local unit
    sleep 2
    for unit in "${INGEST_UNITS[@]}"; do
        systemctl is-active --quiet "$unit" \
            || warn "$unit is not running. See: journalctl -u $unit -n 30 --no-pager"
    done
}
