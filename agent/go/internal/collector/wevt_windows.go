//go:build windows

// Package collector contains the Windows-specific data sources.
package collector

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"syscall"
	"unicode/utf16"
	"unsafe"

	"golang.org/x/sys/windows"

	"beaconagent/internal/eventfmt"
	"beaconagent/internal/health"
	"beaconagent/internal/model"
)

var (
	wevtapi               = windows.NewLazySystemDLL("wevtapi.dll")
	procEvtSubscribe      = wevtapi.NewProc("EvtSubscribe")
	procEvtNext           = wevtapi.NewProc("EvtNext")
	procEvtRender         = wevtapi.NewProc("EvtRender")
	procEvtClose          = wevtapi.NewProc("EvtClose")
	procEvtCreateBookmark = wevtapi.NewProc("EvtCreateBookmark")
	procEvtUpdateBookmark = wevtapi.NewProc("EvtUpdateBookmark")
)

const (
	evtSubscribeToFutureEvents     = 1
	evtSubscribeStartAfterBookmark = 3
	evtSubscribeStrict             = 0x10000
	evtRenderEventXML              = 1
	evtRenderBookmark              = 2
	errNoMoreItems                 = syscall.Errno(259)
	errTimeout                     = syscall.Errno(258)
	errInsufficientBuffer          = syscall.Errno(122)
	errChannelNotFound             = syscall.Errno(15007)
)

// securityNoise are high-volume Security events that add no value for an activity log.
const securityQuery = `*[System[(EventID != 4656 and EventID != 4658 and EventID != 4690 and EventID != 4703 and EventID != 5152 and EventID != 5154 and EventID != 5156 and EventID != 5157 and EventID != 5158 and EventID != 5447)]]`

// EventLog forwards the configured Windows Event Log channels. Each channel keeps a bookmark on
// disk, so after a restart or reboot it resumes exactly where it stopped.
func EventLog(channels []string, dataDir string, logf func(string, ...any), hs *health.Store) func(context.Context, model.Sink) {
	return func(ctx context.Context, sink model.Sink) {
		type result struct {
			channel string
			err     error // nil: subscribed and running
		}
		var stopMu sync.Mutex
		var stopped []string
		started := make(chan result, len(channels))
		done := make(chan struct{}, len(channels))
		for _, ch := range channels {
			go func(ch string) {
				defer func() { done <- struct{}{} }()
				reported := false
				ready := func() {
					if !reported {
						reported = true
						started <- result{channel: ch}
					}
				}
				if err := followChannel(ctx, ch, dataDir, sink, ready); err != nil {
					if !reported {
						reported = true
						started <- result{channel: ch, err: err}
					}
					logf("event log channel %q stopped: %v", ch, err)
					if !errors.Is(err, errChannelNotFound) && ctx.Err() == nil {
						stopMu.Lock()
						stopped = append(stopped, ch)
						hs.Set("channels_stopped", append([]string(nil), stopped...))
						stopMu.Unlock()
					}
					if !errors.Is(err, errChannelNotFound) && ctx.Err() == nil { // missing optional channels are normal
						sink(model.Event{Severity: model.SevWarning, Category: "agent",
							Message: fmt.Sprintf("Event log channel %q is not being collected: %v", ch, err)})
					}
				}
			}(ch)
		}

		// One self-check event: which channels are really being read.
		var active, missing, failed []string
		for range channels {
			r := <-started
			switch {
			case r.err == nil:
				active = append(active, r.channel)
			case errors.Is(r.err, errChannelNotFound):
				missing = append(missing, r.channel)
			default:
				failed = append(failed, fmt.Sprintf("%s (%v)", r.channel, r.err))
			}
		}
		hs.Set("channels_active", len(active))
		hs.Set("channels_not_present", missing)
		hs.Set("channels_failed", failed)
		sev := model.SevInfo
		if len(failed) > 0 {
			sev = model.SevWarning
		}
		sink(model.Event{Severity: sev, Category: "agent",
			Message: fmt.Sprintf("Event log self-check: %d channels active, %d not present on this PC, %d failed", len(active), len(missing), len(failed)),
			Data:    map[string]any{"action": "self_check", "active": active, "not_present": missing, "failed": failed}})

		for range channels {
			<-done
		}
	}
}

// CheckChannel tries to subscribe to a channel and reports why it cannot (used by "diagnose").
func CheckChannel(channel string) error {
	signal, err := windows.CreateEvent(nil, 0, 0, nil)
	if err != nil {
		return err
	}
	defer windows.CloseHandle(signal)
	query := "*"
	if strings.EqualFold(channel, "Security") {
		query = securityQuery
	}
	sub, err := subscribe(signal, channel, query, 0, evtSubscribeToFutureEvents)
	if err != nil {
		return err
	}
	evtClose(sub)
	return nil
}

