//go:build linux

package platform

import (
	"fmt"
	"os"
	"os/exec"
	"runtime"
	"sort"
	"strings"
	"time"
)

// RulesPath is the audit rules file the agent owns.
const RulesPath = "/etc/audit/rules.d/beacon.rules"

// sensitiveFiles are watched with audit so the log says who changed them, not just that they changed.
var sensitiveFiles = []string{
	"/etc/passwd", "/etc/shadow", "/etc/group", "/etc/gshadow", "/etc/sudoers", "/etc/sudoers.d",
	"/etc/ssh/sshd_config", "/etc/crontab", "/etc/cron.d", "/root/.ssh", "/etc/ld.so.preload",
}

func rulesText(withB32 bool) string {
	var b strings.Builder
	b.WriteString("## Managed by Beacon Agent - changes are overwritten. Remove with: beacon-agent uninstall\n")
	// Programs started in a login session (auid is "unset" for system daemons, which are skipped).
	b.WriteString("-a always,exit -F arch=b64 -S execve -F auid!=4294967295 -k beacon_exec\n")
	if withB32 {
		b.WriteString("-a always,exit -F arch=b32 -S execve -F auid!=4294967295 -k beacon_exec\n")
	}
	for _, f := range sensitiveFiles {
		if _, err := os.Stat(f); err == nil {
			fmt.Fprintf(&b, "-w %s -p wa -k beacon_file\n", f)
		}
	}
	return b.String()
}

// AuditdInstalled reports whether the audit tools are present.
func AuditdInstalled() bool {
	_, err := exec.LookPath("auditctl")
	return err == nil
}

func b32Possible() bool { return runtime.GOARCH == "amd64" || runtime.GOARCH == "arm64" }

// EnsureAuditRules installs and loads Beacon's audit rules. report lists what happened.
func EnsureAuditRules() (report []string, err error) {
	if !AuditdInstalled() {
		return []string{"auditd is not installed: install the 'auditd' (Debian/Ubuntu) or 'audit' (RHEL) package to record who ran which program"}, fmt.Errorf("auditd not installed")
	}
	if err := os.MkdirAll("/etc/audit/rules.d", 0o750); err != nil {
		return nil, err
	}
	for _, withB32 := range []bool{b32Possible(), false} {
		if err := os.WriteFile(RulesPath, []byte(rulesText(withB32)), 0o640); err != nil {
			return nil, err
		}
		var out string
		var lerr error
		if _, e := exec.LookPath("augenrules"); e == nil {
			out, lerr = Run(60*time.Second, "augenrules", "--load")
		} else {
			out, lerr = Run(60*time.Second, "auditctl", "-R", RulesPath)
		}
		if lerr == nil && !strings.Contains(strings.ToLower(out), "error") {
			report = append(report, "audit rules loaded")
			return report, nil
		}
		report = append(report, "loading audit rules failed: "+strings.TrimSpace(out))
		if !withB32 {
			break
		}
	}
	return report, fmt.Errorf("could not load audit rules")
}

// AuditStatus describes the state of auditd and whether Beacon's rules are active.
type AuditStatus struct {
	Installed, Enabled, ExecRule, FileRule bool
	Summary                                string
}

// CheckAudit inspects auditd without changing anything.
func CheckAudit() AuditStatus {
	st := AuditStatus{Installed: AuditdInstalled()}
	if !st.Installed {
		st.Summary = "auditd not installed"
		return st
	}
	s, _ := Run(20*time.Second, "auditctl", "-s")
	st.Enabled = strings.Contains(s, "enabled 1") || strings.Contains(s, "enabled 2")
	l, _ := Run(20*time.Second, "auditctl", "-l")
	st.ExecRule = strings.Contains(l, "beacon_exec")
	st.FileRule = strings.Contains(l, "beacon_file") || !strings.Contains(string(mustRead(RulesPath)), "beacon_file")
	switch {
	case !st.Enabled:
		st.Summary = "auditd is not running or auditing is disabled"
	case !st.ExecRule:
		st.Summary = "Beacon's program-execution audit rule is not loaded"
	case !st.FileRule:
		st.Summary = "Beacon's file audit rules are not loaded"
	default:
		st.Summary = "ok"
	}
	return st
}

func mustRead(p string) []byte { b, _ := os.ReadFile(p); return b }

// Gaps lists the audit problems in plain words (empty when everything is fine).
func (s AuditStatus) Gaps() []string {
	var g []string
	switch {
	case !s.Installed:
		g = append(g, "auditd not installed (program execution and file owners are not recorded)")
	case !s.Enabled:
		g = append(g, "auditd is not running")
	default:
		if !s.ExecRule {
			g = append(g, "program-execution audit rule missing")
		}
		if !s.FileRule {
			g = append(g, "file audit rules missing")
		}
	}
	sort.Strings(g)
	return g
}

// EnforceAudit makes sure the rules are loaded, and reports what had to be repaired.
func EnforceAudit() (repaired []string, status AuditStatus) {
	status = CheckAudit()
	if status.Installed && (!status.Enabled || !status.ExecRule || !status.FileRule) {
		before := status.Summary
		if !status.Enabled {
			for _, c := range [][]string{{"systemctl", "start", "auditd"}, {"service", "auditd", "start"}} {
				if _, err := exec.LookPath(c[0]); err == nil {
					_, _ = Run(30*time.Second, c[0], c[1:]...)
					break
				}
			}
		}
		_, _ = EnsureAuditRules()
		status = CheckAudit()
		if status.Summary == "ok" {
			repaired = append(repaired, before)
		}
	}
	return repaired, status
}

// RemoveAuditRules deletes Beacon's rules (used by uninstall).
func RemoveAuditRules() {
	if _, err := os.Stat(RulesPath); err != nil {
		return
	}
	_ = os.Remove(RulesPath)
	if _, e := exec.LookPath("augenrules"); e == nil {
		_, _ = Run(60*time.Second, "augenrules", "--load")
	}
}
