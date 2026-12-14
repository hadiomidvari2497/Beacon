//go:build windows

package collector

import (
	"context"
	"encoding/binary"
	"fmt"
	"net/netip"
	"strings"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"

	"beaconagent/internal/model"
	"beaconagent/internal/netmon"
)

var (
	modIphlpapi             = windows.NewLazySystemDLL("iphlpapi.dll")
	procGetExtendedTcpTable = modIphlpapi.NewProc("GetExtendedTcpTable")
)

const (
	afINET6             = 23
	afINET              = 2
	tcpTableOwnerPIDAll = 5
)

func tcpTable(family uint32) ([]netmon.Row, error) {
	size := uint32(64 * 1024)
	for attempt := 0; attempt < 5; attempt++ {
		buf := make([]byte, size)
		r, _, _ := procGetExtendedTcpTable.Call(uintptr(unsafe.Pointer(&buf[0])), uintptr(unsafe.Pointer(&size)), 0, uintptr(family), tcpTableOwnerPIDAll, 0)
		switch windows.Errno(r) {
		case 0:
			return parseTcpTable(buf, family), nil
		case windows.ERROR_INSUFFICIENT_BUFFER:
			size += 16 * 1024
			continue
		default:
			return nil, fmt.Errorf("GetExtendedTcpTable: %w", windows.Errno(r))
		}
	}
	return nil, fmt.Errorf("GetExtendedTcpTable: table kept growing")
}

func port(raw uint32) uint16 { return binary.BigEndian.Uint16([]byte{byte(raw), byte(raw >> 8)}) }

func parseTcpTable(buf []byte, family uint32) []netmon.Row {
	if len(buf) < 4 {
		return nil
	}
	n := int(binary.LittleEndian.Uint32(buf))
	rowSize := 24
	if family == afINET6 {
		rowSize = 56
	}
	var rows []netmon.Row
	for i := 0; i < n; i++ {
		off := 4 + i*rowSize
		if off+rowSize > len(buf) {
			break
		}
		b := buf[off : off+rowSize]
		u := func(o int) uint32 { return binary.LittleEndian.Uint32(b[o:]) }
		if family == afINET {
			rows = append(rows, netmon.Row{
				State:      u(0),
				LocalIP:    netip.AddrFrom4([4]byte{b[4], b[5], b[6], b[7]}),
				LocalPort:  port(u(8)),
				RemoteIP:   netip.AddrFrom4([4]byte{b[12], b[13], b[14], b[15]}),
				RemotePort: port(u(16)),
				PID:        u(20),
			})
			continue
		}
		var l, r [16]byte
		copy(l[:], b[0:16])
		copy(r[:], b[24:40])
		rows = append(rows, netmon.Row{
			LocalIP: netip.AddrFrom16(l).Unmap(), LocalPort: port(u(20)),
			RemoteIP: netip.AddrFrom16(r).Unmap(), RemotePort: port(u(44)),
			State: u(48), PID: u(52),
		})
	}
	return rows
}

// Network reports new TCP connections (outbound, inbound) and newly listening ports, with the
// program responsible. Connections that open and close between two checks (one second) can be missed.
func Network(logf func(string, ...any)) func(context.Context, model.Sink) {
	return func(ctx context.Context, sink model.Sink) {
		tr := netmon.NewTracker(time.Minute)
		t := time.NewTicker(time.Second)
		defer t.Stop()
		warned := false
		for {
			select {
			case <-ctx.Done():
				return
			case <-t.C:
			}
			var rows []netmon.Row
			for _, fam := range []uint32{afINET, afINET6} {
				got, err := tcpTable(fam)
				if err != nil {
					if !warned {
						warned = true
						logf("network monitor: %v", err)
					}
					continue
				}
				rows = append(rows, got...)
			}
			now := time.Now().UTC()
			for _, o := range tr.Update(rows, now) {
				image, user := processDetails(o.Row.PID)
				ev := NetworkEvent(o, now, image, user)
				if img, _ := ev.Data["image"].(string); strings.HasSuffix(strings.ToLower(img), `\beacon-agent.exe`) {
					continue // the agent's own uploads are not interesting
				}
				sink(ev)
			}
		}
	}
}
