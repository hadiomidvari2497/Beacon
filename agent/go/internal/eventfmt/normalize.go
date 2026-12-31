package eventfmt

import (
	"regexp"
	"sort"
	"strings"
)

var ipv4Re = regexp.MustCompile(`\b\d{1,3}(?:\.\d{1,3}){3}\b`)

// anyIP finds the first remote IPv4 address in any field. RdpCoreTS events name their fields
// differently between Windows versions, so we do not rely on a field name.
func anyIP(f Fields) string {
	keys := make([]string, 0, len(f))
	for k := range f {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		for _, m := range ipv4Re.FindAllString(f[k], -1) {
			if ip := cleanIP(m); ip != "" {
				return ip
			}
		}
	}
	return ""
}

// Normalized describes an event in a few fixed terms so the server can answer questions like
// "which machines opened Remote Desktop sessions to which" without understanding every event ID.
type Normalized struct {
	Activity string // e.g. rdp_session, rdp_failed, logon, logon_failed, share_access
	PeerIP   string // the other machine (source of a logon/RDP session, remote end of a connection)
	Port     int    // service port when known (3389 for RDP, 445 for SMB)
	Actor    string // DOMAIN\user involved
	Domain   string // host, site or network name when there is one
}

func isLocalAddr(ip string) bool {
	switch strings.ToLower(strings.TrimSpace(ip)) {
	case "", "-", "::1", "127.0.0.1", "local", "localhost", "::ffff:127.0.0.1":
		return true
	}
	return false
}

func cleanIP(ip string) string {
	ip = strings.TrimSpace(ip)
	ip = strings.TrimPrefix(ip, "::ffff:")
	if i := strings.LastIndex(ip, ":"); i > 0 && strings.Count(ip, ":") == 1 { // 1.2.3.4:5678
		ip = ip[:i]
	}
	if isLocalAddr(ip) {
		return ""
	}
	return ip
}

// Normalize extracts the activity classification for an event, or the zero value.
func Normalize(channel, provider string, id int, f Fields) Normalized {
	ch := strings.ToLower(channel)
	switch {
	case strings.Contains(ch, "remoteconnectionmanager") && id == 1149:
		return Normalized{"rdp_auth", cleanIP(f.get("Param3")), 3389, userOf(f.get("Param2"), f.get("Param1")), ""}
	case strings.Contains(ch, "localsessionmanager"):
		peer := cleanIP(f.get("Address"))
		switch id {
		case 21:
			return Normalized{"rdp_session", peer, 3389, f.get("User"), ""}
		case 25:
			return Normalized{"rdp_reconnect", peer, 3389, f.get("User"), ""}
		case 24:
			return Normalized{"rdp_disconnect", peer, 3389, f.get("User"), ""}
		case 23:
			return Normalized{"rdp_logoff", peer, 3389, f.get("User"), ""}
		}
	case strings.Contains(ch, "rdpcorets"):
		switch id {
		case 140: // client connected but the user name or password was wrong
			return Normalized{"rdp_failed", anyIP(f), 3389, "", ""}
		case 131: // a TCP connection from a client was accepted
			return Normalized{"rdp_connect", anyIP(f), 3389, "", ""}
		}
	case ch == "security":
		return normalizeSecurity(id, f)
	}
	return Normalized{}
}

func userOf(domain, user string) string {
	switch {
	case user == "":
		return ""
	case domain == "" || domain == "-":
		return user
	}
	return domain + `\` + user
}

func normalizeSecurity(id int, f Fields) Normalized {
	target := userOf(f.get("TargetDomainName"), f.get("TargetUserName"))
	subject := userOf(f.get("SubjectDomainName"), f.get("SubjectUserName"))
	switch id {
	case 4624:
		lt := f.get("LogonType")
		n := Normalized{Activity: "logon", PeerIP: cleanIP(f.get("IpAddress")), Actor: target}
		if lt == "10" {
			n.Activity, n.Port = "rdp_logon", 3389
		}
		if lt == "3" && n.PeerIP != "" {
			n.Activity = "logon_network"
		}
		return n
	case 4625:
		n := Normalized{Activity: "logon_failed", PeerIP: cleanIP(f.get("IpAddress")), Actor: target}
		if f.get("LogonType") == "10" {
			n.Activity, n.Port = "rdp_failed", 3389
		}
		return n
	case 4634, 4647:
		return Normalized{Activity: "logoff", Actor: target}
	case 4648:
		return Normalized{Activity: "logon_explicit", PeerIP: cleanIP(f.get("IpAddress")), Actor: subject}
	case 4778:
		return Normalized{"rdp_reconnect", cleanIP(f.get("ClientAddress")), 3389, userOf(f.get("AccountDomain"), f.get("AccountName")), ""}
	case 4779:
		return Normalized{"rdp_disconnect", cleanIP(f.get("ClientAddress")), 3389, userOf(f.get("AccountDomain"), f.get("AccountName")), ""}
	case 5140, 5145:
		return Normalized{"share_access", cleanIP(f.get("IpAddress")), 445, subject, ""}
	case 4720, 4722, 4724, 4725, 4726, 4738, 4740, 4767, 4728, 4729, 4732, 4733, 4756, 4757:
		return Normalized{Activity: "account_change", Actor: subject}
	case 1102:
		return Normalized{Activity: "log_cleared", Actor: subject}
	case 4688:
		return Normalized{Activity: "process_start", Actor: subject}
	case 4663, 4660, 4670:
		return Normalized{Activity: "file_access", Actor: subject}
	}
	return Normalized{}
}

// AsData converts a Normalized value into event data keys (only non-empty ones).
func (n Normalized) AsData(into map[string]any) {
	if n.Activity != "" {
		into["activity"] = n.Activity
	}
	if n.PeerIP != "" {
		into["peer_ip"] = n.PeerIP
	}
	if n.Port > 0 {
		into["port"] = n.Port
	}
	if n.Actor != "" {
		into["actor"] = n.Actor
	}
	if n.Domain != "" {
		into["domain"] = n.Domain
	}
}
