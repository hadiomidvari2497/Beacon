package linuxlog

import (
	"encoding/json"
	"fmt"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// Entry is a log message from journald or a classic syslog file.
type Entry struct {
	At        time.Time
	Priority  int // 0-7, -1 if unknown
	Program   string
	Unit      string
	Message   string
	Transport string
}

// ParseJournal reads one line of `journalctl -o json`.
func ParseJournal(line []byte) (Entry, error) {
	var raw map[string]json.RawMessage
	if err := json.Unmarshal(line, &raw); err != nil {
		return Entry{}, err
	}
	str := func(k string) string {
		v, ok := raw[k]
		if !ok {
			return ""
		}
		var s string
		if json.Unmarshal(v, &s) == nil {
			return s
		}
		var b []byte // journald encodes non-UTF-8 text as an array of byte values
		var nums []int
		if json.Unmarshal(v, &nums) == nil {
			for _, n := range nums {
				b = append(b, byte(n))
			}
			return strings.ToValidUTF8(string(b), "?")
		}
		return ""
	}
	e := Entry{Priority: -1, Program: str("SYSLOG_IDENTIFIER"), Unit: str("_SYSTEMD_UNIT"), Message: str("MESSAGE"), Transport: str("_TRANSPORT")}
	if e.Program == "" {
		e.Program = str("_COMM")
	}
	if p, err := strconv.Atoi(str("PRIORITY")); err == nil {
		e.Priority = p
	}
	if us, err := strconv.ParseInt(str("__REALTIME_TIMESTAMP"), 10, 64); err == nil {
		e.At = time.UnixMicro(us).UTC()
	} else {
		e.At = time.Now().UTC()
	}
	return e, nil
}

var syslogLine = regexp.MustCompile(`^(\w{3}\s+\d{1,2} \d\d:\d\d:\d\d) (\S+) ([^\s\[:]+)(?:\[\d+\])?: (.*)$`)

// ParseSyslogLine reads a classic "Dec 12 10:15:01 host sshd[123]: text" line. Lines in the
// RFC 5424 / ISO-timestamp style that rsyslog writes by default on newer systems are accepted too.
func ParseSyslogLine(line string, now time.Time) (Entry, bool) {
	if m := syslogLine.FindStringSubmatch(line); m != nil {
		at, err := time.ParseInLocation("Jan _2 15:04:05", m[1], now.Location())
		if err != nil {
			return Entry{}, false
		}
		at = at.AddDate(now.Year(), 0, 0)
		if at.After(now.Add(24 * time.Hour)) { // a December line read in January
			at = at.AddDate(-1, 0, 0)
		}
		return Entry{At: at.UTC(), Priority: -1, Program: m[3], Message: m[4]}, true
	}
	if len(line) > 32 && line[4] == '-' && line[10] == 'T' {
		f := strings.SplitN(line, " ", 4)
		if len(f) == 4 {
			at, err := time.Parse(time.RFC3339Nano, f[0])
			prog, msg, ok := strings.Cut(f[2]+" "+f[3], ": ")
			if err == nil && ok {
				prog = strings.SplitN(strings.SplitN(prog, " ", 2)[0], "[", 2)[0]
				return Entry{At: at.UTC(), Priority: -1, Program: prog, Message: msg}, true
			}
		}
	}
	return Entry{}, false
}

// ToEvent turns an entry into a structured event. ok is false for entries that should not be
// forwarded (debug noise, the kernel audit copy that auditd already records, the agent itself).
func ToEvent(e Entry) (Parsed, bool) {
	if e.Transport == "audit" || e.Program == "beacon-agent" || e.Unit == "beacon-agent.service" || strings.TrimSpace(e.Message) == "" {
		return Parsed{}, false
	}
	if e.Priority == 7 {
		return Parsed{}, false
	}
	if p, ok := ParseAuth(e.Program, e.Message); ok {
		return p, true
	}
	sev := e.Priority
	if sev < 0 {
		sev = sevInfo
	}
	cat := "system"
	switch e.Program {
	case "sshd", "sshd-session", "sudo", "su", "login", "systemd-logind", "polkitd", "gdm-password", "cron", "CRON":
		cat = "auth"
	case "kernel":
		cat = "kernel"
	}
	data := map[string]any{"program": e.Program}
	if e.Unit != "" {
		data["unit"] = e.Unit
	}
	return Parsed{sev, cat, fmt.Sprintf("%s: %s", e.Program, e.Message), data}, true
}
