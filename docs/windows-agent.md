# Beacon Windows Agent

The Windows agent is a visible, administrator-installed endpoint event forwarder for Windows 10/11 and Windows Server. It reads Windows Event Log channels and forwards structured RFC 5424 syslog messages to the Beacon receiver over UDP/514 (or a configured UDP port).

## Included event channels

- Security
- System
- Application
- Microsoft-Windows-PowerShell/Operational
- Microsoft-Windows-Sysmon/Operational (when Sysmon is installed and its channel is enabled)

The agent stores a per-channel EventRecordID checkpoint under %ProgramData%\Beacon\checkpoints.json. On first run it starts at the newest record in each channel to avoid uploading the machine's entire historical event log. Subsequent runs resume from the saved checkpoint. The agent does not collect keystrokes, screenshots, clipboard contents, or file contents. Common password/token-like values in event text are redacted before forwarding.

## Install

1. Create the Windows device in Beacon and ensure its source IP is mapped to that device.
2. Allow outbound UDP from the Windows host to the Beacon server on port 514.
3. Download install-windows.ps1 and beacon-agent.ps1 into the same directory.
4. Open PowerShell as Administrator and run:

~~~powershell
Set-ExecutionPolicy -Scope Process Bypass
.\install-windows.ps1 -BeaconUrl "https://BEACON_HOST"
~~~

The installer creates a visible Task Scheduler task named Beacon Windows Agent, running as LocalSystem at startup with restart-on-failure settings. The agent and its configuration are stored in %ProgramData%\Beacon.

## File and folder auditing

Windows does not emit a complete file-operation audit stream merely because the agent is installed. To collect file create/write/delete/access events:

1. Enable the Audit File System subcategory in Advanced Audit Policy (success and failure as required).
2. Add auditing entries (SACLs) to only the folders you are authorized to monitor.
3. Include the relevant principals and actions, such as create, write, delete, and read.
4. Confirm events such as Security Event IDs 4663 and 4660 appear in the Security log.

Avoid applying broad auditing to every volume by default: it can generate very high event volume and collect sensitive metadata. Configure targeted folders based on an approved monitoring policy. File copy is inferred from correlated read/create/write events; Windows does not provide a universal single copy event.

For richer process and file telemetry, install and configure Microsoft Sysmon under your organization's endpoint policy. When its Operational channel is enabled, this agent will also forward its events.

## Verify and uninstall

Check the task in Task Scheduler and inspect %ProgramData%\Beacon\agent.log. Confirm that the Windows host's source IP is associated with its device in Beacon and that the receiver can be reached.

Run uninstall-windows.ps1 from an elevated PowerShell window to stop and remove the task and agent files. Uninstalling the agent does not change Windows Audit Policy or remove folder SACLs configured separately.

## Transport and limitations

This initial version uses UDP syslog and relies on Beacon's existing source-IP-to-device mapping. UDP is not encrypted or authenticated; use it only on a trusted network or VPN. A future authenticated HTTPS ingestion endpoint is preferable for hosts outside a trusted network. Event log access is subject to Windows permissions and the channels enabled on the host. Event payloads are size-limited to fit Beacon's syslog parser.
