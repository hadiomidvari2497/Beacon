#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
# shellcheck source=deploy/lib.sh
. "$ROOT/deploy/lib.sh"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
assert_config() {
    local file="$1"
    [ "$(grep -Ec '^appendonly yes$' "$file")" -eq 1 ]
    [ "$(grep -Ec '^appendfsync everysec$' "$file")" -eq 1 ]
    ! grep -Eq '^[[:space:]]*#[[:space:]]*(appendonly|appendfsync)[[:space:]]+' "$file"
}
cat >"$TMP/commented.conf" <<'CONF'
bind 127.0.0.1
# appendonly no
# appendfsync always
maxmemory 256mb
CONF
configure_redis_persistence "$TMP/commented.conf"
assert_config "$TMP/commented.conf"
grep -q '^bind 127.0.0.1$' "$TMP/commented.conf"
grep -q '^maxmemory 256mb$' "$TMP/commented.conf"
[ -f "$TMP/commented.conf.beacon-backup" ]
cat >"$TMP/active.conf" <<'CONF'
appendonly no
appendonly yes
appendfsync always
appendfsync no
save 900 1
CONF
configure_redis_persistence "$TMP/active.conf"
assert_config "$TMP/active.conf"
grep -q '^save 900 1$' "$TMP/active.conf"
printf 'port 6379\n' >"$TMP/missing.conf"
configure_redis_persistence "$TMP/missing.conf"
first="$(cat "$TMP/missing.conf")"
configure_redis_persistence "$TMP/missing.conf"
[ "$first" = "$(cat "$TMP/missing.conf")" ]
assert_config "$TMP/missing.conf"
printf 'Redis persistence configuration tests passed.\n'
