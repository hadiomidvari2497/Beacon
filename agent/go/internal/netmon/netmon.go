// Package netmon turns snapshots of the TCP connection table into "new connection" observations.
package netmon

import (
	"fmt"
	"net/netip"
	"time"
)

// TCP states used from the connection table.
const (
	StateListen      = 2
	StateEstablished = 5
)

// Row is one entry of the TCP table.
type Row struct {
	PID        uint32
	LocalIP    netip.Addr
	LocalPort  uint16
	RemoteIP   netip.Addr
	RemotePort uint16
	State      uint32
}

// Observation is something newly seen.
type Observation struct {
	Kind string // "out", "in" or "listen"
	Row  Row
}

// Tracker remembers what it has already reported.
type Tracker struct {
	primed    bool
	conns     map[string]bool
	listening map[uint16]bool
	recent    map[string]time.Time // suppress repeats of the same (process, peer, port) for a while
	window    time.Duration
}

// NewTracker creates a tracker; identical connections from the same process are reported at most
// once per window (browsers open dozens of parallel connections to one server).
func NewTracker(window time.Duration) *Tracker {
	return &Tracker{conns: map[string]bool{}, listening: map[uint16]bool{}, recent: map[string]time.Time{}, window: window}
}

func ignorable(a netip.Addr) bool {
	return !a.IsValid() || a.IsLoopback() || a.IsUnspecified() || a.IsMulticast() || a.IsLinkLocalUnicast()
}

func key(r Row) string {
	return fmt.Sprintf("%d|%s:%d|%s:%d", r.PID, r.LocalIP, r.LocalPort, r.RemoteIP, r.RemotePort)
}

// Update takes a snapshot and returns what is new. The first snapshot only records the current
// state (a machine that is already busy would otherwise produce a burst on service start).
func (t *Tracker) Update(rows []Row, now time.Time) []Observation {
	var out []Observation
	listening := map[uint16]bool{}
	for _, r := range rows {
		if r.State == StateListen {
			listening[r.LocalPort] = true
		}
	}
	current := map[string]bool{}
	for _, r := range rows {
		switch r.State {
		case StateListen:
			if t.primed && !t.listening[r.LocalPort] && !r.LocalIP.IsLoopback() {
				out = append(out, Observation{"listen", r})
			}
		case StateEstablished:
			if ignorable(r.RemoteIP) {
				continue
			}
			k := key(r)
			current[k] = true
			if t.conns[k] {
				continue
			}
			kind := "out"
			if listening[r.LocalPort] {
				kind = "in"
			}
			if t.primed {
				rk := fmt.Sprintf("out|%d|%s|%d", r.PID, r.RemoteIP, r.RemotePort)
				if kind == "in" {
					rk = fmt.Sprintf("in|%s|%d", r.RemoteIP, r.LocalPort) // one per client and service
				}
				if last, ok := t.recent[rk]; !ok || now.Sub(last) >= t.window {
					out = append(out, Observation{kind, r})
				}
				t.recent[rk] = now
			}
		}
	}
	t.conns = current
	t.listening = listening
	t.primed = true
	if len(t.recent) > 20000 {
		for k, ts := range t.recent {
			if now.Sub(ts) > t.window {
				delete(t.recent, k)
			}
		}
	}
	return out
}

func servicePort(kind string, r Row) uint16 {
	if kind == "in" {
		return r.LocalPort
	}
	return r.RemotePort
}

// ServicePort is the port that identifies the service of an observation (the local port for an
// inbound connection, the remote port for an outbound one).
func (o Observation) ServicePort() uint16 { return servicePort(o.Kind, o.Row) }

var names = map[uint16]string{
	20: "FTP-data", 21: "FTP", 22: "SSH", 23: "Telnet", 25: "SMTP", 53: "DNS", 67: "DHCP", 80: "HTTP",
	88: "Kerberos", 110: "POP3", 123: "NTP", 135: "RPC", 137: "NetBIOS", 139: "NetBIOS", 143: "IMAP",
	389: "LDAP", 443: "HTTPS", 445: "SMB", 465: "SMTPS", 587: "SMTP", 636: "LDAPS", 993: "IMAPS",
	995: "POP3S", 1433: "MSSQL", 3306: "MySQL", 3389: "RDP", 5432: "PostgreSQL", 5900: "VNC",
	5985: "WinRM", 5986: "WinRM-TLS", 6379: "Redis", 8080: "HTTP-alt", 8443: "HTTPS-alt",
}

// ServiceName returns a well-known service name for a port, or "".
func ServiceName(port uint16) string { return names[port] }

// Sensitive reports services whose inbound or outbound use is worth a higher severity.
func Sensitive(port uint16) bool {
	switch port {
	case 22, 23, 135, 139, 445, 3389, 5900, 5985, 5986:
		return true
	}
	return false
}
