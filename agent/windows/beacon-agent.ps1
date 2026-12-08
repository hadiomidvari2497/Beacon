[CmdletBinding()]
param([string] $ConfigPath = "$env:ProgramData\Beacon\agent.json")

$ErrorActionPreference = 'Stop'
$script:StatePath = Join-Path (Split-Path -Parent $ConfigPath) 'checkpoints.json'
$script:MaxMessageBytes = 7000
$script:PollSeconds = 3
$script:Channels = @('Security','System','Application','Microsoft-Windows-PowerShell/Operational','Microsoft-Windows-Sysmon/Operational')
$script:UnavailableChannels = @{}

function Write-AgentStatus {
    param([string] $Message)
    try { Add-Content -LiteralPath (Join-Path (Split-Path -Parent $ConfigPath) 'agent.log') -Value ("{0} {1}" -f (Get-Date -Format o), $Message) -Encoding UTF8 } catch {}
}
function Read-Checkpoints {
    $state = @{}
    if (Test-Path -LiteralPath $script:StatePath) {
        try {
            $parsed = Get-Content -LiteralPath $script:StatePath -Raw | ConvertFrom-Json
            if ($parsed) { foreach ($property in $parsed.PSObject.Properties) { $state[$property.Name] = [long] $property.Value } }
        } catch { Write-AgentStatus 'Checkpoint file unreadable; starting fresh.' }
    }
    return $state
}
function Save-Checkpoints {
    param([hashtable] $State)
    $temporary = "$script:StatePath.tmp"
    $State | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $temporary -Encoding UTF8
    Move-Item -LiteralPath $temporary -Destination $script:StatePath -Force
}
function Protect-Text {
    param([string] $Text)
    if ([string]::IsNullOrEmpty($Text)) { return '' }
    $value = $Text -replace '(?i)\b(password|passwd|token|secret|api[_-]?key)\b(\s*[:=]\s*)([^\s,;]+)', '$1$2[REDACTED]'
    if ($value.Length -gt 2500) { $value = $value.Substring(0, 2500) + '[truncated]' }
    return $value
}
function Get-EventDetails {
    param([System.Diagnostics.Eventing.Reader.EventRecord] $Event)
    $xml = [xml] $Event.ToXml()
    $system = $xml.Event.System
    $eventData = @()
    if ($xml.Event.EventData -and $xml.Event.EventData.Data) {
        foreach ($item in @($xml.Event.EventData.Data)) {
            $name = [string] $item.Name
            $value = Protect-Text ([string] $item.'#text')
            if ($name -match '(?i)password|passwd|token|secret|credential') { $value = '[REDACTED]' }
            if ($value.Length -gt 512) { $value = $value.Substring(0, 512) + '[truncated]' }
            $eventData += [ordered] @{ name = $name; value = $value }
        }
    }
    $message = ''
    try { $message = Protect-Text $Event.FormatDescription() } catch {}
    return [ordered] @{
        provider = [string] $system.Provider.Name
        channel = [string] $system.Channel
        event_id = [int] $system.EventID
        record_id = [long] $system.EventRecordID
        level = if ($system.Level) { [int] $system.Level } else { $null }
        task = if ($system.Task) { [int] $system.Task } else { $null }
        opcode = if ($system.Opcode) { [int] $system.Opcode } else { $null }
        time_created = $Event.TimeCreated.ToUniversalTime().ToString('o')
        computer = [string] $system.Computer
        user_sid = if ($system.Security) { [string] $system.Security.UserID } else { $null }
        process_id = if ($system.Execution) { [string] $system.Execution.ProcessID } else { $null }
        activity_id = if ($system.Correlation) { [string] $system.Correlation.ActivityID } else { $null }
        event_data = $eventData
        message = $message
    }
}
function Send-SyslogEvent {
    param($Event, [System.Net.Sockets.UdpClient] $Client, [string] $TargetHost, [int] $TargetPort)
    $details = Get-EventDetails $Event
    $json = $details | ConvertTo-Json -Depth 8 -Compress
    if ($json.Length -gt 6000) {
        $details.message = '[omitted: event payload exceeded transport limit]'
        $details.event_data = @()
        $json = $details | ConvertTo-Json -Depth 5 -Compress
    }
    $hostname = ([string] $env:COMPUTERNAME) -replace '[^A-Za-z0-9._-]', '-'
    $timestamp = $Event.TimeCreated.ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ss.fffZ')
    $message = "<134>1 $timestamp $hostname BeaconWindows $($Event.Id) - - $json"
    $bytes = [System.Text.Encoding]::UTF8.GetBytes($message)
    if ($bytes.Length -gt $script:MaxMessageBytes) {
        $details.message = '[omitted: event payload exceeded transport limit]'
        $details.event_data = @()
        $json = $details | ConvertTo-Json -Depth 5 -Compress
        $message = "<134>1 $timestamp $hostname BeaconWindows $($Event.Id) - - $json"
        $bytes = [System.Text.Encoding]::UTF8.GetBytes($message)
    }
    if ($bytes.Length -gt $script:MaxMessageBytes) { throw "Event $($Event.Id) exceeded the syslog message limit after trimming." }
    [void] $Client.Send($bytes, $bytes.Length, $TargetHost, $TargetPort)
}

if (-not (Test-Path -LiteralPath $ConfigPath)) { throw "Beacon configuration not found: $ConfigPath" }
$config = Get-Content -LiteralPath $ConfigPath -Raw | ConvertFrom-Json
$uri = [Uri] $config.BeaconUrl
$targetHost = $uri.Host
$targetPort = if ($config.SyslogPort) { [int] $config.SyslogPort } else { 514 }
if (-not $targetHost) { throw 'BeaconUrl must contain a valid hostname or IP address.' }

$state = Read-Checkpoints
$client = New-Object System.Net.Sockets.UdpClient
$client.Client.SendTimeout = 5000
Write-AgentStatus ("Started; forwarding Windows Event Log to {0}:{1} over UDP." -f $targetHost, $targetPort)

try {
    while ($true) {
        foreach ($channel in $script:Channels) {
            try {
                $latest = Get-WinEvent -LogName $channel -MaxEvents 1 -ErrorAction Stop
                $latestId = [long] $latest.RecordId
                if (-not $state.ContainsKey($channel)) {
                    $state[$channel] = $latestId
                    Save-Checkpoints $state
                    continue
                }
                $lastId = [long] $state[$channel]
                if ($latestId -lt $lastId) {
                    Write-AgentStatus "Event log $channel appears to have been cleared or reset."
                    $lastId = 0
                }
                if ($latestId -le $lastId) { continue }
                $xpath = "*[System[EventRecordID > $lastId]]"
                $events = @(Get-WinEvent -LogName $channel -FilterXPath $xpath -MaxEvents 500 -ErrorAction Stop | Sort-Object RecordId)
                foreach ($event in $events) {
                    Send-SyslogEvent -Event $event -Client $client -TargetHost $targetHost -TargetPort $targetPort
                    $state[$channel] = [long] $event.RecordId
                }
                if ($events.Count -gt 0) { Save-Checkpoints $state }
            } catch {
                if ($_.Exception.Message -notmatch 'No events were found' -and -not $script:UnavailableChannels.ContainsKey($channel)) {
                    $script:UnavailableChannels[$channel] = $true
                    Write-AgentStatus ("Channel {0} is unavailable or inaccessible: {1}" -f $channel, $_.Exception.Message)
                }
            }
        }
        Start-Sleep -Seconds $script:PollSeconds
    }
} finally {
    $client.Dispose()
    Write-AgentStatus 'Stopped.'
}
