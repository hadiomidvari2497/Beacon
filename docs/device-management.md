# Device & Source Management

## Overview

Beacon stores inventory metadata in MySQL. Log payloads are not stored in these tables. Devices represent hosts or appliances; sources represent the individual streams/configurations collected from each device.

## Device lifecycle

- Register a device with `POST /api/devices` using an administrator or operator API token.
- The response includes a random `agent_token` exactly once. Store it in the target host's secret store.
- Only the SHA-256 hash of the agent token is persisted. The token can be rotated with `POST /api/devices/{device}/token/rotate`; rotation immediately invalidates the old token.
- A device can be disabled with `PATCH /api/devices/{device}` and `{"disabled":true}`. Re-enable with `{"disabled":false}`.
- Devices use an explicit availability method: `agent` (default) or `icmp`.
- Agent devices are online while an authenticated heartbeat has arrived within five minutes.
- ICMP devices are probed once per minute by `beacon:devices-probe`. A successful probe within two minutes means online; failed or stale probes mean offline. A device is pending until its first probe.
- Syslog activity updates `last_seen_at` for event recency, but does not determine the online status of ICMP-monitored devices.
- Existing devices with an active Syslog source and no recorded Agent version are automatically switched to ICMP monitoring by the migration.

## Heartbeat

Agents call `POST /api/devices/{device}/heartbeat` every 60 seconds with the `X-Beacon-Agent-Token` header. The API updates last-seen time, observed IP address and optional agent version. A disabled device or invalid token receives HTTP 401.

For network appliances and other devices without an Agent, register them with `availability_method: icmp` and an IP address. The server must have the system `ping` utility installed and network access to the target. ICMP reachability is an availability signal, not proof that the Syslog collector or application is healthy.

Example:

```bash
curl -X POST http://localhost:8080/api/devices/1/heartbeat \
  -H 'X-Beacon-Agent-Token: YOUR_DEVICE_TOKEN' \
  -H 'Content-Type: application/json' \
  -d '{"agent_version":"1.0.0"}'
```

## Sources

Sources belong to a device and are managed through nested endpoints. Supported initial types are `syslog`, `windows_event`, `linux_journald`, `file`, `api`, and `webhook`. Source config is structured JSON metadata; it must not contain plaintext passwords, private keys or other long-lived secrets.

- `GET /api/devices/{device}/sources`
- `POST /api/devices/{device}/sources`
- `PATCH /api/devices/{device}/sources/{source}`
- `DELETE /api/devices/{device}/sources/{source}`

Source status is `active` or `paused`. These APIs manage inventory/configuration only; actual Syslog, Windows Event Log, file tailing and event ingestion receivers are subsequent milestones.

## Access control

Device and source management requires a valid API token and either the `admin` or `operator` role. Device heartbeat uses the device-specific token instead of a human API token.
