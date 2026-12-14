//go:build linux

package collector

import (
	"bufio"
	"context"
	"fmt"
	"io"
	"os"
	"strings"
	"syscall"
	"time"
)

// followFile reads a growing text file line by line, survives rotation and truncation, and
// remembers its position in statePath so a restart neither repeats nor skips lines. The very
// first time (no saved position) it starts at the end: history is not replayed.
func followFile(ctx context.Context, path, statePath string, handle func(line string), logf func(string, ...any)) {
	var f *os.File
	var ino uint64
	var offset int64
	var lastSave time.Time
	var pending strings.Builder
	var saved bool

	save := func() {
		if ino != 0 {
			_ = os.WriteFile(statePath, []byte(fmt.Sprintf("%d %d\n", ino, offset)), 0o600)
		}
		lastSave = time.Now()
	}
	defer func() {
		if f != nil {
			f.Close()
		}
		save()
	}()
	loadState := func() (uint64, int64, bool) {
		b, err := os.ReadFile(statePath)
		if err != nil {
			return 0, 0, false
		}
		var i uint64
		var o int64
		if _, err := fmt.Sscanf(strings.TrimSpace(string(b)), "%d %d", &i, &o); err != nil {
			return 0, 0, false
		}
		return i, o, true
	}

	var rd *bufio.Reader
	for ctx.Err() == nil {
		if f == nil {
			nf, err := os.Open(path)
			if err != nil {
				sleepCtx(ctx, 5*time.Second)
				continue
			}
			st, err := nf.Stat()
			if err != nil {
				nf.Close()
				sleepCtx(ctx, 5*time.Second)
				continue
			}
			ino = st.Sys().(*syscall.Stat_t).Ino
			switch si, so, ok := loadState(); {
			case ok && si == ino && so <= st.Size():
				offset = so // same file as before: continue where we stopped
			case ok:
				offset = 0 // the file was rotated while we were away: read the new one from the start
			case !saved:
				offset = st.Size() // first ever run: skip history
			}
			saved = true
			if _, err := nf.Seek(offset, io.SeekStart); err != nil {
				nf.Close()
				sleepCtx(ctx, 5*time.Second)
				continue
			}
			f, rd = nf, bufio.NewReaderSize(nf, 256<<10)
			pending.Reset()
			logf("following %s", path)
		}

		line, err := rd.ReadString('\n')
		offset += int64(len(line))
		if err == nil {
			pending.WriteString(line)
			handle(strings.TrimRight(pending.String(), "\r\n"))
			pending.Reset()
			if time.Since(lastSave) > 5*time.Second {
				save()
			}
			continue
		}
		pending.WriteString(line) // partial line: wait for the rest

		// End of data: has the file been rotated or truncated?
		if st, err := os.Stat(path); err != nil || st.Sys().(*syscall.Stat_t).Ino != ino || st.Size() < offset {
			f.Close()
			f = nil
			_ = os.Remove(statePath)
			offset = 0
			saved = true
			continue
		}
		if time.Since(lastSave) > 5*time.Second {
			save()
		}
		sleepCtx(ctx, 400*time.Millisecond)
	}
}

func sleepCtx(ctx context.Context, d time.Duration) {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
	case <-t.C:
	}
}
