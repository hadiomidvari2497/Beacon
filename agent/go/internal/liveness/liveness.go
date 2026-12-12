// Package liveness notices periods when the agent was not running. The agent cannot report its
// own death, so it leaves a marker file behind and the next start reports the gap.
package liveness

import (
	"fmt"
	"os"
	"strings"
	"time"
)

// MinGap is the shortest downtime worth reporting; restarts and upgrades are shorter.
const MinGap = 5 * time.Minute

// Gap describes a period the agent was down.
type Gap struct {
	From, To time.Time
	Clean    bool // the service was stopped normally (not a crash or power loss)
}

// Touch records that the agent is alive now.
func Touch(path string, now time.Time) { write(path, "alive", now) }

// MarkStopped records a normal shutdown.
func MarkStopped(path string, now time.Time) { write(path, "stopped", now) }

func write(path, state string, now time.Time) {
	_ = os.WriteFile(path, []byte(fmt.Sprintf("%s %s\n", state, now.UTC().Format(time.RFC3339))), 0o600)
}

// Check reads the marker left by the previous run. ok is true when it was down for at least MinGap.
func Check(path string, now time.Time) (Gap, bool) {
	b, err := os.ReadFile(path)
	if err != nil {
		return Gap{}, false // first run
	}
	f := strings.Fields(string(b))
	if len(f) != 2 {
		return Gap{}, false
	}
	t, err := time.Parse(time.RFC3339, f[1])
	if err != nil || now.Sub(t) < MinGap {
		return Gap{}, false
	}
	return Gap{From: t, To: now, Clean: f[0] == "stopped"}, true
}
