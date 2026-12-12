//go:build linux

package collector

import (
	"context"
	"os"
	"os/user"
	"path/filepath"
	"sync"
	"time"

	"beaconagent/internal/health"
	"beaconagent/internal/linuxlog"
	"beaconagent/internal/model"
)

// AuditLogPath is where auditd writes.
const AuditLogPath = "/var/log/audit/audit.log"

type userNames struct {
	mu    sync.Mutex
	cache map[string]string
}

func (u *userNames) lookup(uid string) string {
	u.mu.Lock()
	defer u.mu.Unlock()
	if n, ok := u.cache[uid]; ok {
		return n
	}
	name := uid
	if usr, err := user.LookupId(uid); err == nil {
		name = usr.Username
	}
	u.cache[uid] = name
	return name
}

// Audit turns the Linux audit log into "who ran what" and "who changed which file" events. It
// needs auditd and the rules Beacon installs (see platform.EnsureAuditRules).
func Audit(dataDir string, hs *health.Store, logf func(string, ...any)) func(context.Context, model.Sink) {
	return func(ctx context.Context, sink model.Sink) {
		if _, err := os.Stat(AuditLogPath); err != nil {
			hs.Set("audit_log", "missing")
			return
		}
		hs.Set("audit_log", "reading")
		names := &userNames{cache: map[string]string{}}
		asm := linuxlog.NewAssembler(names.lookup)
		var mu sync.Mutex
		send := func(events []linuxlog.Timed) {
			for _, t := range events {
				emit(sink, t.At, t.Parsed)
			}
		}
		go func() {
			t := time.NewTicker(2 * time.Second)
			defer t.Stop()
			for {
				select {
				case <-ctx.Done():
					return
				case now := <-t.C:
					mu.Lock()
					out := asm.Flush(now, 5*time.Second)
					mu.Unlock()
					send(out)
				}
			}
		}()
		followFile(ctx, AuditLogPath, filepath.Join(dataDir, "pos-audit.log"), func(line string) {
			r, ok := linuxlog.ParseRecord(line)
			if !ok {
				return
			}
			mu.Lock()
			out := asm.Add(r)
			mu.Unlock()
			send(out)
		}, logf)
	}
}
