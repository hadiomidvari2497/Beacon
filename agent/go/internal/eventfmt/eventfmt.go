// Package eventfmt turns Windows Event Log XML into readable Beacon events.
package eventfmt

import (
	"encoding/xml"
	"fmt"
	"regexp"
	"strconv"
	"strings"
	"time"

	"beaconagent/internal/model"
)

type xmlEvent struct {
	System struct {
		Provider struct {
			Name string `xml:"Name,attr"`
		} `xml:"Provider"`
		EventID     int    `xml:"EventID"`
		Level       int    `xml:"Level"`
		Keywords    string `xml:"Keywords"`
		TimeCreated struct {
			SystemTime string `xml:"SystemTime,attr"`
		} `xml:"TimeCreated"`
		RecordID int64  `xml:"EventRecordID"`
		Channel  string `xml:"Channel"`
		Computer string `xml:"Computer"`
		Security struct {
			UserID string `xml:"UserID,attr"`
		} `xml:"Security"`
	} `xml:"System"`
	EventData struct {
		Data []struct {
			Name  string `xml:"Name,attr"`
			Value string `xml:",chardata"`
		} `xml:"Data"`
	} `xml:"EventData"`
	UserData struct {
		Inner string `xml:",innerxml"`
	} `xml:"UserData"`
}

var secretName = regexp.MustCompile(`(?i)password|passwd|secret|credential|token|privatekey`)
var secretValue = regexp.MustCompile(`(?i)\b(password|passwd|pwd|token|secret|api[_-]?key)(\s*[:=]\s*)(\S+)`)
var tag = regexp.MustCompile(`<([A-Za-z0-9_]+)[^>]*>([^<]*)</[A-Za-z0-9_]+>`)

// Parse converts one rendered event (EvtRender XML) into an Event.
func Parse(xmlText string) (model.Event, error) {
	var x xmlEvent
	if err := xml.Unmarshal([]byte(xmlText), &x); err != nil {
		return model.Event{}, err
	}
	d := Fields{}
	var order []string
	for _, f := range x.EventData.Data {
		name := f.Name
		if name == "" {
			name = "Data" + strconv.Itoa(len(order)+1)
		}
		v := strings.TrimSpace(f.Value)
		if secretName.MatchString(name) {
			v = "[REDACTED]"
		} else {
			v = redact(v)
		}
		if _, exists := d[name]; !exists {
			order = append(order, name)
		}
		d[name] = v
	}
	if x.UserData.Inner != "" {
		for _, m := range tag.FindAllStringSubmatch(x.UserData.Inner, -1) {
			if _, exists := d[m[1]]; !exists {
				order = append(order, m[1])
			}
			d[m[1]] = redact(strings.TrimSpace(m[2]))
		}
	}

	ts, err := time.Parse(time.RFC3339Nano, x.System.TimeCreated.SystemTime)
	if err != nil {
		ts = time.Now().UTC()
	}

	ev := model.Event{OccurredAt: ts.UTC(), Severity: levelSeverity(x.System.Level, x.System.Keywords)}
	msg, cat, sev, norm, isNetwork := formatNetwork(x.System.Channel, x.System.Provider.Name, x.System.EventID, d)
	if !isNetwork {
		msg, cat, sev = format(x.System.Channel, x.System.Provider.Name, x.System.EventID, d, order)
		norm = Normalize(x.System.Channel, x.System.Provider.Name, x.System.EventID, d)
	}
	ev.Message, ev.Category = msg, cat
	if sev != 0 {
		ev.Severity = sev
	}
	data := map[string]any{
		"channel":   x.System.Channel,
		"provider":  x.System.Provider.Name,
		"event_id":  x.System.EventID,
		"record_id": x.System.RecordID,
		"computer":  x.System.Computer,
	}
	if x.System.Security.UserID != "" {
		data["user_sid"] = x.System.Security.UserID
	}
	if len(d) > 0 {
		fields := map[string]string{}
		for k, v := range d {
			if v != "" && v != "-" {
				fields[k] = truncate(v, 1024)
			}
		}
		data["fields"] = fields
	}
	norm.AsData(data)
	ev.Data = data
	return ev, nil
}

func redact(v string) string {
	v = secretValue.ReplaceAllString(v, "$1$2[REDACTED]")
	return truncate(v, 4000)
}

func truncate(s string, n int) string {
	if len(s) <= n {
		return s
	}
	return s[:n] + "…[truncated]"
}

// Windows keyword bits for audit results.
const (
	kwAuditFailure uint64 = 0x10000000000000
	kwAuditSuccess uint64 = 0x20000000000000
)

