#!/usr/bin/env bash
# Update an installed Beacon: pull, dependencies, migrations, web console.
#   sudo ./deploy/update.sh
set -Eeuo pipefail
# shellcheck source=deploy/lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

require_root
load_deploy_conf
resolve_settings

cd "$APP_DIR"
log "Pulling latest code"
git pull --ff-only

log "Ensuring runtime dependencies"
apt-get install -y iputils-ping "php${PHP_VERSION}-dev" php-pear
install_mongodb_extension
if [ "$MONGODB_EXTENSION_CHANGED" = "1" ]; then
    systemctl restart "php${PHP_VERSION}-fpm"
fi
MONGODB_URI="$(env_get MONGODB_URI)"
[ -n "$MONGODB_URI" ] || die "Set MONGODB_URI in .env to the authenticated private MongoDB endpoint before updating Beacon."

log "Installing PHP dependencies"
composer_install
fix_permissions

log "Migrating database"
artisan migrate --force
artisan optimize

build_frontend

systemctl reload "php${PHP_VERSION}-fpm" nginx
restart_services
check_services
log "Updated."
