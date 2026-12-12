package netmon

import (
	"net/netip"
	"testing"
	"time"
)

func row(pid uint32, lip string, lport uint16, rip string, rport uint16, state uint32) Row {
	return Row{pid, netip.MustParseAddr(lip), lport, netip.MustParseAddr(rip), rport, state}
}

var t0 = time.Date(2026, 12, 8, 9, 0, 0, 0, time.UTC)

func TestFirstSnapshotIsSilentAndNewConnectionsAreReported(t *testing.T) {
	tr := NewTracker(time.Minute)
	existing := row(10, "10.0.0.5", 50000, "10.0.0.9", 443, StateEstablished)
	if obs := tr.Update([]Row{existing}, t0); len(obs) != 0 {
		t.Fatalf("first snapshot must be silent, got %v", obs)
	}
	fresh := row(11, "10.0.0.5", 50001, "8.8.8.8", 53, StateEstablished)
	obs := tr.Update([]Row{existing, fresh}, t0.Add(time.Second))
	if len(obs) != 1 || obs[0].Kind != "out" || obs[0].ServicePort() != 53 {
		t.Fatalf("got %+v", obs)
	}
	if again := tr.Update([]Row{existing, fresh}, t0.Add(2*time.Second)); len(again) != 0 {
		t.Fatalf("already reported: %v", again)
	}
}

func TestInboundRemoteDesktopIsRecognizedByTheListeningPort(t *testing.T) {
	tr := NewTracker(time.Minute)
	listen := row(4, "0.0.0.0", 3389, "0.0.0.0", 0, StateListen)
	tr.Update([]Row{listen}, t0)
	rdp := row(4, "10.0.0.5", 3389, "10.0.0.77", 51234, StateEstablished)
	obs := tr.Update([]Row{listen, rdp}, t0.Add(time.Second))
	if len(obs) != 1 || obs[0].Kind != "in" || obs[0].ServicePort() != 3389 || ServiceName(3389) != "RDP" || !Sensitive(3389) {
		t.Fatalf("got %+v", obs)
	}
}

func TestParallelConnectionsToOneServerAreCollapsed(t *testing.T) {
	tr := NewTracker(time.Minute)
	tr.Update(nil, t0)
	var rows []Row
	for i := 0; i < 6; i++ {
		rows = append(rows, row(20, "10.0.0.5", uint16(40000+i), "142.250.1.1", 443, StateEstablished))
	}
	if obs := tr.Update(rows, t0.Add(time.Second)); len(obs) != 6 && len(obs) != 1 {
		t.Fatalf("unexpected %d", len(obs))
	}
	more := append(rows, row(20, "10.0.0.5", 40010, "142.250.1.1", 443, StateEstablished))
	if obs := tr.Update(more, t0.Add(5*time.Second)); len(obs) != 0 {
		t.Fatalf("a repeat to the same server within the window must be suppressed: %v", obs)
	}
	if obs := tr.Update(append(more, row(20, "10.0.0.5", 40011, "142.250.1.1", 443, StateEstablished)), t0.Add(2*time.Minute)); len(obs) != 1 {
		t.Fatalf("after the window it is reported again: %v", obs)
	}
}

func TestLoopbackIsIgnoredAndNewListenersReported(t *testing.T) {
	tr := NewTracker(time.Minute)
	tr.Update(nil, t0)
	loop := row(30, "127.0.0.1", 6000, "127.0.0.1", 6001, StateEstablished)
	l := row(31, "0.0.0.0", 8081, "0.0.0.0", 0, StateListen)
	obs := tr.Update([]Row{loop, l}, t0.Add(time.Second))
	if len(obs) != 1 || obs[0].Kind != "listen" || obs[0].Row.LocalPort != 8081 {
		t.Fatalf("got %+v", obs)
	}
}
