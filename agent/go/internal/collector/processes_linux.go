//go:build linux

package collector

import (
	"context"
	"fmt"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	"beaconagent/internal/model"
)

// Processes is the fallback when auditd is not available: it polls /proc once a second and reports
// new programs. Very short-lived programs can be missed, which auditd would not.
func Processes() func(context.Context, model.Sink) {
	return func(ctx context.Context, sink model.Sink) {
		seen := map[string]bool{}
		primed := false
		names := map[string]string{}
		t := time.NewTicker(time.Second)
		defer t.Stop()
		for {
			dirs, _ := filepath.Glob("/proc/[0-9]*")
			current := map[string]bool{}
			for _, d := range dirs {
				pid := filepath.Base(d)
				start, ppid := procStat(d)
				if start == "" {
					continue
				}
				key := pid + "@" + start
				current[key] = true
				if seen[key] || !primed || ppid == "2" || pid == "2" {
					continue
				}
				cmd := cmdline(d)
				exe, _ := os.Readlink(d + "/exe")
				if cmd == "" && exe == "" {
					continue // kernel thread
				}
				uid := procUID(d)
				name, ok := names[uid]
				if !ok {
					name = uid
					if u, err := user.LookupId(uid); err == nil {
						name = u.Username
					}
					names[uid] = name
				}
				if cmd == "" {
					cmd = exe
				}
				sink(model.Event{OccurredAt: time.Now().UTC(), Severity: model.SevInfo, Category: "process",
					Message: fmt.Sprintf("%s ran: %s", name, cmd),
					Data:    map[string]any{"activity": "process_start", "actor": name, "image": exe, "command": cmd, "pid": pid, "ppid": ppid}})
			}
			seen, primed = current, true
			select {
			case <-ctx.Done():
				return
			case <-t.C:
			}
		}
	}
}

// procStat returns the start time (field 22) and parent pid (field 4) of a process.
func procStat(dir string) (start, ppid string) {
	b, err := os.ReadFile(dir + "/stat")
	if err != nil {
		return "", ""
	}
	s := string(b)
	i := strings.LastIndexByte(s, ')') // the command name may contain spaces and parentheses
	if i < 0 {
		return "", ""
	}
	f := strings.Fields(s[i+1:])
	if len(f) < 20 {
		return "", ""
	}
	return f[19], f[1]
}

func cmdline(dir string) string {
	b, err := os.ReadFile(dir + "/cmdline")
	if err != nil {
		return ""
	}
	return strings.TrimSpace(strings.ReplaceAll(strings.TrimRight(string(b), "\x00"), "\x00", " "))
}

func procUID(dir string) string {
	b, err := os.ReadFile(dir + "/status")
	if err != nil {
		return "0"
	}
	for _, l := range strings.Split(string(b), "\n") {
		if v, ok := strings.CutPrefix(l, "Uid:"); ok {
			if f := strings.Fields(v); len(f) > 0 {
				if _, err := strconv.Atoi(f[0]); err == nil {
					return f[0]
				}
			}
		}
	}
	return "0"
}
