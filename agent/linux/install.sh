#!/usr/bin/env bash
set -Eeuo pipefail

SERVICE_NAME="beacon-agent"
CONFIG_FILE="/etc/beacon-agent.conf"
AGENT_DIR="/opt/beacon-agent"
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
AGENT_SOURCE="${SCRIPT_DIR}/beacon-agent.sh"

usage() {
  cat <<'EOF'
Beacon Agent installer

Usage:
  sudo ./install.sh --url https://beacon.example.com --device-id 123 --token DEVICE_TOKEN

Options:
  --url         Beacon base URL
  --device-id   Numeric device ID shown in Beacon
  --token       Agent token shown once when the device is created
EOF
}

BEACON_URL=""
DEVICE_ID=""
AGENT_TOKEN=""
while (($#)); do
  case "$1" in
    --url) BEACON_URL="${2:?Missing value for --url}"; shift 2 ;;
    --device-id) DEVICE_ID="${2:?Missing value for --device-id}"; shift 2 ;;
    --token) AGENT_TOKEN="${2:?Missing value for --token}"; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *) echo "Unknown option: $1" >&2; usage >&2; exit 2 ;;
  esac
done

if [[ $EUID -ne 0 ]]; then
  echo "Run this installer with sudo or as root." >&2
  exit 1
fi
if [[ ! -r /etc/os-release ]]; then
  echo "Cannot identify operating system (/etc/os-release missing)." >&2
  exit 1
fi
# shellcheck source=/dev/null
source /etc/os-release
if [[ "${ID:-}" != "ubuntu" ]]; then
  echo "This installer currently supports Ubuntu. Detected: ${PRETTY_NAME:-unknown}" >&2
  exit 1
fi
if ! command -v systemctl >/dev/null 2>&1 || [[ ! -d /run/systemd/system ]]; then
  echo "A running systemd instance is required." >&2
  exit 1
fi
if [[ ! $BEACON_URL =~ ^https?://[^[:space:]]+$ ]]; then
  echo "--url must be a valid http:// or https:// URL." >&2
  exit 2
fi
if [[ ! $DEVICE_ID =~ ^[0-9]+$ ]]; then
  echo "--device-id must be numeric." >&2
  exit 2
fi
if [[ -z $AGENT_TOKEN || $AGENT_TOKEN =~ [[:space:]] ]]; then
  echo "A valid --token is required." >&2
  exit 2
fi
if [[ ! -f $AGENT_SOURCE ]]; then
  echo "Agent script not found: $AGENT_SOURCE" >&2
  exit 1
fi

if ! command -v curl >/dev/null 2>&1; then
  apt-get update
  DEBIAN_FRONTEND=noninteractive apt-get install -y curl ca-certificates
fi

install -d -m 0755 "$AGENT_DIR"
install -m 0755 "$AGENT_SOURCE" "$AGENT_DIR/beacon-agent.sh"
{
  printf 'BEACON_URL=%q\n' "${BEACON_URL%/}"
  printf 'DEVICE_ID=%q\n' "$DEVICE_ID"
  printf 'AGENT_TOKEN=%q\n' "$AGENT_TOKEN"
} > "$CONFIG_FILE"
if ! id beacon-agent >/dev/null 2>&1; then
  useradd --system --no-create-home --home-dir /var/lib/beacon-agent --shell /usr/sbin/nologin beacon-agent
fi
chown root:beacon-agent "$CONFIG_FILE"
chmod 0640 "$CONFIG_FILE"

cat > "/etc/systemd/system/${SERVICE_NAME}.service" <<EOF
[Unit]
Description=Beacon Monitoring Agent
Wants=network-online.target
After=network-online.target

[Service]
Type=simple
ExecStart=${AGENT_DIR}/beacon-agent.sh
Restart=always
RestartSec=10
User=beacon-agent
Group=beacon-agent
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=/var/lib/beacon-agent
StateDirectory=beacon-agent

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
systemctl enable --now "$SERVICE_NAME"
echo "Beacon Agent installed and enabled."
echo "Check status: systemctl status $SERVICE_NAME"
echo "View logs:    journalctl -u $SERVICE_NAME -f"
