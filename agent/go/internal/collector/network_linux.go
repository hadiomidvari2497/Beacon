//go:build linux

package collector

import (
	"context"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	"beaconagent/internal/model"
	"beaconagent/internal/netmon"
)

// socketOwners maps socket inodes to process ids by walking /proc/*/fd. The walk is relatively
// expensive, so it is only repeated when a socket we cannot place appears (at most every 3s).
type socketOwners struct {
	byInode map[uint64]uint32
	at      time.Time
}

func (s *socketOwners) pid(inode uint64) uint32 {
	if inode == 0 {
		return 0
	}
	if pid, ok := s.byInode[inode]; ok {
		return pid
	}
	if time.Since(s.at) < 500*time.Millisecond {
		return 0
	}
	s.rebuild()
	return s.byInode[inode]
}

func (s *socketOwners) rebuild() {
	s.at = time.Now()
	s.byInode = map[uint64]uint32{}
	procs, _ := filepath.Glob("/proc/[0-9]*")
	for _, p := range procs {
		pid, err := strconv.ParseUint(filepath.Base(p), 10, 32)
		if err != nil {
			continue
		}
		fds, err := os.ReadDir(p + "/fd")
		if err != nil {
			continue
		}
		for _, fd := range fds {
			l, err := os.Readlink(p + "/fd/" + fd.Name())
			if err != nil || !strings.HasPrefix(l, "socket:[") {
				continue
			}
			if inode, err := strconv.ParseUint(strings.TrimSuffix(strings.TrimPrefix(l, "socket:["), "]"), 10, 64); err == nil {
				s.byInode[inode] = uint32(pid)
			}
		}
	}
}

func readTCP() []netmon.ProcSocket {
	var all []netmon.ProcSocket
	for _, f := range []struct {
		path string
		v6   bool
	}{{"/proc/net/tcp", false}, {"/proc/net/tcp6", true}} {
		if b, err := os.ReadFile(f.path); err == nil {
			all = append(all, netmon.ParseProcNetTCP(string(b), f.v6)...)
		}
	}
	return all
}

func processImage(pid uint32) string {
	if pid == 0 {
		return ""
	}
	img, err := os.Readlink("/proc/" + strconv.FormatUint(uint64(pid), 10) + "/exe")
	if err != nil {
		if b, err := os.ReadFile("/proc/" + strconv.FormatUint(uint64(pid), 10) + "/comm"); err == nil {
			return strings.TrimSpace(string(b))
		}
		return ""
	}
	return strings.TrimSuffix(img, " (deleted)")
}

// Network reports new inbound, outbound and listening TCP connections with the program and user
// behind them, from /proc/net/tcp{,6}. It needs root to see other users' processes.
func Network(logf func(string, ...any)) func(context.Context, model.Sink) {
	return func(ctx context.Context, sink model.Sink) {
		tr := netmon.NewTracker(time.Minute)
		owners := &socketOwners{}
		users := map[uint32]string{}
		unresolved := map[uint64]time.Time{}
		startedAt := time.Now() // sockets that already exist at start-up are part of the silent first snapshot
		t := time.NewTicker(time.Second)
		defer t.Stop()
		for {
			select {
			case <-ctx.Done():
				return
			case <-t.C:
			}
			socks := readTCP()
			rows := make([]netmon.Row, 0, len(socks))
			byKey := map[string]netmon.ProcSocket{}
			live := map[uint64]bool{}
			for _, s := range socks {
				s.Row.PID = owners.pid(s.Inode)
				live[s.Inode] = true
				// A socket whose owner is not known yet is held back for a few seconds: reporting it
				// now and again once the process is found would count one connection twice.
				if s.Row.PID == 0 && s.Inode != 0 && time.Since(startedAt) > 5*time.Second {
					if first, ok := unresolved[s.Inode]; !ok {
						unresolved[s.Inode] = time.Now()
						continue
					} else if time.Since(first) < 3*time.Second {
						continue
					}
				}
				rows = append(rows, s.Row)
				byKey[strconv.Itoa(int(s.Row.PID))+s.Row.LocalIP.String()+":"+strconv.Itoa(int(s.Row.LocalPort))+s.Row.RemoteIP.String()+":"+strconv.Itoa(int(s.Row.RemotePort))] = s
			}
			for inode := range unresolved {
				if !live[inode] {
					delete(unresolved, inode)
				}
			}
			now := time.Now().UTC()
			for _, o := range tr.Update(rows, now) {
				r := o.Row
				s := byKey[strconv.Itoa(int(r.PID))+r.LocalIP.String()+":"+strconv.Itoa(int(r.LocalPort))+r.RemoteIP.String()+":"+strconv.Itoa(int(r.RemotePort))]
				name, ok := users[s.UID]
				if !ok {
					name = strconv.Itoa(int(s.UID))
					if u, err := user.LookupId(name); err == nil {
						name = u.Username
					}
					users[s.UID] = name
				}
				img := processImage(r.PID)
				if strings.HasSuffix(img, "/beacon-agent") {
					continue // the agent's own uploads are not interesting
				}
				sink(NetworkEvent(o, now, img, name))
			}
		}
	}
}
