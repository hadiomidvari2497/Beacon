// Package config loads and stores the agent configuration.
package config

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
)

// Config is persisted as JSON in the data directory. The agent token is stored protected
// (Windows DPAPI, machine scope) by the caller before it reaches this struct.
type Config struct {
	ServerURL      string   `json:"server_url"`
	TLSPinSHA256   string   `json:"tls_pin_sha256,omitempty"`
	DeviceID       int64    `json:"device_id,omitempty"`
	DeviceUUID     string   `json:"device_uuid,omitempty"`
	TokenProtected string   `json:"token_protected,omitempty"`
	MachineID      string   `json:"machine_id,omitempty"`
	WatchPaths     []string `json:"watch_paths,omitempty"`
	ExcludeGlobs   []string `json:"exclude_globs,omitempty"`
	Channels       []string `json:"channels,omitempty"`
	FileMonitor    *bool    `json:"file_monitor,omitempty"`
	ProcessMonitor *bool    `json:"process_monitor,omitempty"`
	ProcessAudit   bool     `json:"process_audit,omitempty"` // Windows logs process creation (event 4688), so the polling fallback is off
	AuditEnforce   bool     `json:"audit_enforce,omitempty"` // keep the Windows audit policy switched on and report when it was changed
	AuditFolders   bool     `json:"audit_folders,omitempty"` // keep folder audit rules (SACLs) applied to watched folders
	NetworkMonitor *bool    `json:"network_monitor,omitempty"`
	DriveMonitor   *bool    `json:"drive_monitor,omitempty"`
}

// On returns whether an optional feature flag is enabled (default: on).
func On(flag *bool) bool { return flag == nil || *flag }

// DefaultChannels are the Windows Event Log channels forwarded when none are configured.
// Channels that do not exist on a machine are skipped.
var DefaultChannels = []string{
	"Security",
	"System",
	"Application",
	"Microsoft-Windows-PowerShell/Operational",
	"Microsoft-Windows-Sysmon/Operational",
	"Microsoft-Windows-TaskScheduler/Operational",
	"Microsoft-Windows-Windows Defender/Operational",
	"Microsoft-Windows-TerminalServices-LocalSessionManager/Operational",
	"Microsoft-Windows-TerminalServices-RemoteConnectionManager/Operational",
	"Microsoft-Windows-RemoteDesktopServices-RdpCoreTS/Operational",
	"Microsoft-Windows-WMI-Activity/Operational",
	"Microsoft-Windows-Windows Firewall With Advanced Security/Firewall",
	"Microsoft-Windows-DriverFrameworks-UserMode/Operational",
	"Microsoft-Windows-Bits-Client/Operational",
	"Microsoft-Windows-SMBServer/Security",
	"Microsoft-Windows-WinRM/Operational",
	"OpenSSH/Operational",
	"Microsoft-Windows-TerminalServices-RDPClient/Operational",
	"Microsoft-Windows-DNS-Client/Operational",
	"Microsoft-Windows-NetworkProfile/Operational",
	"Microsoft-Windows-WLAN-AutoConfig/Operational",
}

// DefaultExcludes are noisy, uninteresting paths (matched against the full path, case-insensitive).
var DefaultExcludes = []string{
	`*\~$*`, `*.tmp`, `*\thumbs.db`, `*\desktop.ini`, `*\appdata\local\temp\*`,
	`*\appdata\local\microsoft\windows\*`, `*\appdata\local\google\chrome\user data\*`,
	`*\appdata\local\microsoft\edge\user data\*`, `*\appdata\roaming\mozilla\*`,
	`*\$recycle.bin\*`, `*\windows\temp\*`, `*\programdata\beacon\*`,
}

func (c *Config) EffectiveChannels() []string {
	if len(c.Channels) > 0 {
		return c.Channels
	}
	return DefaultChannels
}

func (c *Config) EffectiveExcludes() []string {
	return append(append([]string{}, DefaultExcludes...), c.ExcludeGlobs...)
}

// Load reads the configuration file.
func Load(path string) (*Config, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	var c Config
	if err := json.Unmarshal(raw, &c); err != nil {
		return nil, err
	}
	if c.ServerURL == "" {
		return nil, errors.New("config: server_url is empty")
	}
	return &c, nil
}

// Save writes the configuration atomically.
func (c *Config) Save(path string) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	raw, err := json.MarshalIndent(c, "", "  ")
	if err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, raw, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

// DefaultLinuxWatchPaths are the folders watched on Linux when none are configured: home
// directories, system configuration and common web and service roots. Missing ones are skipped.
var DefaultLinuxWatchPaths = []string{"/home", "/root", "/etc", "/srv", "/var/www", "/opt"}

// DefaultLinuxExcludes are noisy paths on Linux (case-insensitive globs, * matches anything).
var DefaultLinuxExcludes = []string{
	"*.swp", "*.swx", "*~", "*.tmp", "*/.cache/*", "*/.mozilla/*", "*/.config/google-chrome/*",
	"*/.config/chromium/*", "*/.local/share/trash/*", "*/node_modules/*", "*/.git/*",
	"/var/lib/beacon-agent/*", "/opt/beacon-agent/*", "/etc/mtab", "/etc/resolv.conf",
	"/etc/.pwd.lock", "*/.xsession-errors*", "*/.viminfo", "*/.bash_history", "*/.lesshst",
}

// EffectiveLinuxWatchPaths returns the configured watch paths or the Linux defaults.
func (c *Config) EffectiveLinuxWatchPaths() []string {
	if len(c.WatchPaths) > 0 {
		return c.WatchPaths
	}
	return DefaultLinuxWatchPaths
}

// EffectiveLinuxExcludes returns the Linux defaults plus the configured exclusions.
func (c *Config) EffectiveLinuxExcludes() []string {
	return append(append([]string{}, DefaultLinuxExcludes...), c.ExcludeGlobs...)
}
