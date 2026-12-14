// Package linuxlog understands the text Linux writes about logins, sudo, account changes and
// the audit subsystem, and turns it into the structured fields Beacon analyses.
package linuxlog

import (
	"fmt"
	"net/netip"
	"regexp"
	"strconv"
	"strings"
)

// Severities (syslog numbers).
const (
	sevWarning = 4
	sevNotice  = 5
	sevInfo    = 6
)

// Parsed is a recognised log line.
type Parsed struct {
	Severity int
	Category string
	Message  string
	Data     map[string]any
}

var (
	sshAccepted  = regexp.MustCompile(`^Accepted (\S+) for (\S+) from (\S+) port (\d+)`)
	sshFailed    = regexp.MustCompile(`^Failed (\S+) for (?:invalid user )?(\S+) from (\S+) port (\d+)`)
	sshInvalid   = regexp.MustCompile(`^Invalid user (\S*) from (\S+)(?: port (\d+))?`)
	sshDisc      = regexp.MustCompile(`^Disconnected from user (\S+) (\S+) port (\d+)`)
	sshMaxTries  = regexp.MustCompile(`^error: maximum authentication attempts exceeded for (?:invalid user )?(\S+) from (\S+) port (\d+)`)
	sudoCmd      = regexp.MustCompile(`^\s*(\S+) : .*?USER=(\S+) ; COMMAND=(.*)$`)
	sudoBadPass  = regexp.MustCompile(`^\s*(\S+) : (\d+) incorrect password attempts?`)
	sudoDenied   = regexp.MustCompile(`^\s*(\S+) : command not allowed|^\s*(\S+) : user NOT in sudoers`)
	suFailed     = regexp.MustCompile(`^(?:pam_unix\(su(?:-l)?:auth\): )?FAILED SU \(to (\S+)\) (\S+) on (\S+)`)
	suOK         = regexp.MustCompile(`^\(to (\S+)\) (\S+) on (\S+)`)
	loginFailed  = regexp.MustCompile(`^FAILED LOGIN .*? FOR '?(\S+?)'?(?:,|$| )`)
	logindNew    = regexp.MustCompile(`^New session (\S+) of user (\S+)\.`)
	userAdded    = regexp.MustCompile(`^new user: name=([^,\s]+)`)
	userDeleted  = regexp.MustCompile(`^delete user '([^']+)'`)
	userModified = regexp.MustCompile(`^change user '([^']+)' (.*)$`)
	groupAdd     = regexp.MustCompile(`^add '([^']+)' to (?:shadow )?group '([^']+)'`)
	groupDel     = regexp.MustCompile(`^delete '([^']+)' from (?:shadow )?group '([^']+)'`)
	groupNew     = regexp.MustCompile(`^new group: name=([^,\s]+)`)
	passChanged  = regexp.MustCompile(`password changed for (\S+)`)
)

// peer validates and returns an IP address ("" for hostnames and garbage).
func peer(s string) string {
	if a, err := netip.ParseAddr(strings.Trim(s, "[]")); err == nil && !a.IsLoopback() {
		return a.String()
	}
	return ""
}

func num(s string) int {
	n, _ := strconv.Atoi(s)
	return n
}

