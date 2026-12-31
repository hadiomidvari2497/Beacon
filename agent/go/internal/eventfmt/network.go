package eventfmt

import (
	"fmt"
	"net/netip"
	"regexp"
	"strings"
	"sync"
	"time"

	"beaconagent/internal/model"
)

// Network activity that lives outside the Security log: outbound Remote Desktop, DNS lookups,
// VPN, Wi-Fi, network changes and the Windows OpenSSH server.

var sshResult = regexp.MustCompile(`(Accepted|Failed) (?:password|publickey|keyboard-interactive/pam) for (?:invalid user )?(\S+) from (\S+) port \d+`)

func formatNetwork(channel, provider string, id int, f Fields) (string, string, int, Normalized, bool) {
	ch := strings.ToLower(channel)
	switch {
	case strings.Contains(ch, "rdpclient"):
		if (id == 1024 || id == 1102) && f.get("Value") != "" {
			target := f.get("Value")
			n := Normalized{Activity: "rdp_client", Port: 3389}
			if _, err := netip.ParseAddr(target); err == nil {
				n.PeerIP = target
			} else {
				n.Domain = target
			}
			return "Outbound Remote Desktop connection to " + target, "rdp", model.SevNotice, n, true
		}
	case strings.Contains(ch, "dns-client"):
		name := strings.TrimSuffix(strings.ToLower(f.get("QueryName")), ".")
		if id != 3008 || f.get("QueryStatus") != "0" || !strings.Contains(name, ".") ||
			strings.HasSuffix(name, ".arpa") || strings.HasSuffix(name, ".local") {
			return "", "dns", model.SevDebug, Normalized{}, true
		}
		return "DNS lookup: " + name, "dns", model.SevInfo,
			Normalized{Activity: "dns_query", Domain: name, PeerIP: firstAddr(f.get("QueryResults"))}, true
	case strings.Contains(ch, "openssh"):
		if m := sshResult.FindStringSubmatch(f.get("payload")); m != nil {
			n := Normalized{Activity: "ssh_logon", Actor: m[2], PeerIP: cleanIP(m[3]), Port: 22}
			sev := model.SevNotice
			if m[1] == "Failed" {
				n.Activity, sev = "ssh_failed", model.SevWarning
			}
			return fmt.Sprintf("SSH sign-in %s: %s from %s", strings.ToLower(m[1]), m[2], m[3]), "ssh", sev, n, true
		}
	case strings.Contains(ch, "networkprofile") && (id == 10000 || id == 10001):
		verb, activity := "connected to", "net_connected"
		if id == 10001 {
			verb, activity = "disconnected from", "net_disconnected"
		}
		return fmt.Sprintf("Network %s %s", verb, f.get("Name")), "network", model.SevInfo, Normalized{Activity: activity, Domain: f.get("Name")}, true
	case strings.Contains(ch, "wlan-autoconfig") && (id == 8001 || id == 8003):
		verb, activity := "connected to", "wifi_connected"
		if id == 8003 {
			verb, activity = "disconnected from", "wifi_disconnected"
		}
		return fmt.Sprintf("Wi-Fi %s %s", verb, f.get("SSID")), "network", model.SevNotice, Normalized{Activity: activity, Domain: f.get("SSID")}, true
	case provider == "RasClient" && (id == 20225 || id == 20226 || id == 20227):
		// Unnamed data: connection id, user, connection name, error code.
		verb, activity, sev := "connected", "vpn_event", model.SevNotice
		switch id {
		case 20226:
			verb, activity = "disconnected", "vpn_down"
		case 20227:
			verb, activity, sev = "failed", "vpn_failed", model.SevWarning
		}
		return fmt.Sprintf("VPN %s: %s (%s)", verb, f.get("Data3"), f.get("Data2")), "vpn", sev,
			Normalized{Activity: activity, Actor: f.get("Data2"), Domain: f.get("Data3")}, true
	}
	return "", "", 0, Normalized{}, false
}

// firstAddr picks the first real address from a DNS result list ("type: 5 x;::ffff:1.2.3.4;").
func firstAddr(results string) string {
	for _, part := range strings.Split(results, ";") {
		if a, err := netip.ParseAddr(strings.TrimSpace(part)); err == nil {
			return a.Unmap().String()
		}
	}
	return ""
}

// DNSFilter drops uninteresting DNS events and repeats of a name within the window.
type DNSFilter struct {
	mu     sync.Mutex
	seen   map[string]time.Time
	Window time.Duration
}

// Keep reports whether the event should be forwarded.
func (d *DNSFilter) Keep(ev model.Event, now time.Time) bool {
	if ev.Category != "dns" {
		return true
	}
	name, _ := ev.Data["domain"].(string)
	if ev.Data["activity"] != "dns_query" || name == "" {
		return false
	}
	d.mu.Lock()
	defer d.mu.Unlock()
	if d.seen == nil || len(d.seen) > 20000 {
		d.seen = map[string]time.Time{}
	}
	if last, ok := d.seen[name]; ok && now.Sub(last) < d.Window {
		return false
	}
	d.seen[name] = now
	return true
}
