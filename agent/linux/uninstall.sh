#!/usr/bin/env bash
set -Eeuo pipefail
if [[ $EUID -ne 0 ]]; then
  echo "Run with sudo or as root." >&2
  exit 1
fi
systemctl disable --now beacon-agent 2>/dev/null || true
rm -f /etc/systemd/system/beacon-agent.service /etc/beacon-agent.conf
rm -rf /opt/beacon-agent /var/lib/beacon-agent
systemctl daemon-reload
echo "Beacon Agent removed. The device record in Beacon was not deleted."
