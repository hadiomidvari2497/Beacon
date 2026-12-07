# Beacon Agent for Ubuntu

The lightweight Linux Agent sends an authenticated heartbeat to Beacon. It is
independent of the Syslog receiver: heartbeat controls Agent availability,
while Syslog sources remain responsible for log ingestion.

## Compatibility

- Ubuntu releases using systemd are supported; the installer does not pin a
  specific Ubuntu version.
- Requires a running systemd instance, network access to the Beacon API, and
  `curl` (installed automatically through APT if missing).
- Supports Ubuntu architectures supported by the distribution's Bash and curl
  packages; no compiled binary is required.
- The installer checks the OS family and systemd at runtime. It does not claim
  compatibility with non-Ubuntu distributions or Ubuntu environments without
  systemd (for example, some containers).

## 1. Register the server

In Beacon, add a device with:
- Platform: `linux` (or `ubuntu`, if entered manually)
- Availability: `Agent heartbeat`
- The server's reachable management IP address
- Optionally enable a Syslog source if the server should also send logs

Copy the numeric device ID and the Agent Token shown by Beacon. The token is
shown only once. Do not put it in tickets, shell history shared with others,
or source control.

## 2. Install

Copy the `agent/linux` directory to the Ubuntu server, then run:

```bash
sudo bash ./install.sh --url https://BEACON_HOST --device-id DEVICE_ID --token DEVICE_TOKEN
```

For example, replace all three placeholders with the actual Beacon URL, device
ID, and token. Use HTTPS in production. The installer stores credentials in
`/etc/beacon-agent.conf` with permissions restricted to root and the dedicated Agent service account and creates a systemd
service named `beacon-agent`.

## 3. Verify

```bash
systemctl status beacon-agent
journalctl -u beacon-agent -n 50 --no-pager
```

The Agent sends a heartbeat every 60 seconds and retries failed requests after
15 seconds. Beacon should show the device online after the first successful
heartbeat. The API endpoint must be reachable from the monitored server.

## 4. Remove

From the directory containing the scripts:

```bash
sudo bash ./uninstall.sh
```

Uninstalling the Agent does not delete the device or its events from Beacon.
Rotate the device token in Beacon if the old token may have been exposed.

## Security notes

- Use HTTPS; the installer accepts HTTP for isolated lab environments only.
- Keep `/etc/beacon-agent.conf` root-owned and mode 0600.
- The Agent currently needs no inbound firewall ports.
- A successful heartbeat proves the host can reach the Beacon API; it does not
  validate every application or service running on that host.
