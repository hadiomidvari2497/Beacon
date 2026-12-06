#!/usr/bin/env bash
# Dump the Beacon database to /var/backups/beacon (14 days retention).
# Run daily:  sudo ln -s "$PWD/deploy/backup.sh" /etc/cron.daily/beacon-backup
set -Eeuo pipefail
# shellcheck source=deploy/lib.sh
. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/lib.sh"

require_root
DEST="${BEACON_BACKUP_DIR:-/var/backups/beacon}"
mkdir -p "$DEST"
chmod 700 "$DEST"
DB_NAME="$(env_get DB_DATABASE)"
file="$DEST/beacon-$(date +%F-%H%M).sql.gz"
mysqldump --single-transaction --routines "${DB_NAME:-beacon}" | gzip >"$file"
chmod 600 "$file"
find "$DEST" -name 'beacon-*.sql.gz' -mtime +14 -delete
echo "Backup written: $file"
