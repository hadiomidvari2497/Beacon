// Package health keeps a small, thread-safe snapshot of how the agent is doing. Collectors fill
// it in; the heartbeat sends it to the server so a silent failure is visible in the panel.
package health

import "sync"

// Store holds named values. The zero value is not usable; use New. A nil *Store ignores writes.
type Store struct {
	mu sync.RWMutex
	m  map[string]any
}

func New() *Store { return &Store{m: map[string]any{}} }

// Set records a value under key (strings, numbers, slices and maps of those).
func (s *Store) Set(key string, v any) {
	if s == nil {
		return
	}
	s.mu.Lock()
	s.m[key] = v
	s.mu.Unlock()
}

// Snapshot returns a copy of the current values.
func (s *Store) Snapshot() map[string]any {
	out := map[string]any{}
	if s == nil {
		return out
	}
	s.mu.RLock()
	for k, v := range s.m {
		out[k] = v
	}
	s.mu.RUnlock()
	return out
}
