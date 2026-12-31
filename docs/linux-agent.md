# Beacon Linux Agent

A single static binary (`beacon-agent`, x86_64 and ARM64) that runs as a service named `beacon-agent`
on systemd, OpenRC and SysVinit systems. It shares its core with the Windows agent: an offline queue
on disk, at-least-once delivery over HTTPS, self-registration with admin approval, health reports
and detection of periods when it was not running.

## Install

On the server, as root:

```bash
curl -fsSL https://BEACON_HOST/api/agent/download/install.sh | sudo bash -s -- --server BEACON_HOST
```

The installer downloads the binary for the CPU, **verifies its SHA-256** against the list the server
publishes, installs `auditd` if needed, registers the computer and starts the service. The computer then
waits in **Devices → Waiting for approval**; nothing it sends is stored until you approve it.

A bare `--server HOST` uses HTTPS only. For a server without HTTPS you must pass `--server http://HOST`;
the download and the agent traffic are then unprotected.

Options: `--pin SHA256` trust a self-signed certificate, `--insecure` skip certificate checks for the
download only, `--no-audit` do not install auditd, `--binary FILE` use a binary you already have,
`--keep-syslog` keep the old rsyslog forwarding.

A device created by hand in the panel (or the "install over SSH" button) still works:
`install.sh --url https://BEACON_HOST --device-id ID --token-file FILE`.

**Install over SSH (Devices → Install agent automatically):** the panel copies `install.sh` and a one-time token to
the server and runs it with `--device-id`/`--token-file`. The server must be able to reach Beacon at `APP_URL`.
If Beacon uses a self-signed certificate, set `BEACON_AGENT_TLS_PIN` (SHA-256 fingerprint of the certificate) in
`.env`; the installer checks the pin before downloading and the agent trusts only that certificate. As a weaker
alternative `BEACON_AGENT_INSECURE_DOWNLOAD=true` skips certificate checks for the download. Passwordless root
or sudo is required on the target, and auditd is installed unless it is already present.

**Upgrading from the old script-based agent:** run the same command. The device keeps its identity, the
old service is replaced, and the old rsyslog forwarding (`/etc/rsyslog.d/60-beacon.conf`) is removed because
the agent now sends those logs itself — keeping both would duplicate every event.

## What it records

| Category | Events |
|---|---|
| `ssh` | Successful and failed SSH sign-ins (user, source IP, method), sign-outs, lock-outs, unknown users |
| `auth` | `sudo` commands (who, as whom, which command), wrong sudo passwords, `su`, console sign-ins and failures |
| `account` | Users and groups created, deleted, modified; password changes; group membership |
| `process` | Every program a logged-in user ran, with arguments and working directory (auditd `execve`) |
| `file` | Create, modify, delete, rename, move and inferred copy under watched folders (inotify); for sensitive files (`/etc/passwd`, `shadow`, `sudoers`, `sshd_config`, cron, root's `.ssh`) auditd also says **who** |
| `network` | New inbound, outbound and listening TCP connections with program, user and peer address |
| `system`, `kernel` | The rest of the system log (systemd journal, or `auth.log`/`secure`/`syslog`/`messages` where there is no journal) |
| `agent` | Start-up, audit repairs, gaps in operation, problems that make events go missing |

Events carry structured fields (`activity`, `peer_ip`, `port`, `actor`), so the **Network activity** page
counts SSH connections and failed sign-ins across all computers, next to Remote Desktop on Windows.

**Not recorded:** keystrokes, screen contents, the clipboard, file contents, or command output.

## How it works

* **Logs** — `journalctl -o json -f`, resuming from a saved cursor so a restart neither repeats nor skips entries
  (first start does not replay history). Without a journal it follows the classic log files and survives rotation.
* **Program execution and file owners** — Beacon installs `/etc/audit/rules.d/beacon.rules` and loads it. Only
  sessions with a login user are recorded (system daemons are skipped to keep the volume sensible). The
  agent re-checks the rules every 10 minutes, repairs them and records a warning if someone removed them.
  Without auditd the agent falls back to polling `/proc` for new programs, which can miss very short ones.
* **Files** — inotify on `/home`, `/root`, `/etc`, `/srv`, `/var/www`, `/opt` (configurable in `agent.json`:
  `watch_paths`, `exclude_globs`). If the system's `fs.inotify.max_user_watches` is too low the agent says so.
* **Network** — `/proc/net/tcp{,6}` once a second, the owner found through `/proc/*/fd`. The first snapshot is
  silent; repeats of the same connection within a minute count once.
* **Health** — every heartbeat carries: log source, audit gaps, file watches, queue size, dropped events. The
  panel flags computers with a problem.

## Diagnose

```bash
sudo beacon-agent diagnose   # log sources, auditd, connection, watch limit, last log lines
sudo beacon-agent status
```

If **who ran what** is missing, `diagnose` shows whether auditd is installed and running and whether Beacon's
rules are loaded. Fix: `sudo bash install.sh --server BEACON_HOST` again.

## Uninstall

```bash
sudo bash uninstall.sh           # or: curl -fsSL https://BEACON_HOST/api/agent/download/uninstall.sh | sudo bash
sudo bash uninstall.sh --keep-data
```

The audit rules the agent added are removed. The device record in Beacon is kept; delete it there to discard its token.

## Build from source

```
agent/linux/build.sh     # needs Go >= 1.24; output: agent/linux/dist/beacon-agent-linux-{amd64,arm64} and SHA256SUMS
```

Dependencies are vendored. Commit the rebuilt binaries so the panel serves them (`SHA256SUMS` must match; a test checks it).

## Notes on security

* The agent runs as root: reading the audit log, other users' processes and `/etc` requires it. The systemd unit
  sets `NoNewPrivileges`, `ProtectSystem=full`, `ProtectHome=read-only` and limits writes to its data folder and `/etc/audit`.
* The agent token is stored in `/var/lib/beacon-agent/agent.json` (mode 0600, directory 0700). Linux has no
  machine-bound key store like Windows DPAPI, so file permissions are the protection.
* The download endpoint is public so the one-line install works; it serves only the agent files, which contain no secrets.

## Privacy and responsibility

This tool records detailed user activity. Install it only on servers you own or administer, tell the people who use them, and follow your local labour and privacy rules.
