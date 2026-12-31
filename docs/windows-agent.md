# Beacon Agent for Windows

A native Windows service (`Beacon Agent`) that forwards what happens on a computer to your Beacon server over HTTPS. It replaces the old PowerShell agent.

## What it records

| Category (`app` column) | What you see |
| --- | --- |
| `logon` | Sign-ins, sign-outs, **failed** sign-ins, remote desktop sessions, explicit-credential logons |
| `process` | Programs started and stopped, with command line, parent program and user |
| `file` | Files and folders **created, modified, renamed, moved, copied, deleted** in each user's Desktop, Documents, Downloads, Pictures, Videos and Music, and on USB drives; permission changes; who/which program did it (when auditing is on) |
| `usb` | USB, optical and network drives connected or removed; external devices recognized |
| `account` | Users created, enabled, disabled, deleted, locked out; password resets; group membership changes |
| `service`, `task` | Services installed or changed; scheduled tasks created, changed, deleted |
| `powershell` | PowerShell script blocks that were executed |
| `audit`, `system` | Audit policy changes, **security log cleared**, time changes, shutdown/restart, unexpected reboots |
| `defender`, `firewall`, `eventlog`, `application` | Defender detections, firewall rule changes and every other event from the forwarded channels |
| `rdp` | Remote Desktop: authentication, session start, reconnect, disconnect, logoff (TerminalServices log), accepted connections and **wrong user name or password** (RdpCoreTS log, event 140) |
| `network` | TCP connections seen on the computer: inbound, outbound and listening ports, with program, user and peer address (silent first snapshot; repeats within a minute merged) |
| `agent` | The agent's own start-up and health messages |

Every event keeps its full structured details in the **raw** field (visible in the event drawer).

It does **not** record keystrokes, screen contents, the clipboard, webcam/microphone, browsing content or file contents. Values that look like passwords or tokens are masked.

### Network-wide analysis

Events carry structured fields (`activity`, `peer_ip`, `port`, `actor`) that the server stores in indexed columns. The **Network activity** page (`GET /api/analytics/network?hours=24`) uses them to show Remote Desktop connections per source → destination → user, failed sign-ins by user and computer, and the busiest network peers. One Remote Desktop connection raises several events; it is counted once. Install the agent on every machine you want covered: a connection is only visible if the destination (or source, for outbound traffic) runs the agent.

### Agent health

Every heartbeat (once a minute) carries a small health report: how many event log channels are being read, which failed, which audit categories are off, the size of the offline queue and any dropped events. The device list shows a warning icon for computers with a problem, and the device drawer explains it.

With detailed auditing ticked at install time, the agent also **keeps the Windows audit policy on**: every 10 minutes it re-applies it, and if someone had switched it off it records a warning ("audit policy had been changed and Beacon switched it back on"). If the agent was not running (service stopped, crash, power loss) for more than 5 minutes, the next start records the gap, so missing time is visible rather than looking like quiet time.

### How file operations are detected

* A file-system watcher reports create / modify / delete / rename for the watched folders and for every USB drive while it is connected. Modify bursts are merged into one event.
* *Moved* and *copied* are **inferred** (`"confidence": "inferred"` in the event data): a delete followed within 5 s by a same-named file elsewhere is a move; a new file with the same name and size as a recently seen file elsewhere is a probable copy. Windows does not report copies as such.
* With auditing enabled, Windows also records *who* and *which program* deleted or created each file (Security events 4663/4660), and process starts with command lines (4688).

## Installing

1. In Beacon open **Agents** and download `BeaconAgentSetup.exe` (64-bit Windows 10/11 or Server 2016+).
2. Run it as Administrator. The wizard shows what is collected, asks for **the server address only** (for example `beacon.example.com`), checks the connection and installs the service.
   * A bare address is tried over HTTPS first. If the server only answers on plain HTTP (the default of a fresh Beacon install), the wizard asks before continuing, because the token and logs would then travel unencrypted. For the silent installer pass `/SERVER=http://host` explicitly.
   * If the server uses a self-signed certificate the wizard shows its SHA-256 fingerprint and asks whether to trust exactly that certificate.
