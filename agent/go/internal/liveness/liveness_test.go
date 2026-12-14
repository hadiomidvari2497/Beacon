package liveness

import (
	"path/filepath"
	"testing"
	"time"
)

func TestGapsAreReportedOnlyWhenLongAndDistinguishCleanStops(t *testing.T) {
	p := filepath.Join(t.TempDir(), "alive")
	now := time.Date(2026, 12, 12, 12, 0, 0, 0, time.UTC)

	if _, ok := Check(p, now); ok {
		t.Fatal("first run has no gap")
	}
	Touch(p, now.Add(-2*time.Minute))
	if _, ok := Check(p, now); ok {
		t.Fatal("a 2 minute restart is not a gap")
	}
	Touch(p, now.Add(-2*time.Hour))
	g, ok := Check(p, now)
	if !ok || g.Clean || g.To.Sub(g.From) != 2*time.Hour {
		t.Fatalf("crash gap: %+v %v", g, ok)
	}
	MarkStopped(p, now.Add(-30*time.Minute))
	g, ok = Check(p, now)
	if !ok || !g.Clean {
		t.Fatalf("clean stop: %+v %v", g, ok)
	}
}
