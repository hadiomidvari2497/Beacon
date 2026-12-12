//go:build windows

// Package platform holds Windows system integration: secrets, machine identity, audit policy,
// folder auditing, directory permissions and the Windows service itself.
package platform

import (
	"bytes"
	"context"
	"encoding/base64"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/registry"
)

const (
	ServiceName        = "BeaconAgent"
	ServiceDisplayName = "Beacon Agent"
	ServiceDescription = "Collects Windows events, file activity, processes and USB drives and forwards them to your Beacon server."
)

// DataDir is %ProgramData%\Beacon (configuration, spool, bookmarks, log).
func DataDir() string {
	pd := os.Getenv("ProgramData")
	if pd == "" {
		pd = `C:\ProgramData`
	}
	return filepath.Join(pd, "Beacon")
}

// InstallDir is %ProgramFiles%\Beacon Agent.
func InstallDir() string {
	pf := os.Getenv("ProgramFiles")
	if pf == "" {
		pf = `C:\Program Files`
	}
	return filepath.Join(pf, "Beacon Agent")
}

// ---------- secrets (DPAPI, machine scope: only this computer can decrypt) ----------

// Protect encrypts a secret for storage in the configuration file.
func Protect(plain string) (string, error) {
	in := windows.DataBlob{Size: uint32(len(plain)), Data: unsafe.SliceData([]byte(plain))}
	var out windows.DataBlob
	if err := windows.CryptProtectData(&in, nil, nil, 0, nil, windows.CRYPTPROTECT_UI_FORBIDDEN|windows.CRYPTPROTECT_LOCAL_MACHINE, &out); err != nil {
		return "", err
	}
	defer windows.LocalFree(windows.Handle(unsafe.Pointer(out.Data)))
	return base64.StdEncoding.EncodeToString(unsafe.Slice(out.Data, out.Size)), nil
}

// Unprotect reverses Protect.
func Unprotect(encoded string) (string, error) {
	raw, err := base64.StdEncoding.DecodeString(encoded)
	if err != nil || len(raw) == 0 {
		return "", errors.New("stored token is unreadable")
	}
	in := windows.DataBlob{Size: uint32(len(raw)), Data: &raw[0]}
	var out windows.DataBlob
	if err := windows.CryptUnprotectData(&in, nil, nil, 0, nil, windows.CRYPTPROTECT_UI_FORBIDDEN, &out); err != nil {
		return "", err
	}
	defer windows.LocalFree(windows.Handle(unsafe.Pointer(out.Data)))
	return string(unsafe.Slice(out.Data, out.Size)), nil
}

// ---------- identity ----------

// MachineID returns the Windows MachineGuid, a stable per-installation identifier.
func MachineID() (string, error) {
	k, err := registry.OpenKey(registry.LOCAL_MACHINE, `SOFTWARE\Microsoft\Cryptography`, registry.QUERY_VALUE|registry.WOW64_64KEY)
	if err != nil {
		return "", err
	}
	defer k.Close()
	v, _, err := k.GetStringValue("MachineGuid")
	return v, err
}

// OSVersion returns a human-readable Windows version.
func OSVersion() string {
	k, err := registry.OpenKey(registry.LOCAL_MACHINE, `SOFTWARE\Microsoft\Windows NT\CurrentVersion`, registry.QUERY_VALUE)
	if err != nil {
		return "Windows"
	}
	defer k.Close()
	name, _, _ := k.GetStringValue("ProductName")
	build, _, _ := k.GetStringValue("CurrentBuildNumber")
	disp, _, _ := k.GetStringValue("DisplayVersion")
	return strings.TrimSpace(fmt.Sprintf("%s %s (build %s)", name, disp, build))
}

// Hostname returns the computer name.
func Hostname() string {
	h, err := os.Hostname()
	if err != nil {
		return "windows-host"
	}
	return h
}

// ---------- commands ----------

func run(timeout time.Duration, name string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	cmd := exec.CommandContext(ctx, name, args...)
	cmd.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	var buf bytes.Buffer
	cmd.Stdout, cmd.Stderr = &buf, &buf
	err := cmd.Run()
	return buf.String(), err
}

// SecureDataDir restricts the data directory to SYSTEM and Administrators.
func SecureDataDir() error {
	dir := DataDir()
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	out, err := run(30*time.Second, "icacls", dir, "/inheritance:r", "/grant:r", "*S-1-5-18:(OI)(CI)F", "*S-1-5-32-544:(OI)(CI)F")
	if err != nil {
		return fmt.Errorf("icacls: %v: %s", err, strings.TrimSpace(out))
	}
	return nil
}

// ---------- audit policy ----------

const auditGUIDSuffix = "-69AE-11D9-BED3-505054503030}"

// auditSubcategories are the policy areas that make Windows write the events Beacon turns into
// readable activity: process creation, logon/logoff, file system, accounts, tasks, USB, policy.
var auditSubcategories = []struct{ id, name string }{
	{"{0CCE922B", "Process Creation"},
	{"{0CCE9215", "Logon"},
	{"{0CCE9216", "Logoff"},
	{"{0CCE9217", "Account Lockout"},
	{"{0CCE921B", "Special Logon"},
	{"{0CCE921D", "File System"},
	{"{0CCE9224", "File Share"},
	{"{0CCE9227", "Other Object Access Events (scheduled tasks)"},
	{"{0CCE9245", "Removable Storage"},
	{"{0CCE9248", "Plug and Play Events"},
	{"{0CCE9235", "User Account Management"},
	{"{0CCE9237", "Security Group Management"},
	{"{0CCE922F", "Audit Policy Change"},
}

