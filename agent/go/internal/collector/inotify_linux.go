//go:build linux

package collector

import (
	"context"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"time"
	"unsafe"

	"beaconagent/internal/fsmon"
	"beaconagent/internal/health"
	"beaconagent/internal/model"
)

const inotifyMask = syscall.IN_CREATE | syscall.IN_DELETE | syscall.IN_CLOSE_WRITE |
	syscall.IN_MOVED_FROM | syscall.IN_MOVED_TO | syscall.IN_DELETE_SELF | syscall.IN_MOVE_SELF

// maxWatches keeps the agent from using up the system-wide inotify budget.
const maxWatches = 20000

// Files watches the given folders (and everything below them) and reports created, modified,
// deleted, renamed, moved and copied files. inotify says what happened but not who did it; the
// audit rules (see platform.EnsureAuditRules) cover who for the most sensitive files.
func Files(roots, excludes []string, hs *health.Store, logf func(string, ...any)) func(context.Context, model.Sink) {
	return func(ctx context.Context, sink model.Sink) {
		fd, err := syscall.InotifyInit1(syscall.IN_CLOEXEC | syscall.IN_NONBLOCK)
		if err != nil {
			hs.Set("file_monitor", "unavailable: "+err.Error())
			sink(model.Event{Severity: model.SevWarning, Category: "agent", Message: "File monitoring is unavailable: " + err.Error()})
			return
		}
		defer syscall.Close(fd)

		stat := func(p string) (int64, bool, error) {
			fi, err := os.Stat(p)
			if err != nil {
				return 0, false, err
			}
			return fi.Size(), fi.IsDir(), nil
		}
		proc := fsmon.NewProcessor(sink, stat, excludes)
		dirs := map[int]string{}
		limited := false

		add := func(dir string) {
			if len(dirs) >= maxWatches {
				limited = true
				return
			}
			wd, err := syscall.InotifyAddWatch(fd, dir, inotifyMask)
			if err != nil {
				if err == syscall.ENOSPC {
					limited = true
				}
				return
			}
			dirs[wd] = dir
		}
		addTree := func(root string) {
			_ = filepath.WalkDir(root, func(p string, d fs.DirEntry, err error) error {
				if err != nil {
					return nil
				}
				if !d.IsDir() {
					return nil
				}
				if proc.Excluded(p + "/") {
					return filepath.SkipDir
				}
				add(p)
				return nil
			})
		}
		for _, r := range roots {
			if st, err := os.Stat(r); err == nil && st.IsDir() {
				addTree(r)
				logf("watching %s", r)
			}
		}
		hs.Set("file_watches", len(dirs))
		if limited {
			hs.Set("file_monitor", "limited")
			sink(model.Event{Severity: model.SevWarning, Category: "agent",
				Message: fmt.Sprintf("File monitoring covers only %d folders because the system's inotify limit was reached; raise fs.inotify.max_user_watches to cover everything.", len(dirs))})
		} else {
			hs.Set("file_monitor", "ok")
		}

		buf := make([]byte, 64<<10)
		tick := time.NewTicker(time.Second)
		defer tick.Stop()
		for {
			n, err := syscall.Read(fd, buf)
			if err == syscall.EAGAIN || (err == nil && n == 0) {
				select {
				case <-ctx.Done():
					return
				case now := <-tick.C:
					proc.Flush(now)
				case <-time.After(150 * time.Millisecond):
				}
				continue
			}
			if err != nil {
				if err == syscall.EINTR {
					continue
				}
				logf("file monitor stopped: %v", err)
				return
			}
			now := time.Now().UTC()
			for off := 0; off+syscall.SizeofInotifyEvent <= n; {
				ev := (*syscall.InotifyEvent)(unsafe.Pointer(&buf[off]))
				nameLen := int(ev.Len)
				name := ""
				if nameLen > 0 {
					name = strings.TrimRight(string(buf[off+syscall.SizeofInotifyEvent:off+syscall.SizeofInotifyEvent+nameLen]), "\x00")
				}
				off += syscall.SizeofInotifyEvent + nameLen

				if ev.Mask&syscall.IN_Q_OVERFLOW != 0 {
					sink(model.Event{OccurredAt: now, Severity: model.SevWarning, Category: "file", Message: "Too many file changes at once; some file events were lost"})
					continue
				}
				dir, ok := dirs[int(ev.Wd)]
				if !ok {
					continue
				}
				if ev.Mask&syscall.IN_IGNORED != 0 || ev.Mask&(syscall.IN_DELETE_SELF|syscall.IN_MOVE_SELF) != 0 {
					delete(dirs, int(ev.Wd))
					continue
				}
				if name == "" {
					continue
				}
				full := filepath.Join(dir, name)
				isDir := ev.Mask&syscall.IN_ISDIR != 0
				switch {
				case ev.Mask&syscall.IN_CREATE != 0:
					proc.Handle(fsmon.Change{Action: fsmon.Created, Path: full, At: now})
					if isDir {
						// Watch the new folder, then report anything that landed in it before the
						// watch existed (a copy right after mkdir would otherwise be invisible).
						addTree(full)
						_ = filepath.WalkDir(full, func(p string, d fs.DirEntry, err error) error {
							if err == nil && p != full {
								proc.Handle(fsmon.Change{Action: fsmon.Created, Path: p, At: now})
							}
							return nil
						})
					}
				case ev.Mask&syscall.IN_CLOSE_WRITE != 0:
					proc.Handle(fsmon.Change{Action: fsmon.Modified, Path: full, At: now})
				case ev.Mask&syscall.IN_DELETE != 0:
					proc.Handle(fsmon.Change{Action: fsmon.Deleted, Path: full, At: now})
				case ev.Mask&syscall.IN_MOVED_FROM != 0:
					proc.Handle(fsmon.Change{Action: fsmon.RenamedOld, Path: full, At: now})
				case ev.Mask&syscall.IN_MOVED_TO != 0:
					if isDir {
						addTree(full)
					}
					proc.Handle(fsmon.Change{Action: fsmon.RenamedNew, Path: full, At: now})
				}
			}
		}
	}
}
