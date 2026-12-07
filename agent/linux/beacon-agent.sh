#!/usr/bin/env bash
set -Eeuo pipefail
CONFIG_FILE="\${BEACON_AGENT_CONFIG:-/etc/beacon-agent.conf}"
if [[ ! -r "$CONFIG_FILE" ]]; then
  echo "Beacon Agent: configuration not readable: $CONFIG_FILE" >&2
  exit 1
fi
# Config is root-owned and readable by the dedicated beacon-agent group.
# shellcheck source=/dev/null
source "$CONFIG_FILE"
: "\${BEACON_URL:?Missing BEACON_URL}"
: "\${DEVICE_ID:?Missing DEVICE_ID}"
: "\${AGENT_TOKEN:?Missing AGENT_TOKEN}"
BEACON_URL="\${BEACON_URL%/}"
AGENT_VERSION="1.1.0"
while true; do
  payload=$(printf '{"agent_version":"%s"}' "$AGENT_VERSION")
  if curl --silent --show-error --fail --connect-timeout 5 --max-time 10 \
    --request POST "\${BEACON_URL}/api/devices/\${DEVICE_ID}/heartbeat" \
    --header "X-Beacon-Agent-Token: \${AGENT_TOKEN}" \
    --header 'Content-Type: application/json' --data "$payload" >/dev/null; then
    sleep 60
  else
    echo "Beacon heartbeat failed; retrying in 15 seconds." >&2
    sleep 15
  fi
done
