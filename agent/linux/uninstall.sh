#!/usr/bin/env bash
# Removes the Beacon Agent. Pass --keep-data to keep its configuration and offline queue.
set -Eeuo pipefail
[[ $EUID -eq 0 ]] || { echo "Run as root." >&2; exit 1; }
KEEP=()
[[ "${1:-}" == "--keep-data" ]] && KEEP=(--keep-data)
if [[ -x /opt/beacon-agent/beacon-agent ]]; then
  /opt/beacon-agent/beacon-agent uninstall "${KEEP[@]}" || true   # removes the audit rules it installed
fi
if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]; then
  systemctl disable --now beacon-agent 2>/dev/null || true
  rm -f /etc/systemd/system/beacon-agent.service
  systemctl daemon-reload
else
  if [[ -x /etc/init.d/beacon-agent ]]; then
    /etc/init.d/beacon-agent stop 2>/dev/null || true
    command -v chkconfig >/dev/null 2>&1 && chkconfig --del beacon-agent 2>/dev/null || true
  fi
  rm -f /etc/init.d/beacon-agent /var/run/beacon-agent.pid
fi
rm -f /etc/beacon-agent.conf /usr/local/bin/beacon-agent
rm -rf /opt/beacon-agent
[[ ${#KEEP[@]} -eq 0 ]] && rm -rf /var/lib/beacon-agent
echo "Beacon Agent removed. The device record in Beacon was not deleted."