// ParseAuth recognises security-relevant lines. program is the syslog identifier (sshd, sudo,
// su, login, systemd-logind, useradd, ...). ok is false for lines that are not of interest;
// those are still forwarded as ordinary log events by the caller.
func ParseAuth(program, msg string) (Parsed, bool) {
	msg = strings.TrimSpace(msg)
	switch program {
	case "sshd", "sshd-session":
		if m := sshAccepted.FindStringSubmatch(msg); m != nil {
			return Parsed{sevInfo, "ssh", fmt.Sprintf("SSH sign-in: %s from %s (%s)", m[2], m[3], m[1]),
				map[string]any{"activity": "ssh_logon", "actor": m[2], "peer_ip": peer(m[3]), "port": 22, "peer_port": num(m[4]), "method": m[1]}}, true
		}
		if m := sshFailed.FindStringSubmatch(msg); m != nil {
			return Parsed{sevWarning, "ssh", fmt.Sprintf("SSH sign-in FAILED: %s from %s (%s)", m[2], m[3], m[1]),
				map[string]any{"activity": "ssh_failed", "actor": m[2], "peer_ip": peer(m[3]), "port": 22, "peer_port": num(m[4]), "method": m[1]}}, true
		}
		if m := sshMaxTries.FindStringSubmatch(msg); m != nil {
			return Parsed{sevWarning, "ssh", fmt.Sprintf("SSH: too many failed attempts for %s from %s", m[1], m[2]),
				map[string]any{"activity": "ssh_lockout", "actor": m[1], "peer_ip": peer(m[2]), "port": 22}}, true
		}
		if m := sshInvalid.FindStringSubmatch(msg); m != nil {
			return Parsed{sevWarning, "ssh", fmt.Sprintf("SSH attempt with unknown user %q from %s", m[1], m[2]),
				map[string]any{"activity": "ssh_invalid_user", "actor": m[1], "peer_ip": peer(m[2]), "port": 22}}, true
		}
		if m := sshDisc.FindStringSubmatch(msg); m != nil {
			return Parsed{sevInfo, "ssh", fmt.Sprintf("SSH session ended: %s from %s", m[1], m[2]),
				map[string]any{"activity": "ssh_logoff", "actor": m[1], "peer_ip": peer(m[2]), "port": 22}}, true
		}
	case "sudo":
		if m := sudoBadPass.FindStringSubmatch(msg); m != nil {
			return Parsed{sevWarning, "auth", fmt.Sprintf("sudo: %s entered a wrong password (%s attempts)", m[1], m[2]),
				map[string]any{"activity": "sudo_failed", "actor": m[1]}}, true
		}
		if m := sudoDenied.FindStringSubmatch(msg); m != nil {
			u := m[1] + m[2]
			return Parsed{sevWarning, "auth", "sudo: " + u + " was not allowed to run a command",
				map[string]any{"activity": "sudo_failed", "actor": u}}, true
		}
		if m := sudoCmd.FindStringSubmatch(msg); m != nil {
			return Parsed{sevNotice, "auth", fmt.Sprintf("sudo: %s ran as %s: %s", m[1], m[2], m[3]),
				map[string]any{"activity": "sudo", "actor": m[1], "target_user": m[2], "command": m[3]}}, true
		}
	case "su", "su-l":
		if m := suFailed.FindStringSubmatch(msg); m != nil {
			return Parsed{sevWarning, "auth", fmt.Sprintf("su FAILED: %s tried to become %s", m[2], m[1]),
				map[string]any{"activity": "su_failed", "actor": m[2], "target_user": m[1]}}, true
		}
		if m := suOK.FindStringSubmatch(msg); m != nil {
			return Parsed{sevNotice, "auth", fmt.Sprintf("su: %s became %s", m[2], m[1]),
				map[string]any{"activity": "su", "actor": m[2], "target_user": m[1]}}, true
		}
	case "login":
		if m := loginFailed.FindStringSubmatch(msg); m != nil {
			return Parsed{sevWarning, "auth", "Console sign-in FAILED: " + m[1],
				map[string]any{"activity": "logon_failed", "actor": m[1]}}, true
		}
	case "systemd-logind":
		if m := logindNew.FindStringSubmatch(msg); m != nil {
			return Parsed{sevInfo, "auth", fmt.Sprintf("Session %s started for %s", m[1], m[2]),
				map[string]any{"activity": "logon", "actor": m[2], "session": m[1]}}, true
		}
	case "useradd", "userdel", "usermod", "groupadd", "groupdel", "groupmod", "passwd", "chpasswd", "chage", "gpasswd":
		return parseAccount(program, msg)
	}
	return Parsed{}, false
}

func parseAccount(program, msg string) (Parsed, bool) {
	change := func(text string, data map[string]any) (Parsed, bool) {
		data["activity"] = "account_change"
		return Parsed{sevNotice, "account", text, data}, true
	}
	if m := userAdded.FindStringSubmatch(msg); m != nil {
		return change("User account created: "+m[1], map[string]any{"subject": m[1], "change": "user_created"})
	}
	if m := userDeleted.FindStringSubmatch(msg); m != nil {
		return change("User account deleted: "+m[1], map[string]any{"subject": m[1], "change": "user_deleted"})
	}
	if m := groupAdd.FindStringSubmatch(msg); m != nil {
		return change(fmt.Sprintf("User %s added to group %s", m[1], m[2]), map[string]any{"subject": m[1], "group": m[2], "change": "group_member_added"})
	}
	if m := groupDel.FindStringSubmatch(msg); m != nil {
		return change(fmt.Sprintf("User %s removed from group %s", m[1], m[2]), map[string]any{"subject": m[1], "group": m[2], "change": "group_member_removed"})
	}
	if m := groupNew.FindStringSubmatch(msg); m != nil {
		return change("Group created: "+m[1], map[string]any{"subject": m[1], "change": "group_created"})
	}
	if m := userModified.FindStringSubmatch(msg); m != nil {
		return change(fmt.Sprintf("User account %s modified (%s)", m[1], m[2]), map[string]any{"subject": m[1], "change": "user_modified"})
	}
	if m := passChanged.FindStringSubmatch(msg); m != nil {
		return change("Password changed for "+m[1], map[string]any{"subject": m[1], "change": "password_changed"})
	}
	return Parsed{}, false
}
