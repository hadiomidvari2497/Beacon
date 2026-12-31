#!/usr/bin/env bash
# Installs the Beacon Agent on Linux (systemd, OpenRC or SysVinit).
#
#   sudo bash install.sh --server beacon.example.com            # the agent registers itself; approve it in Beacon
#   sudo bash install.sh --server HOST --binary ./beacon-agent  # use a binary you already have
#   sudo bash install.sh --url https://HOST --device-id ID --token-file F   # a device created in the panel
#
# Options: --pin SHA256   trust a self-signed server certificate with this fingerprint
#          --insecure     skip certificate checks for the binary download only
#          --no-audit     do not install/configure auditd (program execution and file owners)
#          --keep-syslog  keep the old rsyslog forwarding to Beacon (default: remove it, the agent replaces it)
set -Eeuo pipefail

SERVICE_NAME="beacon-agent"
AGENT_DIR="/opt/beacon-agent"
DATA_DIR="/var/lib/beacon-agent"
AGENT_BIN="${AGENT_DIR}/beacon-agent"
INIT_SCRIPT="/etc/init.d/${SERVICE_NAME}"
LEGACY_CONF="/etc/beacon-agent.conf"

usage() {
  sed -n '2,12p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

SERVER=""; PIN=""; BINARY=""; INSECURE=0; AUDIT=1; KEEP_SYSLOG=0
DEVICE_ID=""; AGENT_TOKEN=""; TOKEN_FILE=""
while (($#)); do
  case "$1" in
    --server|--url) SERVER="${2:?Missing value for $1}"; shift 2 ;;
    --pin) PIN="${2:?Missing --pin}"; shift 2 ;;
    --binary) BINARY="${2:?Missing --binary}"; shift 2 ;;
    --device-id) DEVICE_ID="${2:?Missing --device-id}"; shift 2 ;;
    --token) AGENT_TOKEN="${2:?Missing --token}"; shift 2 ;;
    --token-file) TOKEN_FILE="${2:?Missing --token-file}"; shift 2 ;;
    --insecure) INSECURE=1; shift ;;
    --no-audit) AUDIT=0; shift ;;
    --keep-syslog) KEEP_SYSLOG=1; shift ;;
    -h|--help) usage; exit 0 ;;
    *) echo "Unknown option: $1" >&2; usage >&2; exit 2 ;;
  esac
done

[[ $EUID -eq 0 ]] || { echo "Run as root (for example: sudo bash install.sh ...)." >&2; exit 1; }
[[ "$(uname -s)" == "Linux" ]] || { echo "This installer is for Linux." >&2; exit 1; }
[[ -n "$SERVER" ]] || { echo "Missing --server (the address of your Beacon server)." >&2; usage >&2; exit 2; }
[[ -z "$DEVICE_ID" || "$DEVICE_ID" =~ ^[0-9]+$ ]] || { echo "--device-id must be numeric." >&2; exit 2; }

# A device created in the panel (this is also how the "install over SSH" button calls us).
PREREGISTERED=0
if [[ -n "$DEVICE_ID" ]]; then
  PREREGISTERED=1
  if [[ -n "$TOKEN_FILE" ]]; then
    [[ -r "$TOKEN_FILE" ]] || { echo "Token file is not readable." >&2; exit 2; }
    AGENT_TOKEN="$(<"$TOKEN_FILE")"
    rm -f -- "$TOKEN_FILE"
  fi
  [[ -n $AGENT_TOKEN && ! $AGENT_TOKEN =~ [[:space:]] ]] || { echo "Invalid or missing token." >&2; exit 2; }
fi

case "$(uname -m)" in
  x86_64|amd64) ARCH=amd64 ;;
  aarch64|arm64) ARCH=arm64 ;;
  *) echo "Unsupported CPU architecture: $(uname -m) (supported: x86_64, aarch64)." >&2; exit 1 ;;
esac

