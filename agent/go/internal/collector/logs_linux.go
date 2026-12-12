//go:build linux

package collector

import (
	"bufio"
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"

	"beaconagent/internal/health"
	"beaconagent/internal/linuxlog"
	"beaconagent/internal/model"
)

// classicLogFiles are read when the machine has no systemd journal.
var classicLogFiles = []string{"/var/log/auth.log", "/var/log/secure", "/var/log/syslog", "/var/log/messages"}

func emit(sink model.Sink, at time.Time, p linuxlog.Parsed) {
	sink(model.Event{OccurredAt: at, Severity: p.Severity, Category: p.Category, Message: p.Message, Data: p.Data})
}

// Logs forwards the system log: the systemd journal when there is one, otherwise the classic
// syslog files. Sign-ins, sudo and account changes are recognised and given structured fields.
func Logs(dataDir string, hs *health.Store, logf func(string, ...any)) func(context.Context, model.Sink) {
	return func(ctx context.Context, sink model.Sink) {
		if _, err := exec.LookPath("journalctl"); err == nil {
			if st, err := os.Stat("/run/systemd/journal"); err == nil && st.IsDir() {
				hs.Set("log_source", "journald")
				followJournal(ctx, dataDir, sink, hs, logf)
				return
			}
		}
		var files []string
		for _, f := range classicLogFiles {
			if _, err := os.Stat(f); err == nil {
				files = append(files, f)
			}
		}
		if len(files) == 0 {
			hs.Set("log_source", "none")
			sink(model.Event{Severity: model.SevWarning, Category: "agent",
				Message: "No system log found: there is no systemd journal and none of " + strings.Join(classicLogFiles, ", ") + " exists, so system and login events cannot be collected."})
			return
		}
		hs.Set("log_source", "files: "+strings.Join(files, ", "))
		done := make(chan struct{}, len(files))
		for _, f := range files {
			go func(f string) {
				defer func() { done <- struct{}{} }()
				followFile(ctx, f, filepath.Join(dataDir, "pos-"+filepath.Base(f)), func(line string) {
					e, ok := linuxlog.ParseSyslogLine(line, time.Now())
					if !ok {
						return
					}
					if p, ok := linuxlog.ToEvent(e); ok {
						emit(sink, e.At, p)
					}
				}, logf)
			}(f)
		}
		for range files {
			<-done
		}
	}
}

func followJournal(ctx context.Context, dataDir string, sink model.Sink, hs *health.Store, logf func(string, ...any)) {
	cursorPath := filepath.Join(dataDir, "journal.cursor")
	for ctx.Err() == nil {
		args := []string{"-o", "json", "-f", "--no-pager", "-p", "info"}
		cursor := ""
		if b, err := os.ReadFile(cursorPath); err == nil {
			cursor = strings.TrimSpace(string(b))
		}
		if cursor != "" {
			args = append(args, "--after-cursor="+cursor)
		} else {
			args = append(args, "-n", "0") // first run: do not replay the whole journal
		}
		cmd := exec.CommandContext(ctx, "journalctl", args...)
		out, err := cmd.StdoutPipe()
		if err == nil {
			err = cmd.Start()
		}
		if err != nil {
			logf("journalctl: %v", err)
			sleepCtx(ctx, 10*time.Second)
			continue
		}
		hs.Set("journal_running", true)
		sc := bufio.NewScanner(out)
		sc.Buffer(make([]byte, 1<<20), 4<<20)
		lastSave := time.Now()
		var lastCursor string
		save := func() {
			if lastCursor != "" {
				_ = os.WriteFile(cursorPath, []byte(lastCursor+"\n"), 0o600)
			}
			lastSave = time.Now()
		}
		for sc.Scan() {
			line := sc.Bytes()
			if e, err := linuxlog.ParseJournal(line); err == nil {
				if p, ok := linuxlog.ToEvent(e); ok {
					emit(sink, e.At, p)
				}
				if c := journalCursor(line); c != "" {
					lastCursor = c
				}
			}
			if time.Since(lastSave) > 5*time.Second {
				save()
			}
		}
		save()
		err = cmd.Wait()
		hs.Set("journal_running", false)
		if ctx.Err() != nil {
			return
		}
		logf("journalctl stopped (%v); restarting", err)
		if cursor != "" && time.Since(lastSave) < time.Minute && lastCursor == cursor {
			_ = os.Remove(cursorPath) // the saved position is gone from the journal; start fresh
			sink(model.Event{Severity: model.SevWarning, Category: "agent",
				Message: "The saved system-journal position was no longer valid, so some log entries may have been missed while the agent was off."})
		}
		sleepCtx(ctx, 5*time.Second)
	}
}

func journalCursor(line []byte) string {
	const k = `"__CURSOR":"`
	s := string(line)
	i := strings.Index(s, k)
	if i < 0 {
		return ""
	}
	rest := s[i+len(k):]
	if j := strings.IndexByte(rest, '"'); j > 0 {
		return rest[:j]
	}
	return ""
}