// EnableAuditPolicy turns on the audit categories above (success and failure) and the related
// registry settings. It returns one line per change so the installer can show what was done.
func EnableAuditPolicy() []string {
	var report []string
	for _, c := range auditSubcategories {
		out, err := run(30*time.Second, "auditpol", "/set", "/subcategory:"+c.id+auditGUIDSuffix, "/success:enable", "/failure:enable")
		if err != nil {
			report = append(report, fmt.Sprintf("FAILED  audit %s: %v %s", c.name, err, strings.TrimSpace(out)))
		} else {
			report = append(report, "enabled audit: "+c.name)
		}
	}
	setDword(`SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System\Audit`, "ProcessCreationIncludeCmdLine_Enabled", 1, &report, "include command line in process-creation events")
	setDword(`SOFTWARE\Policies\Microsoft\Windows\PowerShell\ScriptBlockLogging`, "EnableScriptBlockLogging", 1, &report, "PowerShell script block logging")
	setDword(`SYSTEM\CurrentControlSet\Control\Lsa`, "SCENoApplyLegacyAuditPolicy", 1, &report, "use advanced audit policy")
	return report
}

func setDword(path, name string, v uint32, report *[]string, what string) {
	k, _, err := registry.CreateKey(registry.LOCAL_MACHINE, path, registry.SET_VALUE|registry.WOW64_64KEY)
	if err == nil {
		err = k.SetDWordValue(name, v)
		k.Close()
	}
	if err != nil {
		*report = append(*report, fmt.Sprintf("FAILED  %s: %v", what, err))
		return
	}
	*report = append(*report, "enabled: "+what)
}

// AuditFolders adds a "who deleted/created/changed permissions" audit rule (SACL) to folders so
// Windows records the user and program behind file operations (Security event 4663). Reads are
// deliberately not audited: search indexers read everything and would flood the log.
func AuditFolders(paths []string) []string {
	var report []string
	const script = `$ErrorActionPreference='Stop'
foreach ($p in ($env:BEACON_AUDIT_PATHS -split '\|')) {
  if (-not $p) { continue }
  try {
    $acl = Get-Acl -LiteralPath $p -Audit
    $rule = New-Object System.Security.AccessControl.FileSystemAuditRule('Everyone','Delete,DeleteSubdirectoriesAndFiles,CreateFiles,CreateDirectories,ChangePermissions,TakeOwnership','ContainerInherit,ObjectInherit','None','Success')
    $acl.AddAuditRule($rule)
    Set-Acl -LiteralPath $p -AclObject $acl
    Write-Output "audited: $p"
  } catch { Write-Output "FAILED  audit $p : $($_.Exception.Message)" }
}`
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Minute)
	defer cancel()
	cmd := exec.CommandContext(ctx, "powershell.exe", "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-Command", script)
	cmd.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	cmd.Env = append(os.Environ(), "BEACON_AUDIT_PATHS="+strings.Join(paths, "|"))
	out, err := cmd.CombinedOutput()
	for _, l := range strings.Split(strings.TrimSpace(string(out)), "\n") {
		if l = strings.TrimSpace(l); l != "" {
			report = append(report, l)
		}
	}
	if err != nil {
		report = append(report, "FAILED  folder auditing: "+err.Error())
	}
	return report
}

// AuditSetting is the current setting of one audit subcategory as reported by Windows.
type AuditSetting struct {
	Name    string
	Setting string // text as printed by auditpol (localized by Windows)
}

// AuditSummary reads the effective audit policy of the categories Beacon relies on.
func AuditSummary() []AuditSetting {
	out, err := run(30*time.Second, "auditpol", "/get", "/category:*", "/r")
	if err != nil {
		return nil
	}
	var res []AuditSetting
	for _, line := range strings.Split(out, "\n") {
		cols := strings.Split(strings.TrimSpace(line), ",")
		if len(cols) < 5 {
			continue
		}
		for _, c := range auditSubcategories {
			if strings.EqualFold(strings.Trim(cols[3], "{} \r"), strings.Trim(c.id+auditGUIDSuffix, "{}")) {
				res = append(res, AuditSetting{Name: c.name, Setting: strings.TrimSpace(cols[4])})
			}
		}
	}
	return res
}

// AuditOff reports whether an auditpol setting means "not audited" (English Windows wording;
// other languages are reported verbatim and left to the reader).
func AuditOff(setting string) bool {
	s := strings.ToLower(strings.TrimSpace(setting))
	return s == "" || s == "no auditing"
}

// AuditLacksFailure reports whether failures are known not to be audited.
func AuditLacksFailure(setting string) bool {
	s := strings.ToLower(setting)
	return AuditOff(s) || (strings.Contains(s, "success") && !strings.Contains(s, "failure"))
}

// EnforceAudit re-applies the audit categories Beacon needs and returns what had been changed
// since the last look (for example someone turned "Logon: failure" off). It compares the policy
// text before and after instead of interpreting it, so it works on any Windows display language.
func EnforceAudit() (changed []string, summary map[string]string) {
	before := map[string]string{}
	for _, a := range AuditSummary() {
		before[a.Name] = a.Setting
	}
	for _, c := range auditSubcategories {
		_, _ = run(30*time.Second, "auditpol", "/set", "/subcategory:"+c.id+auditGUIDSuffix, "/success:enable", "/failure:enable")
	}
	summary = map[string]string{}
	for _, a := range AuditSummary() {
		summary[a.Name] = a.Setting
		if old, ok := before[a.Name]; ok && old != a.Setting {
			changed = append(changed, fmt.Sprintf("%s: %q -> %q", a.Name, old, a.Setting))
		}
	}
	return changed, summary
}