pkg_install() { # pkg_install <apt-name> <rpm-name>
  if command -v apt-get >/dev/null 2>&1; then
    DEBIAN_FRONTEND=noninteractive apt-get install -y "$1"
  elif command -v dnf >/dev/null 2>&1; then dnf install -y "$2"
  elif command -v yum >/dev/null 2>&1; then yum install -y "$2"
  elif command -v zypper >/dev/null 2>&1; then zypper --non-interactive install "$2"
  elif command -v apk >/dev/null 2>&1; then apk add --no-cache "$2"
  elif command -v pacman >/dev/null 2>&1; then pacman -Sy --noconfirm "$2"
  else return 1; fi
}

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# ---- 1. get the binary ------------------------------------------------------------------
if [[ -z "$BINARY" ]]; then
  command -v curl >/dev/null 2>&1 || pkg_install curl curl || { echo "curl is required to download the agent." >&2; exit 1; }
  CURL=(curl --silent --show-error --fail --location --connect-timeout 10 --max-time 180)
  ((INSECURE)) && CURL+=(--insecure)
  if [[ "$SERVER" == http://* || "$SERVER" == https://* ]]; then CANDIDATES=("${SERVER%/}"); else CANDIDATES=("https://${SERVER}"); fi
  # With --pin the server certificate may be self-signed: check its SHA-256 fingerprint against the
  # pin first, then talk to it without CA validation (the pin replaces it).
  pin_matches() { # pin_matches https://host[:port]
    command -v openssl >/dev/null 2>&1 || return 1
    local hp="${1#https://}"; hp="${hp%%/*}"
    [[ "$hp" == *:* ]] || hp="${hp}:443"
    local want got
    want="$(tr -d ':[:space:]' <<<"${PIN#[sS][hH][aA]256:}" | tr 'A-F' 'a-f')"
    got="$(openssl s_client -connect "$hp" -servername "${hp%%:*}" </dev/null 2>/dev/null | openssl x509 -outform DER 2>/dev/null | sha256sum | awk '{print $1}')"
    [[ -n "$want" && "$want" == "$got" ]]
  }
  BASE=""
  for c in "${CANDIDATES[@]}"; do
    CURL_TRY=("${CURL[@]}")
    if [[ -n "$PIN" && "$c" == https://* ]]; then
      if pin_matches "$c"; then CURL_TRY+=(--insecure); else echo "Certificate of ${c} does not match --pin (or openssl is missing); trying normal verification." >&2; fi
    fi
    if "${CURL_TRY[@]}" --output "$TMP/SHA256SUMS" "${c}/api/agent/download/SHA256SUMS" 2>/dev/null; then BASE="$c"; CURL=("${CURL_TRY[@]}"); break; fi
  done
  [[ -n "$BASE" ]] || { echo "Cannot download the agent from ${SERVER}. Check the address, or use --binary, or --pin for a self-signed certificate. For a server without HTTPS (not safe on untrusted networks), pass --server http://HOST explicitly." >&2; exit 1; }
  [[ "$BASE" == http://* ]] && echo "WARNING: downloading over plain HTTP; the checksum comes from the same server, so it does not protect against tampering on the network."
  "${CURL[@]}" --output "$TMP/beacon-agent" "${BASE}/api/agent/download/beacon-agent-linux-${ARCH}"
  EXPECTED="$(awk -v f="beacon-agent-linux-${ARCH}" '$2==f {print $1}' "$TMP/SHA256SUMS")"
  ACTUAL="$(sha256sum "$TMP/beacon-agent" | awk '{print $1}')"
  [[ -n "$EXPECTED" && "$EXPECTED" == "$ACTUAL" ]] || { echo "Checksum mismatch for the downloaded agent; refusing to install it." >&2; exit 1; }
  BINARY="$TMP/beacon-agent"
  [[ "$SERVER" == http://* || "$SERVER" == https://* ]] || SERVER="$BASE"
else
  [[ -f "$BINARY" ]] || { echo "Binary not found: $BINARY" >&2; exit 1; }
fi
chmod 0755 "$BINARY"
"$BINARY" version >/dev/null || { echo "The agent binary does not run on this machine." >&2; exit 1; }

# ---- 2. stop an existing agent (upgrade, or the old script-based agent) -------------------
if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]; then
  systemctl stop "$SERVICE_NAME" 2>/dev/null || true
elif [[ -x "$INIT_SCRIPT" ]]; then
  "$INIT_SCRIPT" stop 2>/dev/null || true
fi

# ---- 3. auditd ---------------------------------------------------------------------------
if ((AUDIT)) && ! command -v auditctl >/dev/null 2>&1; then
  echo "Installing auditd (records which program each user ran and who changed sensitive files)..."
  pkg_install auditd audit || echo "WARNING: could not install auditd. Install it later and run: beacon-agent setup" >&2
  if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]; then systemctl enable --now auditd 2>/dev/null || true; fi
fi

# ---- 4. install and register -----------------------------------------------------------------
install -d -m 0755 "$AGENT_DIR"
install -d -m 0700 "$DATA_DIR"
install -m 0755 "$BINARY" "${AGENT_BIN}.new"
mv -f "${AGENT_BIN}.new" "$AGENT_BIN"
rm -f "${AGENT_DIR}/beacon-agent.sh"
ln -sf "$AGENT_BIN" /usr/local/bin/beacon-agent

SETUP=("$AGENT_BIN" setup --server "$SERVER")
[[ -n "$PIN" ]] && SETUP+=(--pin "$PIN")
((AUDIT)) || SETUP+=(--audit=false)
if ((PREREGISTERED)); then
  umask 077
  printf '%s' "$AGENT_TOKEN" > "$TMP/token"
  SETUP+=(--device-id "$DEVICE_ID" --token-file "$TMP/token")
elif [[ -r "$LEGACY_CONF" && ! -f "$DATA_DIR/agent.json" ]]; then
  # Upgrading from the old script agent: keep its identity so the device record continues.
  # shellcheck source=/dev/null
  ( . "$LEGACY_CONF"
    if [[ -n "${DEVICE_ID:-}" && -n "${AGENT_TOKEN:-}" ]]; then
      umask 077; printf '%s' "$AGENT_TOKEN" > "$TMP/token"; echo "$DEVICE_ID" > "$TMP/device"
    fi ) || true
  if [[ -s "$TMP/token" ]]; then
    SETUP+=(--device-id "$(<"$TMP/device")" --token-file "$TMP/token")
    echo "Keeping the identity of the existing Beacon device $(<"$TMP/device")."
  fi
fi
"${SETUP[@]}"

# ---- 5. replace the old forwarding -----------------------------------------------------------
if ((KEEP_SYSLOG == 0)) && [[ -f /etc/rsyslog.d/60-beacon.conf ]]; then
  echo "Removing the old rsyslog forwarding to Beacon (the agent now sends these logs itself; keeping both would duplicate every event)."
  rm -f /etc/rsyslog.d/60-beacon.conf
  if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]; then systemctl restart rsyslog 2>/dev/null || true
  else service rsyslog restart 2>/dev/null || true; fi
fi
rm -f "$LEGACY_CONF"

# ---- 6. the service --------------------------------------------------------------------------
if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]; then
  cat > "/etc/systemd/system/${SERVICE_NAME}.service" <<EOF
[Unit]
Description=Beacon Agent
Wants=network-online.target
After=network-online.target auditd.service

[Service]
Type=simple
ExecStart=${AGENT_BIN} run
Restart=always
RestartSec=10
LimitNOFILE=65536
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full
ProtectHome=read-only
ProtectKernelModules=true
ProtectControlGroups=true
ReadWritePaths=${DATA_DIR} /etc/audit

[Install]
WantedBy=multi-user.target
EOF
  systemctl daemon-reload
  systemctl enable "$SERVICE_NAME" >/dev/null 2>&1
  systemctl restart "$SERVICE_NAME"
  echo "Beacon Agent installed with systemd. Check: systemctl status $SERVICE_NAME   or   beacon-agent diagnose"
elif command -v rc-service >/dev/null 2>&1 && command -v rc-update >/dev/null 2>&1; then
  cat > "$INIT_SCRIPT" <<EOF
#!/sbin/openrc-run
name="Beacon Agent"
command="${AGENT_BIN}"
command_args="run"
command_background="yes"
pidfile="/run/beacon-agent.pid"
output_log="/var/log/beacon-agent.log"
error_log="/var/log/beacon-agent.log"
depend() {
  need net
}
EOF
  chmod 0755 "$INIT_SCRIPT"
  rc-update add "$SERVICE_NAME" default
  rc-service "$SERVICE_NAME" restart || rc-service "$SERVICE_NAME" start
  echo "Beacon Agent installed with OpenRC. Check: rc-service $SERVICE_NAME status"
elif [[ -d /etc/init.d ]] && { command -v service >/dev/null 2>&1 || command -v chkconfig >/dev/null 2>&1; }; then
  cat > "$INIT_SCRIPT" <<EOF
#!/bin/sh
# chkconfig: 345 90 10
# description: Beacon Agent
AGENT="${AGENT_BIN}"
PIDFILE="/var/run/beacon-agent.pid"
LOGFILE="/var/log/beacon-agent.log"
running() {
  [ -s "\$PIDFILE" ] || return 1
  PID="\$(cat "\$PIDFILE" 2>/dev/null)"
  [ -n "\$PID" ] && kill -0 "\$PID" 2>/dev/null
}
start_agent() {
  if running; then echo "Beacon Agent already running."; return 0; fi
  rm -f "\$PIDFILE"
  nohup "\$AGENT" run >> "\$LOGFILE" 2>&1 &
  echo \$! > "\$PIDFILE"
  sleep 1
  running || { rm -f "\$PIDFILE"; echo "Agent failed to start; inspect \$LOGFILE." >&2; return 1; }
  echo "Beacon Agent started."
}
stop_agent() {
  if ! running; then rm -f "\$PIDFILE"; echo "Beacon Agent is stopped."; return 0; fi
  PID="\$(cat "\$PIDFILE")"; kill "\$PID" 2>/dev/null || true
  COUNT=0
  while kill -0 "\$PID" 2>/dev/null && [ "\$COUNT" -lt 10 ]; do sleep 1; COUNT=\$((COUNT + 1)); done
  if kill -0 "\$PID" 2>/dev/null; then kill -9 "\$PID" 2>/dev/null || true; fi
  rm -f "\$PIDFILE"; echo "Beacon Agent stopped."
}
case "\$1" in
  start) start_agent ;;
  stop) stop_agent ;;
  restart) stop_agent; start_agent ;;
  status) running && echo "Beacon Agent is running." || { echo "Beacon Agent is stopped."; exit 3; } ;;
  *) echo "Usage: \$0 {start|stop|restart|status}"; exit 2 ;;
esac
EOF
  chmod 0755 "$INIT_SCRIPT"
  command -v chkconfig >/dev/null 2>&1 && { chkconfig --add "$SERVICE_NAME" 2>/dev/null || true; chkconfig "$SERVICE_NAME" on; }
  "$INIT_SCRIPT" restart
  echo "Beacon Agent installed with SysVinit. Check: $INIT_SCRIPT status"
else
  echo "Unsupported init system. Start the agent manually with: ${AGENT_BIN} run" >&2
  exit 1
fi
echo "Done. A new computer waits for approval in Beacon (Devices page)."