func levelSeverity(level int, keywords string) int {
	switch level {
	case 1:
		return model.SevCritical
	case 2:
		return model.SevError
	case 3:
		return model.SevWarning
	case 5:
		return model.SevDebug
	case 4:
		return model.SevInfo
	}
	kw, _ := strconv.ParseUint(strings.TrimPrefix(strings.ToLower(keywords), "0x"), 16, 64)
	if kw&kwAuditFailure != 0 {
		return model.SevWarning
	}
	return model.SevInfo
}

// Fields are the named values of an event's data section.
type Fields map[string]string

func (f Fields) get(names ...string) string {
	for _, n := range names {
		if v := f[n]; v != "" && v != "-" {
			return v
		}
	}
	return ""
}

func (f Fields) account(domain, user string) string {
	u, d := f.get(user), f.get(domain)
	switch {
	case u == "":
		return "?"
	case d == "":
		return u
	default:
		return d + `\` + u
	}
}

var logonTypes = map[string]string{
	"2": "interactive (at the keyboard)", "3": "network", "4": "batch", "5": "service", "7": "unlock",
	"8": "network (cleartext)", "9": "new credentials", "10": "remote desktop", "11": "cached interactive",
}

var accessBits = []struct {
	mask uint64
	name string
}{
	{0x10000, "Delete"}, {0x2, "Write"}, {0x4, "Append"}, {0x1, "Read"}, {0x20, "Execute"},
	{0x40, "DeleteChild"}, {0x100, "WriteAttributes"}, {0x40000, "ChangePermissions"},
	{0x80000, "TakeOwnership"}, {0x20000, "ReadPermissions"},
}

// AccessNames lists the human names of an access mask such as "0x10000".
func AccessNames(mask string) string {
	m, err := strconv.ParseUint(strings.TrimPrefix(strings.ToLower(strings.TrimSpace(mask)), "0x"), 16, 64)
	if err != nil {
		return mask
	}
	var out []string
	for _, b := range accessBits {
		if m&b.mask != 0 {
			out = append(out, b.name)
		}
	}
	if len(out) == 0 {
		return mask
	}
	return strings.Join(out, "+")
}

func format(channel, provider string, id int, f Fields, order []string) (string, string, int) {
	chLower := strings.ToLower(channel)
	if chLower == "security" || strings.Contains(provider, "Security-Auditing") {
		if msg, cat, sev, ok := formatSecurity(id, f); ok {
			return msg, cat, sev
		}
	}
	switch {
	case provider == "Service Control Manager" && id == 7045:
		return fmt.Sprintf("Service installed: %s (%s)", f.get("ServiceName"), f.get("ImagePath")), "service", 4
	case provider == "Service Control Manager" && (id == 7036):
		return fmt.Sprintf("Service %s: %s", f.get("param1"), f.get("param2")), "service", 6
	case provider == "Service Control Manager" && id == 7040:
		return fmt.Sprintf("Service start type changed: %s (%s → %s)", f.get("param4"), f.get("param2"), f.get("param3")), "service", 5
	case provider == "Microsoft-Windows-Kernel-General" && id == 1:
		return "System time was changed", "system", 4
	case provider == "Microsoft-Windows-Kernel-Power" && id == 41:
		return "The system rebooted without cleanly shutting down first (power loss or crash)", "system", 3
	case provider == "EventLog" && id == 6005:
		return "The Event Log service started (system boot)", "system", 6
	case provider == "EventLog" && id == 6006:
		return "The Event Log service stopped (system shutdown)", "system", 6
	case provider == "User32" && id == 1074:
		return fmt.Sprintf("Shutdown/restart requested by %s: %s (%s)", f.get("param7"), f.get("param1"), f.get("param5")), "system", 5
	case provider == "Microsoft-Windows-PowerShell" && id == 4104:
		return "PowerShell script block executed: " + truncate(oneLine(f.get("ScriptBlockText")), 1500), "powershell", 5
	case strings.Contains(provider, "Sysmon"):
		return formatSysmon(id, f)
	case strings.Contains(provider, "Windows Defender"):
		return fmt.Sprintf("Windows Defender event %d: %s", id, firstValues(f, order, 4)), "defender", 4
	case strings.Contains(provider, "TaskScheduler"):
		return fmt.Sprintf("Task Scheduler event %d: %s", id, firstValues(f, order, 4)), "task", 0
	case strings.Contains(provider, "TerminalServices"):
		return formatRDP(id, f)
	case strings.Contains(provider, "RdpCoreTS"):
		switch id {
		case 140:
			return fmt.Sprintf("Remote Desktop: sign-in failed (wrong user name or password) from %s", orDash(anyIP(f))), "rdp", 4
		case 131:
			return fmt.Sprintf("Remote Desktop: connection accepted from %s", orDash(anyIP(f))), "rdp", 6
		}
	case strings.Contains(provider, "DriverFrameworks"):
		return fmt.Sprintf("Device event %d: %s", id, firstValues(f, order, 5)), "usb", 6
	}
	return fmt.Sprintf("[%s] %s event %d: %s", channel, provider, id, firstValues(f, order, 6)), categoryFor(chLower), 0
}

func categoryFor(ch string) string {
	switch {
	case ch == "system":
		return "system"
	case ch == "application":
		return "application"
	case strings.Contains(ch, "powershell"):
		return "powershell"
	case strings.Contains(ch, "defender"):
		return "defender"
	case strings.Contains(ch, "taskscheduler"):
		return "task"
	case strings.Contains(ch, "firewall"):
		return "firewall"
	default:
		return "eventlog"
	}
}

func oneLine(s string) string {
	return strings.Join(strings.Fields(s), " ")
}

func firstValues(f Fields, order []string, n int) string {
	var parts []string
	for _, k := range order {
		if v := f[k]; v != "" && v != "-" {
			parts = append(parts, k+"="+truncate(oneLine(v), 200))
			if len(parts) == n {
				break
			}
		}
	}
	if len(parts) == 0 {
		return "(no details)"
	}
	return strings.Join(parts, "; ")
}

func formatSysmon(id int, f Fields) (string, string, int) {
	switch id {
	case 1:
		return fmt.Sprintf("Process started: %s | command: %s | parent: %s | user: %s", f.get("Image"), truncate(f.get("CommandLine"), 1500), f.get("ParentImage"), f.get("User")), "process", 6
	case 3:
		return fmt.Sprintf("Network connection: %s → %s:%s (%s)", f.get("Image"), f.get("DestinationIp"), f.get("DestinationPort"), f.get("Protocol")), "network", 6
	case 11:
		return fmt.Sprintf("File created: %s by %s", f.get("TargetFilename"), f.get("Image")), "file", 6
	case 23, 26:
		return fmt.Sprintf("File deleted: %s by %s", f.get("TargetFilename"), f.get("Image")), "file", 5
	case 13, 12, 14:
		return fmt.Sprintf("Registry change: %s by %s", f.get("TargetObject"), f.get("Image")), "registry", 6
	}
	return fmt.Sprintf("Sysmon event %d: %s", id, f.get("Image", "TargetFilename")), "eventlog", 6
}

func formatSecurity(id int, f Fields) (string, string, int, bool) {
	switch id {
	case 4624:
		t := f.get("LogonType")
		name := logonTypes[t]
		if name == "" {
			name = "type " + t
		}
		return fmt.Sprintf("Logon: %s signed in (%s) from %s workstation %s", f.account("TargetDomainName", "TargetUserName"), name, orDash(f.get("IpAddress")), orDash(f.get("WorkstationName"))), "logon", 6, true
	case 4625:
		return fmt.Sprintf("FAILED logon: %s (type %s) from %s — reason status %s", f.account("TargetDomainName", "TargetUserName"), f.get("LogonType"), orDash(f.get("IpAddress")), orDash(f.get("SubStatus", "Status"))), "logon", 4, true
	case 4634, 4647:
		return fmt.Sprintf("Logoff: %s", f.account("TargetDomainName", "TargetUserName")), "logon", 6, true
	case 4648:
		return fmt.Sprintf("Logon with explicit credentials: %s used credentials of %s for %s", f.account("SubjectDomainName", "SubjectUserName"), f.account("TargetDomainName", "TargetUserName"), f.get("ProcessName")), "logon", 5, true
	case 4688:
		return fmt.Sprintf("Process started: %s | command: %s | parent: %s | by %s", f.get("NewProcessName"), truncate(oneLine(f.get("CommandLine")), 1500), orDash(f.get("ParentProcessName")), f.account("SubjectDomainName", "SubjectUserName")), "process", 6, true
	case 4689:
		return fmt.Sprintf("Process ended: %s by %s", f.get("ProcessName"), f.account("SubjectDomainName", "SubjectUserName")), "process", 7, true
	case 4663:
		return fmt.Sprintf("File access: %s [%s] on %s by %s (%s)", f.account("SubjectDomainName", "SubjectUserName"), AccessNames(f.get("AccessMask")), f.get("ObjectName"), f.get("ProcessName"), orDash(f.get("ObjectType"))), "file", 6, true
	case 4660:
		return fmt.Sprintf("Object deleted: handle %s by %s (%s)", f.get("HandleId"), f.account("SubjectDomainName", "SubjectUserName"), f.get("ProcessName")), "file", 5, true
	case 4656, 4658:
		return "", "", 0, false
	case 4670:
		return fmt.Sprintf("Permissions changed on %s by %s", f.get("ObjectName"), f.account("SubjectDomainName", "SubjectUserName")), "file", 5, true
	case 4657:
		return fmt.Sprintf("Registry value changed: %s → %s by %s", f.get("ObjectName"), orDash(f.get("ObjectValueName")), f.get("ProcessName")), "registry", 5, true
	case 4698, 4699, 4700, 4701, 4702:
		verb := map[int]string{4698: "created", 4699: "deleted", 4700: "enabled", 4701: "disabled", 4702: "updated"}[id]
		return fmt.Sprintf("Scheduled task %s: %s by %s", verb, f.get("TaskName"), f.account("SubjectDomainName", "SubjectUserName")), "task", 5, true
	case 4720, 4722, 4723, 4724, 4725, 4726, 4738, 4740, 4767:
		verb := map[int]string{4720: "created", 4722: "enabled", 4723: "password change attempted for", 4724: "password reset for", 4725: "disabled", 4726: "deleted", 4738: "changed", 4740: "locked out", 4767: "unlocked"}[id]
		return fmt.Sprintf("User account %s: %s (by %s)", verb, f.account("TargetDomainName", "TargetUserName"), f.account("SubjectDomainName", "SubjectUserName")), "account", 5, true
	case 4728, 4729, 4732, 4733, 4756, 4757:
		verb := map[int]string{4728: "added to global group", 4729: "removed from global group", 4732: "added to local group", 4733: "removed from local group", 4756: "added to universal group", 4757: "removed from universal group"}[id]
		return fmt.Sprintf("Group membership: %s %s %s (by %s)", f.get("MemberName", "MemberSid"), verb, f.get("TargetUserName"), f.account("SubjectDomainName", "SubjectUserName")), "account", 4, true
	case 4719:
		return fmt.Sprintf("AUDIT POLICY CHANGED by %s", f.account("SubjectDomainName", "SubjectUserName")), "audit", 4, true
	case 1102:
		return fmt.Sprintf("SECURITY LOG CLEARED by %s", f.account("SubjectDomainName", "SubjectUserName")), "audit", 2, true
	case 4616:
		return fmt.Sprintf("System time changed from %s to %s by %s", f.get("PreviousTime"), f.get("NewTime"), f.account("SubjectDomainName", "SubjectUserName")), "system", 4, true
	case 6416:
		return fmt.Sprintf("External device recognized: %s (%s) by %s", orDash(f.get("DeviceDescription")), f.get("ClassName"), f.account("SubjectDomainName", "SubjectUserName")), "usb", 5, true
	case 4946, 4947, 4948, 4950:
		return fmt.Sprintf("Firewall rule changed: %s", f.get("RuleName")), "firewall", 4, true
	case 5140, 5145:
		return fmt.Sprintf("Network share access: %s → %s %s from %s", f.account("SubjectDomainName", "SubjectUserName"), f.get("ShareName"), f.get("RelativeTargetName"), f.get("IpAddress")), "file", 6, true
	case 4697:
		return fmt.Sprintf("Service installed: %s (%s)", f.get("ServiceName"), f.get("ServiceFileName")), "service", 4, true
	}
	return "", "", 0, false
}

func orDash(s string) string {
	if s == "" {
		return "-"
	}
	return s
}

func formatRDP(id int, f Fields) (string, string, int) {
	user := f.get("User")
	src := orDash(f.get("Address"))
	sess := orDash(f.get("SessionID"))
	switch id {
	case 1149:
		return fmt.Sprintf("Remote Desktop: user %s authenticated from %s", userOf(f.get("Param2"), f.get("Param1")), orDash(f.get("Param3"))), "rdp", 5
	case 21:
		return fmt.Sprintf("Remote Desktop session logon: %s from %s (session %s)", user, src, sess), "rdp", 5
	case 22:
		return fmt.Sprintf("Remote Desktop shell started: %s (session %s)", user, sess), "rdp", 6
	case 23:
		return fmt.Sprintf("Remote Desktop session logoff: %s (session %s)", user, sess), "rdp", 6
	case 24:
		return fmt.Sprintf("Remote Desktop session disconnected: %s from %s (session %s)", user, src, sess), "rdp", 6
	case 25:
		return fmt.Sprintf("Remote Desktop session reconnected: %s from %s (session %s)", user, src, sess), "rdp", 5
	}
	return fmt.Sprintf("Remote Desktop event %d: user %s from %s", id, orDash(user), src), "rdp", 6
}