func bookmarkPath(dataDir, channel string) string {
	safe := strings.Map(func(r rune) rune {
		if r == '/' || r == '\\' || r == ' ' || r == ':' {
			return '_'
		}
		return r
	}, channel)
	return filepath.Join(dataDir, "bookmarks", safe+".xml")
}

func followChannel(ctx context.Context, channel, dataDir string, sink model.Sink, ready func()) error {
	query := "*"
	if strings.EqualFold(channel, "Security") {
		query = securityQuery
	}
	signal, err := windows.CreateEvent(nil, 0, 0, nil)
	if err != nil {
		return err
	}
	defer windows.CloseHandle(signal)

	bmFile := bookmarkPath(dataDir, channel)
	_ = os.MkdirAll(filepath.Dir(bmFile), 0o700)

	bookmark, _ := createBookmark("")
	defer func() { evtClose(bookmark) }()

	// Resume after the saved position only when one exists. A first run follows new events only
	// (never replays years of history).
	var sub uintptr
	if saved, rerr := os.ReadFile(bmFile); rerr == nil && len(saved) > 0 {
		if b, berr := createBookmark(string(saved)); berr == nil {
			if s, serr := subscribe(signal, channel, query, b, evtSubscribeStartAfterBookmark|evtSubscribeStrict); serr == nil {
				evtClose(bookmark)
				bookmark, sub = b, s
			} else {
				evtClose(b) // stale bookmark (log cleared or rotated)
			}
		}
	}
	if sub == 0 {
		s, serr := subscribe(signal, channel, query, 0, evtSubscribeToFutureEvents)
		if serr != nil {
			return serr
		}
		sub = s
	}
	defer evtClose(sub)
	ready()

	handles := make([]uintptr, 64)
	for ctx.Err() == nil {
		if ev, _ := windows.WaitForSingleObject(signal, 1000); ev != windows.WAIT_OBJECT_0 {
			continue
		}
		for {
			var returned uint32
			r, _, e := procEvtNext.Call(sub, uintptr(len(handles)), uintptr(unsafe.Pointer(&handles[0])), 1000, 0, uintptr(unsafe.Pointer(&returned)))
			if r == 0 {
				if e == errNoMoreItems || e == errTimeout {
					break
				}
				return fmt.Errorf("EvtNext: %w", e)
			}
			for i := uint32(0); i < returned; i++ {
				if xmlText, err := renderXML(handles[i], evtRenderEventXML); err == nil {
					if ev, err := eventfmt.Parse(xmlText); err == nil {
						sink(ev)
					}
				}
				procEvtUpdateBookmark.Call(bookmark, handles[i])
				evtClose(handles[i])
			}
			if xmlText, err := renderXML(bookmark, evtRenderBookmark); err == nil {
				_ = os.WriteFile(bmFile, []byte(xmlText), 0o600)
			}
		}
	}
	return nil
}

func subscribe(signal windows.Handle, channel, query string, bookmark uintptr, flags uint32) (uintptr, error) {
	ch, err := windows.UTF16PtrFromString(channel)
	if err != nil {
		return 0, err
	}
	q, err := windows.UTF16PtrFromString(query)
	if err != nil {
		return 0, err
	}
	r, _, e := procEvtSubscribe.Call(0, uintptr(signal), uintptr(unsafe.Pointer(ch)), uintptr(unsafe.Pointer(q)), bookmark, 0, 0, uintptr(flags))
	if r == 0 {
		return 0, e
	}
	return r, nil
}

func createBookmark(xml string) (uintptr, error) {
	var p *uint16
	if xml != "" {
		var err error
		if p, err = windows.UTF16PtrFromString(xml); err != nil {
			return 0, err
		}
	}
	r, _, e := procEvtCreateBookmark.Call(uintptr(unsafe.Pointer(p)))
	if r == 0 {
		return 0, e
	}
	return r, nil
}

func evtClose(h uintptr) {
	if h != 0 {
		procEvtClose.Call(h)
	}
}

func renderXML(h uintptr, flags uint32) (string, error) {
	var used, props uint32
	r, _, e := procEvtRender.Call(0, h, uintptr(flags), 0, 0, uintptr(unsafe.Pointer(&used)), uintptr(unsafe.Pointer(&props)))
	if r == 0 && e != errInsufficientBuffer {
		return "", e
	}
	buf := make([]uint16, used/2+1)
	r, _, e = procEvtRender.Call(0, h, uintptr(flags), uintptr(used), uintptr(unsafe.Pointer(&buf[0])), uintptr(unsafe.Pointer(&used)), uintptr(unsafe.Pointer(&props)))
	if r == 0 {
		return "", e
	}
	return string(utf16.Decode(buf[:used/2])), nil
}
