//go:build windows

package collector

import (
	"context"
	"fmt"
	"os"
	"strings"
	"sync"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"

	"beaconagent/internal/fsmon"
	"beaconagent/internal/model"
)

// FileWatcher watches folder trees with ReadDirectoryChangesW and feeds fsmon.Processor.
// Roots can be added and removed at runtime (for example when a USB drive is plugged in).
type FileWatcher struct {
	proc  *fsmon.Processor
	sink  model.Sink
	logf  func(string, ...any)
	mu    sync.Mutex
	roots map[string]*rootWatch
	ctx   context.Context
}

type rootWatch struct {
	handle windows.Handle
	stop   chan struct{}
}

// NewFileWatcher creates a watcher; call Run to start it.
func NewFileWatcher(sink model.Sink, excludes []string, logf func(string, ...any)) *FileWatcher {
	stat := func(p string) (int64, bool, error) {
		fi, err := os.Stat(p)
		if err != nil {
			return 0, false, err
		}
		return fi.Size(), fi.IsDir(), nil
	}
	return &FileWatcher{
		proc:  fsmon.NewProcessor(sink, stat, excludes),
		sink:  sink,
		logf:  logf,
		roots: map[string]*rootWatch{},
	}
}

// SetContext must be called before AddRoot; roots stop when ctx ends.
func (w *FileWatcher) SetContext(ctx context.Context) {
	w.mu.Lock()
	w.ctx = ctx
	w.mu.Unlock()
}

// Run flushes debounced events until ctx ends, then stops every watch.
func (w *FileWatcher) Run(ctx context.Context) {
	t := time.NewTicker(time.Second)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			w.mu.Lock()
			for _, r := range w.roots {
				closeRoot(r)
			}
			w.roots = map[string]*rootWatch{}
			w.mu.Unlock()
			return
		case now := <-t.C:
			w.proc.Flush(now)
		}
	}
}

func closeRoot(r *rootWatch) {
	select {
	case <-r.stop:
	default:
		close(r.stop)
	}
	windows.CancelIoEx(r.handle, nil)
	windows.CloseHandle(r.handle)
}

// AddRoot starts watching a folder tree. Missing folders are ignored.
func (w *FileWatcher) AddRoot(path string) {
	w.mu.Lock()
	defer w.mu.Unlock()
	key := strings.ToLower(path)
	if _, ok := w.roots[key]; ok || w.ctx == nil || w.ctx.Err() != nil {
		return
	}
	p, err := windows.UTF16PtrFromString(path)
	if err != nil {
		return
	}
	h, err := windows.CreateFile(p, windows.FILE_LIST_DIRECTORY,
		windows.FILE_SHARE_READ|windows.FILE_SHARE_WRITE|windows.FILE_SHARE_DELETE, nil,
		windows.OPEN_EXISTING, windows.FILE_FLAG_BACKUP_SEMANTICS, 0)
	if err != nil {
		return
	}
	r := &rootWatch{handle: h, stop: make(chan struct{})}
	w.roots[key] = r
	go w.loop(path, key, r)
	w.logf("watching %s", path)
}

// RemoveRoot stops watching a folder tree.
func (w *FileWatcher) RemoveRoot(path string) {
	w.mu.Lock()
	defer w.mu.Unlock()
	key := strings.ToLower(path)
	if r, ok := w.roots[key]; ok {
		closeRoot(r)
		delete(w.roots, key)
	}
}

const notifyMask = windows.FILE_NOTIFY_CHANGE_FILE_NAME | windows.FILE_NOTIFY_CHANGE_DIR_NAME |
	windows.FILE_NOTIFY_CHANGE_SIZE | windows.FILE_NOTIFY_CHANGE_LAST_WRITE

func (w *FileWatcher) loop(root, key string, r *rootWatch) {
	buf := make([]uint64, 8192) // 64 KiB, 8-byte aligned as the API requires
	base := strings.TrimRight(root, `\`)
	for {
		var n uint32
		err := windows.ReadDirectoryChanges(r.handle, (*byte)(unsafe.Pointer(&buf[0])), uint32(len(buf)*8), true, notifyMask, &n, nil, 0)
		select {
		case <-r.stop:
			return
		default:
		}
		if err != nil {
			w.logf("watch of %s ended: %v", root, err)
			w.mu.Lock()
			if cur, ok := w.roots[key]; ok && cur == r {
				delete(w.roots, key)
			}
			w.mu.Unlock()
			windows.CloseHandle(r.handle)
			return
		}
		now := time.Now().UTC()
		if n == 0 {
			w.sink(model.Event{OccurredAt: now, Severity: model.SevWarning, Category: "file",
				Message: fmt.Sprintf("Too many changes at once under %s; some file events were lost", root)})
			continue
		}
		offset := uint32(0)
		for {
			info := (*windows.FileNotifyInformation)(unsafe.Pointer(uintptr(unsafe.Pointer(&buf[0])) + uintptr(offset)))
			nameLen := info.FileNameLength / 2
			name := windows.UTF16ToString(unsafe.Slice(&info.FileName, nameLen))
			if act := mapAction(info.Action); act != 0 {
				w.proc.Handle(fsmon.Change{Action: act, Path: base + `\` + name, At: now})
			}
			if info.NextEntryOffset == 0 {
				break
			}
			offset += info.NextEntryOffset
		}
	}
}

func mapAction(a uint32) fsmon.Action {
	switch a {
	case windows.FILE_ACTION_ADDED:
		return fsmon.Created
	case windows.FILE_ACTION_REMOVED:
		return fsmon.Deleted
	case windows.FILE_ACTION_MODIFIED:
		return fsmon.Modified
	case windows.FILE_ACTION_RENAMED_OLD_NAME:
		return fsmon.RenamedOld
	case windows.FILE_ACTION_RENAMED_NEW_NAME:
		return fsmon.RenamedNew
	}
	return 0
}
