package netmon

import (
	"encoding/binary"
	"encoding/hex"
	"net/netip"
	"strconv"
	"strings"
)

// ProcSocket is a row of /proc/net/tcp or /proc/net/tcp6 together with the owner details Linux
// reports (the socket inode links it to a process).
type ProcSocket struct {
	Row   Row
	UID   uint32
	Inode uint64
}

// ParseProcNetTCP reads the text of /proc/net/tcp (v6=false) or /proc/net/tcp6 (v6=true). Only
// established and listening sockets are returned. Row.PID is left 0 for the caller to fill in.
func ParseProcNetTCP(data string, v6 bool) []ProcSocket {
	var out []ProcSocket
	for i, line := range strings.Split(data, "\n") {
		f := strings.Fields(line)
		if i == 0 || len(f) < 10 {
			continue
		}
		var state uint32
		switch f[3] {
		case "01":
			state = StateEstablished
		case "0A":
			state = StateListen
		default:
			continue
		}
		lip, lport, ok1 := parseHostPort(f[1], v6)
		rip, rport, ok2 := parseHostPort(f[2], v6)
		if !ok1 || !ok2 {
			continue
		}
		uid, _ := strconv.ParseUint(f[7], 10, 32)
		inode, _ := strconv.ParseUint(f[9], 10, 64)
		out = append(out, ProcSocket{
			Row: Row{LocalIP: lip, LocalPort: lport, RemoteIP: rip, RemotePort: rport, State: state},
			UID: uint32(uid), Inode: inode,
		})
	}
	return out
}

// parseHostPort decodes "0100007F:0050". The kernel prints each 32-bit word of the address in
// host (little-endian) byte order, so every group of four bytes is reversed.
func parseHostPort(s string, v6 bool) (netip.Addr, uint16, bool) {
	ip, port, ok := strings.Cut(s, ":")
	if !ok {
		return netip.Addr{}, 0, false
	}
	raw, err := hex.DecodeString(ip)
	if err != nil || (!v6 && len(raw) != 4) || (v6 && len(raw) != 16) {
		return netip.Addr{}, 0, false
	}
	for i := 0; i+4 <= len(raw); i += 4 {
		binary.BigEndian.PutUint32(raw[i:], binary.LittleEndian.Uint32(raw[i:]))
	}
	p, err := strconv.ParseUint(port, 16, 16)
	if err != nil {
		return netip.Addr{}, 0, false
	}
	var addr netip.Addr
	if v6 {
		addr = netip.AddrFrom16([16]byte(raw)).Unmap()
	} else {
		addr = netip.AddrFrom4([4]byte(raw))
	}
	return addr, uint16(p), true
}
