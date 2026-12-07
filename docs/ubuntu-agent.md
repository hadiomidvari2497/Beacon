# Beacon Linux Agent

The lightweight Linux Agent sends authenticated heartbeats to Beacon. It is
independent of Syslog: heartbeat controls Agent availability, while the host's
Syslog service is responsible for log ingestion.

## Compatibility

- Ubuntu releases using systemd.
- CentOS and CentOS Stream releases using systemd or SysVinit.
- RHEL-family compatible distributions (RHEL, Rocky Linux, AlmaLinux and
  Oracle Linux) when they provide Bash, curl, and a supported init system.
- Distribution detection uses /etc/os-release, with a legacy CentOS release-file
  fallback. No specific distribution version is pinned.
- If curl is missing, the installer uses APT, DNF, or YUM to install curl and
  CA certificates.
- No compiled binary is required. Very old releases may be limited by their
  Bash/curl/TLS versions, package repository availability, or ability to
  negotiate modern HTTPS.

The installer uses systemd when running and falls back to SysVinit otherwise.
Containers without a host service manager are not supported.

## 1. Register the server

In Beacon, add a device with:
- Platform: linux (or ubuntu if entered manually)
- Availability: Agent heartbeat
- The server's reachable management IP address
- Optionally enable a Syslog source if the server should also send logs

Copy the numeric device ID and Agent Token shown by Beacon. The token is shown
only once. Do not put it in tickets, shared shell history, or source control.

## 2. Install

Copy the agent/linux directory to the Linux server, then run:

\`\`\`bash
sudo bash ./install.sh --url https://BEACON_HOST --device-id DEVICE_ID --token DEVICE_TOKEN
\`\`\`

Replace the placeholders with the actual Beacon URL, device ID, and token.
Use HTTPS in production. Credentials are stored in /etc/beacon-agent.conf,
root-owned and readable by the dedicated beacon-agent group.

## 3. Verify

On systemd systems:

\`\`\`bash
systemctl status beacon-agent
journalctl -u beacon-agent -n 50 --no-pager
\`\`\`

On SysVinit systems:

\`\`\`bash
/etc/init.d/beacon-agent status
tail -n 50 /var/log/beacon-agent.log
\`\`\`

The Agent sends a heartbeat every 60 seconds and retries failed requests after
15 seconds. Beacon should show the device online after the first successful
heartbeat.

## 4. Configure Syslog forwarding on CentOS

The Agent sends heartbeats only. To forward system and authentication logs,
install and configure rsyslog separately. Replace BEACON_SERVER_IP with the
Beacon server's reachable IP address:

```bash
yum install -y rsyslog
cat > /etc/rsyslog.d/60-beacon.conf <<'EOF'
*.info @BEACON_SERVER_IP:514
EOF
rsyslogd -N1
```

On systemd releases:

```bash
systemctl enable rsyslog
systemctl restart rsyslog
```

On legacy SysVinit releases:

```bash
chkconfig rsyslog on
service rsyslog restart
```

This forwards Info and more severe messages over UDP. Keep local logging enabled.
Make sure outbound UDP/514 is allowed and register the host's actual source IP
as a Syslog source in Beacon.

## 5. Remove

From the directory containing the scripts:

\`\`\`bash
sudo bash ./uninstall.sh
\`\`\`

Uninstalling the Agent does not delete the device or its events from Beacon.
Rotate the device token in Beacon if the old token may have been exposed.

## Security notes

- Use HTTPS; HTTP is intended only for isolated lab environments.
- Keep /etc/beacon-agent.conf root-owned with mode 0640 and group beacon-agent.
- The Agent needs no inbound firewall ports.
- A successful heartbeat proves API connectivity, not application health.
- The Agent sends heartbeats only. Configure rsyslog separately to forward
  system and authentication logs to Beacon over UDP/TCP 514.
