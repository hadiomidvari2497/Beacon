//go:build windows

package collector

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"

	"beaconagent/internal/model"
)

// ---------- drives (USB sticks, optical media, network drives) ----------

var driveKinds = map[uint32]string{
	windows.DRIVE_REMOVABLE: "removable (USB/SD)",
	windows.DRIVE_CDROM:     "optical",
	windows.DRIVE_REMOTE:    "network",
	windows.DRIVE_FIXED:     "fixed disk",
}

func driveInfo(root string) (kind, label, fs string, serial uint32) {
	p, _ := windows.UTF16PtrFromString(root)
	kind = driveKinds[windows.GetDriveType(p)]
	var lbl [260]uint16
	var fsn [64]uint16
	var flags, maxComp uint32
	if err := windows.GetVolumeInformation(p, &lbl[0], 260, &serial, &maxComp, &flags, &fsn[0], 64); err == nil {
		label, fs = windows.UTF16ToString(lbl[:]), windows.UTF16ToString(fsn[:])
	}
	return
}

func driveSet() map[string]bool {
	mask, _ := windows.GetLogicalDrives()
	out := map[string]bool{}
	for i := 0; i < 26; i++ {
		if mask&(1<<uint(i)) != 0 {
			out[fmt.Sprintf("%c:\\", 'A'+i)] = true
		}
	}
	return out
}

// Drives reports drives being connected or removed. onAdd/onRemove let the file watcher follow
// removable drives so copies to and from a USB stick are visible.
func Drives(onAdd, onRemove func(root string)) func(context.Context, model.Sink) {
	return func(ctx context.Context, sink model.Sink) {
		known := driveSet()
		for root := range known {
			if kind, _, _, _ := driveInfo(root); kind == driveKinds[windows.DRIVE_REMOVABLE] && onAdd != nil {
				onAdd(root)
			}
		}
		t := time.NewTicker(3 * time.Second)
		defer t.Stop()
		for {
			select {
			case <-ctx.Done():
				return
			case <-t.C:
			}
			now := driveSet()
			for root := range now {
				if known[root] {
					continue
				}
				kind, label, fs, serial := driveInfo(root)
				if kind == "" {
					kind = "unknown"
				}
				sink(model.Event{Severity: model.SevNotice, Category: "usb",
					Message: fmt.Sprintf("Drive connected: %s [%s] label %q, %s", strings.TrimRight(root, `\`), kind, label, fs),
					Data:    map[string]any{"action": "drive_connected", "drive": root, "kind": kind, "label": label, "filesystem": fs, "volume_serial": fmt.Sprintf("%08X", serial)}})
				if kind == driveKinds[windows.DRIVE_REMOVABLE] && onAdd != nil {
					onAdd(root)
				}
			}
			for root := range known {
				if !now[root] {
					sink(model.Event{Severity: model.SevNotice, Category: "usb",
						Message: fmt.Sprintf("Drive removed: %s", strings.TrimRight(root, `\`)),
						Data:    map[string]any{"action": "drive_removed", "drive": root}})
					if onRemove != nil {
						onRemove(root)
					}
				}
			}
			known = now
		}
	}
}

// ---------- processes (fallback when Process Creation auditing is not active) ----------

type procInfo struct {
	pid, ppid uint32
	exe       string
}

func snapshot() map[uint32]procInfo {
	out := map[uint32]procInfo{}
	h, err := windows.CreateToolhelp32Snapshot(windows.TH32CS_SNAPPROCESS, 0)
	if err != nil {
		return out
	}
	defer windows.CloseHandle(h)
	var e windows.ProcessEntry32
	e.Size = uint32(unsafe.Sizeof(e))
	if windows.Process32First(h, &e) != nil {
		return out
	}
	for {
		out[e.ProcessID] = procInfo{pid: e.ProcessID, ppid: e.ParentProcessID, exe: windows.UTF16ToString(e.ExeFile[:])}
		if windows.Process32Next(h, &e) != nil {
			break
		}
	}
	return out
}

func processDetails(pid uint32) (path, user string) {
	h, err := windows.OpenProcess(windows.PROCESS_QUERY_LIMITED_INFORMATION, false, pid)
	if err != nil {
		return "", ""
	}
	defer windows.CloseHandle(h)
	var buf [1024]uint16
	n := uint32(len(buf))
	if windows.QueryFullProcessImageName(h, 0, &buf[0], &n) == nil {
		path = windows.UTF16ToString(buf[:n])
	}
	var tok windows.Token
	if windows.OpenProcessToken(h, windows.TOKEN_QUERY, &tok) == nil {
		defer tok.Close()
		if u, err := tok.GetTokenUser(); err == nil {
			if acct, dom, _, err := u.User.Sid.LookupAccount(""); err == nil {
				user = dom + `\` + acct
			}
		}
	}
	return
}

// Processes watches for process start/stop by diffing snapshots every two seconds. Very short-lived
// processes can be missed; enabling the "Process Creation" audit policy (done by the installer)
// gives complete coverage with command lines through the Security log.
func Processes() func(context.Context, model.Sink) {
	return func(ctx context.Context, sink model.Sink) {
		prev := snapshot()
		t := time.NewTicker(2 * time.Second)
		defer t.Stop()
		for {
			select {
			case <-ctx.Done():
				return
			case <-t.C:
			}
			cur := snapshot()
			for pid, p := range cur {
				if old, ok := prev[pid]; ok && old.exe == p.exe && old.ppid == p.ppid {
					continue
				}
				path, user := processDetails(pid)
				if path == "" {
					path = p.exe
				}
				parent := prev[p.ppid].exe
				if parent == "" {
					parent = cur[p.ppid].exe
				}
				sink(model.Event{Severity: model.SevInfo, Category: "process",
					Message: fmt.Sprintf("Process started: %s (pid %d) | parent: %s (pid %d) | user: %s", path, pid, parent, p.ppid, orUnknown(user)),
					Data:    map[string]any{"action": "start", "pid": pid, "ppid": p.ppid, "image": path, "parent_image": parent, "user": user}})
			}
			for pid, p := range prev {
				if cur[pid].exe == "" || cur[pid].exe != p.exe {
					sink(model.Event{Severity: model.SevDebug, Category: "process",
						Message: fmt.Sprintf("Process ended: %s (pid %d)", p.exe, pid),
						Data:    map[string]any{"action": "stop", "pid": pid, "image": p.exe}})
				}
			}
			prev = cur
		}
	}
}

func orUnknown(s string) string {
	if s == "" {
		return "unknown"
	}
	return s
}

// ---------- which folders to watch ----------

// DefaultWatchPaths returns the personal folders of every local user profile.
func DefaultWatchPaths() []string {
	sub := []string{"Desktop", "Documents", "Downloads", "Pictures", "Videos", "Music"}
	usersDir := filepath.Join(os.Getenv("SystemDrive")+`\`, "Users")
	entries, err := os.ReadDir(usersDir)
	if err != nil {
		return nil
	}
	skip := map[string]bool{"default": true, "default user": true, "all users": true, "public": false, "defaultuser0": true}
	var out []string
	for _, e := range entries {
		if !e.IsDir() || skip[strings.ToLower(e.Name())] {
			continue
		}
		for _, s := range sub {
			p := filepath.Join(usersDir, e.Name(), s)
			if st, err := os.Stat(p); err == nil && st.IsDir() {
				out = append(out, p)
			}
		}
	}
	return out
}
