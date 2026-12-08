[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][ValidateNotNullOrEmpty()][string] $BeaconUrl,
    [int] $SyslogPort = 514
)
$ErrorActionPreference = 'Stop'
if ($env:OS -ne 'Windows_NT') { throw 'This installer must run on Windows.' }
if (-not ([Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Run this installer from an elevated PowerShell window (Run as Administrator).'
}
$uri = [Uri] $BeaconUrl
if ($uri.Scheme -notin @('http','https')) { throw 'BeaconUrl must start with http:// or https://.' }
if ($SyslogPort -lt 1 -or $SyslogPort -gt 65535) { throw 'SyslogPort must be between 1 and 65535.' }

$root = Join-Path $env:ProgramData 'Beacon'
New-Item -ItemType Directory -Path $root -Force | Out-Null
$agentPath = Join-Path $root 'beacon-agent.ps1'
$configPath = Join-Path $root 'agent.json'
$source = Join-Path $PSScriptRoot 'beacon-agent.ps1'
if (-not (Test-Path -LiteralPath $source)) { throw "Agent script not found beside installer: $source" }
Copy-Item -LiteralPath $source -Destination $agentPath -Force
$config = [ordered] @{ BeaconUrl = $uri.GetLeftPart([UriPartial]::Authority); SyslogPort = $SyslogPort }
$config | ConvertTo-Json | Set-Content -LiteralPath $configPath -Encoding UTF8

$acl = Get-Acl -LiteralPath $root
$acl.SetAccessRuleProtection($true, $false)
$systemSid = [System.Security.Principal.SecurityIdentifier]::new('S-1-5-18')
$adminsSid = [System.Security.Principal.SecurityIdentifier]::new('S-1-5-32-544')
$systemRule = New-Object Security.AccessControl.FileSystemAccessRule($systemSid,'FullControl','ContainerInherit,ObjectInherit','None','Allow')
$adminsRule = New-Object Security.AccessControl.FileSystemAccessRule($adminsSid,'FullControl','ContainerInherit,ObjectInherit','None','Allow')
$acl.SetAccessRule($systemRule)
$acl.SetAccessRule($adminsRule)
Set-Acl -LiteralPath $root -AclObject $acl

$taskName = 'Beacon Windows Agent'
$powerShell = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$arguments = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "{0}" -ConfigPath "{1}"' -f $agentPath, $configPath
$action = New-ScheduledTaskAction -Execute $powerShell -Argument $arguments
$trigger = New-ScheduledTaskTrigger -AtStartup
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1) -ExecutionTimeLimit ([TimeSpan]::Zero) -MultipleInstances IgnoreNew
Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Description 'Beacon endpoint event collector. Visible in Windows Task Scheduler.' -Force | Out-Null
Start-ScheduledTask -TaskName $taskName
Write-Host 'Beacon Windows Agent installed and started.'
Write-Host "Configuration: $configPath"
Write-Host "Task Scheduler: $taskName"
Write-Host ("Syslog destination: {0}:{1}/UDP" -f $uri.Host, $SyslogPort)
Write-Warning 'Map this Windows device source IP to its Beacon device record. File operation events require Windows File System Auditing and audited folder permissions (SACLs).'
