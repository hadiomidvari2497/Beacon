#!/usr/bin/env bash
set -Eeuo pipefail
SERVICE_NAME="beacon-agent"
CONFIG_FILE="/etc/beacon-agent.conf"
AGENT_DIR="/opt/beacon-agent"
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
AGENT_SOURCE="${SCRIPT_DIR}/beacon-agent.sh"
INIT_SCRIPT="/etc/init.d/${SERVICE_NAME}"

usage() {
  echo "Usage: sudo bash install.sh --url https://BEACON_HOST --device-id ID --token TOKEN"
  echo "       sudo bash install.sh --url https://BEACON_HOST --device-id ID --token-file PATH"
}
BEACON_URL=""; DEVICE_ID=""; AGENT_TOKEN=""; TOKEN_FILE=""
while (($#)); do
  case "$1" in
    --url) BEACON_URL="${2:?Missing --url}"; shift 2 ;;
    --device-id) DEVICE_ID="${2:?Missing --device-id}"; shift 2 ;;
    --token) AGENT_TOKEN="${2:?Missing --token}"; shift 2 ;;
    --token-file) TOKEN_FILE="${2:?Missing --token-file}"; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *) echo "Unknown option: $1" >&2; usage >&2; exit 2 ;;
  esac
done
[[ $EUID -eq 0 ]] || { echo "Run as root." >&2; exit 1; }
if [[ -n "$TOKEN_FILE" ]]; then
  [[ -r "$TOKEN_FILE" ]] || { echo "Token file is not readable." >&2; exit 2; }
  AGENT_TOKEN="$(<"$TOKEN_FILE")"
  rm -f -- "$TOKEN_FILE"
fi

OS_ID=""
if [[ -r /etc/os-release ]]; then
  # shellcheck source=/dev/null
  . /etc/os-release
  OS_ID="${ID:-}"
elif [[ -r /etc/centos-release ]]; then
  OS_ID="centos"
fi
if [[ "$(uname -s)" != "Linux" || -z "$OS_ID" ]]; then
  echo "A Linux distribution with /etc/os-release is required." >&2
  exit 1
