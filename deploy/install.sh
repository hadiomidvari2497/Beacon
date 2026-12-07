#!/usr/bin/env bash
# Beacon native installer (no Docker) for Ubuntu 24.04.
#
#   sudo ./deploy/install.sh                         # standard
#   sudo BEACON_MIRRORS=ir ./deploy/install.sh       # mirrors reachable from Iran
#
# Optional variables:
#   BEACON_PORT=80          nginx listen port
#   BEACON_SERVER_NAME=_    nginx server_name
#   BEACON_APP_URL=...      value for APP_URL in .env
#   SKIP_FRONTEND=1         install the API only, do not build the web console
#   ADMIN_EMAIL=you@x.com   create the first admin without asking for the email
# Safe to run again: existing secrets and data are kept.
set -Eeuo pipefail
# shellcheck source=deploy/lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

require_root
load_deploy_conf
resolve_settings

[ -f /etc/os-release ] && . /etc/os-release
if [ "${ID:-}" != "ubuntu" ] || [ "${VERSION_ID:-}" != "24.04" ]; then
    warn "Tested on Ubuntu 24.04 only (found: ${PRETTY_NAME:-unknown})."
fi
case "$APP_DIR" in
    /root/*) die "Move the project out of /root (for example to /opt/beacon): nginx cannot read it there." ;;
esac

export DEBIAN_FRONTEND=noninteractive

log "Installing system packages"
apt-get update -y
apt-cache policy "php${PHP_VERSION}-fpm" | grep -q 'Candidate: [0-9]' \
    || die "php${PHP_VERSION}-fpm is not available from your apt sources."
apt-get install -y \
    nginx mysql-server redis-server composer \
    "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" "php${PHP_VERSION}-mysql" \
    "php${PHP_VERSION}-mbstring" "php${PHP_VERSION}-xml" "php${PHP_VERSION}-curl" \
    "php${PHP_VERSION}-intl" "php${PHP_VERSION}-zip" "php${PHP_VERSION}-bcmath" \
    "php${PHP_VERSION}-opcache" \
    git unzip curl openssl ca-certificates xz-utils iputils-ping

log "Preparing .env"
[ -f "$ENV_FILE" ] || cp "$APP_DIR/.env.example" "$ENV_FILE"
env_ensure_secret APP_KEY gen_appkey
env_ensure_secret DB_PASSWORD gen_hex
env_ensure_secret REDIS_PASSWORD gen_hex
env_set APP_ENV production
env_set APP_DEBUG false
env_set DB_HOST 127.0.0.1
env_set REDIS_HOST 127.0.0.1
env_set APP_URL "${BEACON_APP_URL:-http://localhost}"
fix_permissions

DB_NAME="$(env_get DB_DATABASE)"; DB_NAME="${DB_NAME:-beacon}"
DB_USER="$(env_get DB_USERNAME)"; DB_USER="${DB_USER:-beacon}"
DB_PASS="$(env_get DB_PASSWORD)"
REDIS_PASS="$(env_get REDIS_PASSWORD)"

log "Configuring MySQL"
systemctl enable --now mysql
for _ in $(seq 1 30); do mysqladmin ping --silent >/dev/null 2>&1 && break; sleep 2; done
mysqladmin ping --silent >/dev/null 2>&1 || die "MySQL did not start."
mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}';
ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
ALTER USER '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

log "Configuring Redis"
REDIS_CONF=/etc/redis/redis.conf
if grep -q '^requirepass ' "$REDIS_CONF"; then
    sed -i "s|^requirepass .*|requirepass ${REDIS_PASS}|" "$REDIS_CONF"
else
    printf '\nrequirepass %s\n' "$REDIS_PASS" >>"$REDIS_CONF"
fi
configure_redis_persistence "$REDIS_CONF"
systemctl enable redis-server
systemctl restart redis-server
log "Verifying Redis persistence settings"
redis_ready=0
for _ in $(seq 1 15); do
    if redis-cli -h 127.0.0.1 -a "$REDIS_PASS" --no-auth-warning ping 2>/dev/null | grep -q PONG; then
        redis_ready=1
        break
    fi
    sleep 2
done
[ "$redis_ready" -eq 1 ] || die "Redis did not become ready after configuration."
redis_aof="$(redis-cli -h 127.0.0.1 -a "$REDIS_PASS" --no-auth-warning --raw CONFIG GET appendonly | tail -n1)"
redis_fsync="$(redis-cli -h 127.0.0.1 -a "$REDIS_PASS" --no-auth-warning --raw CONFIG GET appendfsync | tail -n1)"
[ "$redis_aof" = "yes" ] || die "Redis appendonly is not enabled (reported: $redis_aof)."
[ "$redis_fsync" = "everysec" ] || die "Redis appendfsync is not everysec (reported: $redis_fsync)."

log "Installing PHP dependencies"
composer_install
fix_permissions

log "Migrating database"
artisan migrate --seed --force
artisan optimize

build_frontend

log "Configuring nginx"
systemctl enable --now "php${PHP_VERSION}-fpm" nginx
sed -e "s|__APP_DIR__|${APP_DIR}|g" \
    -e "s|__PORT__|${BEACON_PORT}|g" \
    -e "s|__SERVER_NAME__|${BEACON_SERVER_NAME}|g" \
    -e "s|__PHP_SOCK__|${PHP_SOCK}|g" \
    "$APP_DIR/deploy/nginx/beacon.conf.template" >/etc/nginx/sites-available/beacon
ln -sfn /etc/nginx/sites-available/beacon /etc/nginx/sites-enabled/beacon
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl reload nginx
systemctl restart "php${PHP_VERSION}-fpm"

log "Installing syslog receiver and worker"
install_services
check_services

save_deploy_conf

log "Health check"
ok=0
for _ in $(seq 1 15); do
    if out="$(curl -fsS "http://127.0.0.1:${BEACON_PORT}/api/health/dependencies" 2>/dev/null)"; then ok=1; break; fi
    sleep 2
done
if [ "$ok" -ne 1 ]; then
    warn "Health check failed. Look at: journalctl -u php${PHP_VERSION}-fpm -n 50; tail /var/log/nginx/error.log; tail ${APP_DIR}/storage/logs/*.log"
    exit 1
fi
echo "$out"

if [ -t 0 ]; then
    email="${ADMIN_EMAIL:-}"
    if [ -z "$email" ]; then
        read -r -p "Admin email for the first user (empty to skip): " email || true
    fi
    if [ -n "$email" ]; then
        artisan beacon:user-create "Beacon Admin" "$email" --role=admin
    fi
fi

cat <<DONE

Beacon is installed.
  Web console : http://<server-ip>$([ "$BEACON_PORT" = "80" ] || printf ':%s' "$BEACON_PORT")/
  API health  : http://<server-ip>/api/health
  Syslog      : UDP/TCP 514 on this server (register each device with its IP first)
  Update      : sudo ./deploy/update.sh
  Create user : cd ${APP_DIR} && sudo -u www-data php artisan beacon:user-create "Name" email --role=admin
DONE
; then redis_ready=1; break; fi
    sleep 2
done
[ "$redis_ready" -eq 1 ] || die "Redis did not become ready after configuration."
redis_aof="$(redis-cli -h 127.0.0.1 -a "$REDIS_PASS" --no-auth-warning --raw CONFIG GET appendonly | tail -n1)"
redis_fsync="$(redis-cli -h 127.0.0.1 -a "$REDIS_PASS" --no-auth-warning --raw CONFIG GET appendfsync | tail -n1)"
[ "$redis_aof" = "yes" ] || die "Redis appendonly is not enabled (reported: $redis_aof)."
[ "$redis_fsync" = "everysec" ] || die "Redis appendfsync is not everysec (reported: $redis_fsync)."

log "Installing PHP dependencies"
composer_install
fix_permissions

log "Migrating database"
artisan migrate --seed --force
artisan optimize

build_frontend

log "Configuring nginx"
systemctl enable --now "php${PHP_VERSION}-fpm" nginx
sed -e "s|__APP_DIR__|${APP_DIR}|g" \
    -e "s|__PORT__|${BEACON_PORT}|g" \
    -e "s|__SERVER_NAME__|${BEACON_SERVER_NAME}|g" \
    -e "s|__PHP_SOCK__|${PHP_SOCK}|g" \
    "$APP_DIR/deploy/nginx/beacon.conf.template" >/etc/nginx/sites-available/beacon
ln -sfn /etc/nginx/sites-available/beacon /etc/nginx/sites-enabled/beacon
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl reload nginx
systemctl restart "php${PHP_VERSION}-fpm"

log "Installing syslog receiver and worker"
install_services
check_services

save_deploy_conf

log "Health check"
ok=0
for _ in $(seq 1 15); do
    if out="$(curl -fsS "http://127.0.0.1:${BEACON_PORT}/api/health/dependencies" 2>/dev/null)"; then ok=1; break; fi
    sleep 2
done
if [ "$ok" -ne 1 ]; then
    warn "Health check failed. Look at: journalctl -u php${PHP_VERSION}-fpm -n 50; tail /var/log/nginx/error.log; tail ${APP_DIR}/storage/logs/*.log"
    exit 1
fi
echo "$out"

if [ -t 0 ]; then
    email="${ADMIN_EMAIL:-}"
    if [ -z "$email" ]; then
        read -r -p "Admin email for the first user (empty to skip): " email || true
    fi
    if [ -n "$email" ]; then
        artisan beacon:user-create "Beacon Admin" "$email" --role=admin
    fi
fi

cat <<DONE

Beacon is installed.
  Web console : http://<server-ip>$([ "$BEACON_PORT" = "80" ] || printf ':%s' "$BEACON_PORT")/
  API health  : http://<server-ip>/api/health
  Syslog      : UDP/TCP 514 on this server (register each device with its IP first)
  Update      : sudo ./deploy/update.sh
  Create user : cd ${APP_DIR} && sudo -u www-data php artisan beacon:user-create "Name" email --role=admin
DONE