3. The computer registers itself and shows up in **Devices** as *Awaiting approval*. **Nothing it sends is stored until you approve it** (row menu → *Approve device*). Until then events wait in a local spool (a folder only SYSTEM and Administrators can read) on the computer.

### Silent / many computers

```
BeaconAgentSetup.exe /S /SERVER=beacon.example.com
BeaconAgentSetup.exe /S /SERVER=10.0.0.5 /PIN=<sha256-of-self-signed-cert> /AUDIT=0
```

`/AUDIT=0` skips the audit-policy changes below. Exit codes: 0 ok, 2 missing server, 10 server unreachable, 20 untrusted certificate, 25 server answers only on plain HTTP (silent mode needs an explicit `http://`), 30 enrollment failed, 40 system error, 50 not elevated.

### What the installer changes on the computer

* Installs to `C:\Program Files\Beacon Agent` and creates the auto-start service **Beacon Agent** (restarts itself after a crash).
* Stores config, spool and log in `C:\ProgramData\Beacon` (SYSTEM and Administrators only). The agent token is encrypted with DPAPI (machine scope).
* If *detailed auditing* is ticked: enables advanced audit policy for Process Creation, Logon/Logoff, Account Lockout, Special Logon, File System, File Share, Scheduled-task events, Removable Storage, Plug and Play, User Account and Security Group Management, Audit Policy Change; turns on command-line logging for process creation and PowerShell script-block logging; adds *delete / create / change-permissions* audit rules to the watched user folders. These are local security-policy changes; they are **not** reverted on uninstall, so remove them yourself (or via Group Policy) if you want them gone.

## Server side

* `POST /api/agent/enroll` — self-registration (rate limited, capped by `BEACON_AGENT_MAX_PENDING`; disable with `BEACON_AGENT_ENROLLMENT=false`, in which case create the device manually and use the token).
* `POST /api/devices/{id}/events` — token-authenticated batches (≤ 500 events). Returns `403 pending_approval` until approved.
* Approval: `PATCH /api/devices/{id}` with `{"approved": true}` (admin/operator).

Delivery is at-least-once: events are written to a disk spool (256 MB cap, oldest dropped first and reported) and retried with back-off, so a restart or an outage does not lose them.

## Troubleshooting

* `C:\ProgramData\Beacon\agent.log` — the agent's own log. `beacon-agent.exe status` shows service state and approval state. `beacon-agent.exe run` runs it in a console.
* `beacon-agent.exe diagnose` — service state, approval, whether each Event Log channel can be read, the audit policy, and the last log lines.
* **A failed sign-in does not appear:** Windows only writes event 4625 if *Audit Logon → Failure* is on. The agent warns about this at start-up ("audit policy check" event, category `agent`); re-run the installer with detailed auditing ticked. An "Event log self-check" event lists which channels are active.
* No file events: confirm the user folders exist and are not redirected; add folders with `watch_paths` in `agent.json` and restart the service.
* Missing "who did it": tick detailed auditing, or run the installer again (it is safe to re-run; the device keeps its identity).

## Uninstalling

*Settings → Apps → Beacon Agent → Uninstall.* This stops and deletes the service and removes the agent files, spool and config. Delete the device in Beacon to discard its token and history.

## Building from source

```
agent/windows/build.sh        # needs Go >= 1.24 and NSIS (makensis); output: agent/windows/dist/BeaconAgentSetup.exe
```

The Go source lives in `agent/go` and is shared with the Linux agent (`docs/linux-agent.md`). The version is in `agent/VERSION`.

Since 1.4.0 the Windows agent also reports outbound Remote Desktop, DNS lookups (it switches on the DNS-Client log; browsers using their own DNS-over-HTTPS are not seen), VPN, Wi-Fi, network changes and OpenSSH sign-ins.

```
```

Dependencies are vendored. Commit the rebuilt `dist/BeaconAgentSetup.exe` after changing the agent so the panel serves it; CI also builds it on every push and attaches it as an artifact.

## Privacy and responsibility

This tool records detailed user activity. Install it only on computers you own or administer, tell the people who use them, and follow your local labour and privacy rules.