fi
[[ $BEACON_URL =~ ^https?://[^[:space:]]+$ ]] || { echo "Invalid --url." >&2; exit 2; }
[[ $DEVICE_ID =~ ^[0-9]+$ ]] || { echo "--device-id must be numeric." >&2; exit 2; }
[[ -n $AGENT_TOKEN && ! $AGENT_TOKEN =~ [[:space:]] ]] || { echo "Invalid --token." >&2; exit 2; }
[[ -f $AGENT_SOURCE ]] || { echo "Missing $AGENT_SOURCE" >&2; exit 1; }

if ! command -v curl >/dev/null 2>&1; then
  if command -v apt-get >/dev/null 2>&1; then
    apt-get update
    DEBIAN_FRONTEND=noninteractive apt-get install -y curl ca-certificates
  elif command -v dnf >/dev/null 2>&1; then
    dnf install -y curl ca-certificates
  elif command -v yum >/dev/null 2>&1; then
    yum install -y curl ca-certificates
  elif command -v zypper >/dev/null 2>&1; then
    zypper --non-interactive install curl ca-certificates
  elif command -v apk >/dev/null 2>&1; then
    apk add --no-cache curl ca-certificates
  elif command -v pacman >/dev/null 2>&1; then
    pacman -Sy --noconfirm curl ca-certificates
  else
    echo "curl missing; no supported package manager found." >&2
    exit 1
  fi
fi
command -v curl >/dev/null 2>&1 || { echo "curl installation failed." >&2; exit 1; }

NOLOGIN="/sbin/nologin"
[[ -x "$NOLOGIN" ]] || NOLOGIN="/usr/sbin/nologin"
[[ -x "$NOLOGIN" ]] || NOLOGIN="/bin/false"
install -d -m 0755 "$AGENT_DIR"
install -m 0755 "$AGENT_SOURCE" "$AGENT_DIR/beacon-agent.sh"
{
  printf 'BEACON_URL=%q\n' "${BEACON_URL%/}"
  printf 'DEVICE_ID=%q\n' "$DEVICE_ID"
  printf 'AGENT_TOKEN=%q\n' "$AGENT_TOKEN"
} > "$CONFIG_FILE"
if ! id beacon-agent >/dev/null 2>&1; then
  if command -v useradd >/dev/null 2>&1; then
    useradd --system --no-create-home --home-dir /var/lib/beacon-agent --shell "$NOLOGIN" beacon-agent
  elif command -v adduser >/dev/null 2>&1; then
    adduser -S -D -H -h /var/lib/beacon-agent -s "$NOLOGIN" beacon-agent
  else
    echo "Neither useradd nor adduser is available." >&2
    exit 1
  fi
fi
chown root:beacon-agent "$CONFIG_FILE"
chmod 0640 "$CONFIG_FILE"

BEACON_SYSLOG_HOST="$(printf "%s" "${BEACON_URL#*://}" | cut -d/ -f1 | sed -E "s/:[0-9]+$//")"

# Configure forwarding of every syslog facility and severity to Beacon.
SYSLOG_FORWARD_FILE="/etc/rsyslog.d/60-beacon.conf"
if ! command -v rsyslogd >/dev/null 2>&1; then
  if command -v apt-get >/dev/null 2>&1; then
    DEBIAN_FRONTEND=noninteractive apt-get install -y rsyslog
  elif command -v dnf >/dev/null 2>&1; then
    dnf install -y rsyslog
  elif command -v yum >/dev/null 2>&1; then
    yum install -y rsyslog
  elif command -v zypper >/dev/null 2>&1; then
    zypper --non-interactive install rsyslog
  elif command -v apk >/dev/null 2>&1; then
    apk add --no-cache rsyslog
  elif command -v pacman >/dev/null 2>&1; then
    pacman -Sy --noconfirm rsyslog
  else
    echo "rsyslog is missing and no supported package manager is available." >&2
    exit 1
  fi
fi
command -v rsyslogd >/dev/null 2>&1 || { echo "rsyslog installation failed." >&2; exit 1; }
install -d -m 0755 /etc/rsyslog.d
cat > "$SYSLOG_FORWARD_FILE" <<EOF
# Forward all syslog facilities and priorities to Beacon; keep local logging enabled.
*.* action(
    type="omfwd"
    target="${BEACON_SYSLOG_HOST}"
    port="514"
    protocol="udp"
)
EOF
if ! rsyslogd -N1; then
  echo "rsyslog configuration validation failed; refusing to restart rsyslog." >&2
  exit 1
fi
if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]; then
  systemctl enable --now rsyslog
  systemctl restart rsyslog
elif command -v rc-service >/dev/null 2>&1 && command -v rc-update >/dev/null 2>&1; then
  rc-update add rsyslog default
  rc-service rsyslog restart || rc-service rsyslog start
elif [[ -x /etc/init.d/rsyslog ]]; then
  if command -v chkconfig >/dev/null 2>&1; then
    chkconfig rsyslog on
  fi
  service rsyslog restart
else
  echo "Could not enable or restart rsyslog on this init system." >&2
  exit 1
fi
echo "All syslog facilities and priorities are configured to forward to Beacon over UDP/514."

if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]; then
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
  echo "Beacon Agent installed with systemd. Check: systemctl status $SERVICE_NAME"
elif command -v rc-service >/dev/null 2>&1 && command -v rc-update >/dev/null 2>&1; then
  cat > "$INIT_SCRIPT" <<'EOF'
#!/sbin/openrc-run
name="Beacon Monitoring Agent"
command="/opt/beacon-agent/beacon-agent.sh"
command_background="yes"
pidfile="/run/beacon-agent.pid"
command_user="beacon-agent:beacon-agent"
output_log="/var/log/beacon-agent.log"
error_log="/var/log/beacon-agent.log"
depend() {
  need net
}
EOF
  chmod 0755 "$INIT_SCRIPT"
  rc-update add "$SERVICE_NAME" default
  rc-service "$SERVICE_NAME" start
  echo "Beacon Agent installed with OpenRC. Check: rc-service $SERVICE_NAME status"
elif [[ -d /etc/init.d ]] && { command -v service >/dev/null 2>&1 || command -v chkconfig >/dev/null 2>&1; }; then
  cat > "$INIT_SCRIPT" <<'EOF'
#!/bin/sh
# chkconfig: 345 90 10
# description: Beacon Monitoring Agent
AGENT="/opt/beacon-agent/beacon-agent.sh"
PIDFILE="/var/run/beacon-agent.pid"
LOGFILE="/var/log/beacon-agent.log"
AGENT_USER="beacon-agent"
running() {
  [ -s "$PIDFILE" ] || return 1
  PID="$(cat "$PIDFILE" 2>/dev/null)"
  [ -n "$PID" ] && kill -0 "$PID" 2>/dev/null
}
start_agent() {
  if running; then echo "Beacon Agent already running."; return 0; fi
  rm -f "$PIDFILE"
  touch "$LOGFILE"; chown "$AGENT_USER":"$AGENT_USER" "$LOGFILE"
  su -s /bin/bash -c "nohup '$AGENT' >> '$LOGFILE' 2>&1 & echo \$!" "$AGENT_USER" > "$PIDFILE"
  sleep 1
  running || { rm -f "$PIDFILE"; echo "Agent failed to start; inspect $LOGFILE." >&2; return 1; }
  echo "Beacon Agent started."
}
stop_agent() {
  if ! running; then rm -f "$PIDFILE"; echo "Beacon Agent is stopped."; return 0; fi
  PID="$(cat "$PIDFILE")"; kill "$PID" 2>/dev/null || true
  COUNT=0
  while kill -0 "$PID" 2>/dev/null && [ "$COUNT" -lt 10 ]; do sleep 1; COUNT=$((COUNT + 1)); done
  if kill -0 "$PID" 2>/dev/null; then kill -9 "$PID" 2>/dev/null || true; fi
  rm -f "$PIDFILE"; echo "Beacon Agent stopped."
}
case "$1" in
  start) start_agent ;;
  stop) stop_agent ;;
  restart) stop_agent; start_agent ;;
  status) running && echo "Beacon Agent is running." || { echo "Beacon Agent is stopped."; exit 3; } ;;
  *) echo "Usage: $0 {start|stop|restart|status}"; exit 2 ;;
esac
EOF
  chmod 0755 "$INIT_SCRIPT"
  if command -v chkconfig >/dev/null 2>&1; then
    chkconfig --add "$SERVICE_NAME" 2>/dev/null || true
    chkconfig "$SERVICE_NAME" on
  fi
  "$INIT_SCRIPT" start
  echo "Beacon Agent installed with SysVinit. Check: $INIT_SCRIPT status"
else
  echo "Unsupported init system. Use the manual installation guide for this host." >&2
  exit 1
fi
