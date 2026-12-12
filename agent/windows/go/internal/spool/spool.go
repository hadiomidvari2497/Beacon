// Package spool is a small durable FIFO of events on disk, so nothing is lost while the
// server is unreachable or the device is waiting for approval. Delivery is at-least-once.
package spool

import (
	"bufio"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"

	"beaconagent/internal/model"
)

const segmentLimit = 1 << 20 // rotate segments at ~1 MiB

// Spool stores events as JSON lines in numbered segment files.
type Spool struct {
	dir      string
	maxBytes int64

	mu      sync.Mutex
	current *os.File
	curSeq  int
	curSize int64
	// read position: first unread line (0-based) of segment readSeq
	readSeq  int
	readLine int
	dropped  int64
}

// Batch is a group of events read from the spool; call Ack after the server accepted it.
type Batch struct {
	Events   []model.Event
	endSeq   int
	endLine  int
	finished bool // the batch reached the end of a closed segment
}

// Open creates the spool directory and resumes from the saved cursor.
func Open(dir string, maxBytes int64) (*Spool, error) {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, err
	}
	s := &Spool{dir: dir, maxBytes: maxBytes}
	seqs, err := s.segments()
	if err != nil {
		return nil, err
	}
	if len(seqs) > 0 {
		s.curSeq = seqs[len(seqs)-1] + 1
		s.readSeq = seqs[0]
	} else {
		s.curSeq = 1
		s.readSeq = 1
	}
	if b, err := os.ReadFile(filepath.Join(dir, "cursor")); err == nil {
		var seq, line int
		if _, err := fmt.Sscanf(strings.TrimSpace(string(b)), "%d %d", &seq, &line); err == nil && seq >= s.readSeq {
			s.readSeq, s.readLine = seq, line
		}
	}
	return s, nil
}

func (s *Spool) segPath(seq int) string {
	return filepath.Join(s.dir, fmt.Sprintf("seg-%08d.jsonl", seq))
}

func (s *Spool) segments() ([]int, error) {
	entries, err := os.ReadDir(s.dir)
	if err != nil {
		return nil, err
	}
	var seqs []int
	for _, e := range entries {
		n := e.Name()
		if strings.HasPrefix(n, "seg-") && strings.HasSuffix(n, ".jsonl") {
			if v, err := strconv.Atoi(n[4 : len(n)-6]); err == nil {
				seqs = append(seqs, v)
			}
		}
	}
	sort.Ints(seqs)
	return seqs, nil
}

// Append durably stores events.
func (s *Spool) Append(events []model.Event) error {
	if len(events) == 0 {
		return nil
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	for _, ev := range events {
		line, err := json.Marshal(ev)
		if err != nil {
			continue
		}
		if s.current == nil || s.curSize >= segmentLimit {
			if err := s.rotateLocked(); err != nil {
				return err
			}
		}
		n, err := s.current.Write(append(line, '\n'))
		if err != nil {
			return err
		}
		s.curSize += int64(n)
	}
	return s.enforceLimitLocked()
}

func (s *Spool) rotateLocked() error {
	if s.current != nil {
		_ = s.current.Close()
		s.current = nil
		s.curSeq++
	}
	f, err := os.OpenFile(s.segPath(s.curSeq), os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o600)
	if err != nil {
		return err
	}
	st, _ := f.Stat()
	s.current, s.curSize = f, 0
	if st != nil {
		s.curSize = st.Size()
	}
	return nil
}

// enforceLimitLocked drops the oldest segments when the spool exceeds its size budget.
func (s *Spool) enforceLimitLocked() error {
	seqs, err := s.segments()
	if err != nil {
		return err
	}
	var total int64
	sizes := map[int]int64{}
	for _, q := range seqs {
		if st, err := os.Stat(s.segPath(q)); err == nil {
			sizes[q] = st.Size()
			total += st.Size()
		}
	}
	for _, q := range seqs {
		if total <= s.maxBytes || q == s.curSeq {
			break
		}
		lines := countLines(s.segPath(q))
		if q >= s.readSeq {
			if q == s.readSeq {
				lines -= s.readLine
			}
			s.dropped += int64(lines)
		}
		_ = os.Remove(s.segPath(q))
		total -= sizes[q]
		if s.readSeq <= q {
			s.readSeq, s.readLine = q+1, 0
		}
	}
	return nil
}

func countLines(path string) int {
	f, err := os.Open(path)
	if err != nil {
		return 0
	}
	defer f.Close()
	n := 0
	sc := bufio.NewScanner(f)
	sc.Buffer(make([]byte, 64*1024), 16*1024*1024)
	for sc.Scan() {
		n++
	}
	return n
}

// TakeDropped returns how many events were discarded because of the size limit since last call.
func (s *Spool) TakeDropped() int64 {
	s.mu.Lock()
	defer s.mu.Unlock()
	d := s.dropped
	s.dropped = 0
	return d
}

// Next returns up to max events from the front of the spool without removing them.
// It returns nil when the spool is empty.
func (s *Spool) Next(max int) (*Batch, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	for {
		seqs, err := s.segments()
		if err != nil {
			return nil, err
		}
		var seq int
		found := false
		for _, q := range seqs {
			if q >= s.readSeq {
				seq, found = q, true
				break
			}
		}
		if !found {
			return nil, nil
		}
		if seq != s.readSeq {
			s.readSeq, s.readLine = seq, 0
		}
		f, err := os.Open(s.segPath(seq))
		if err != nil {
			return nil, err
		}
		sc := bufio.NewScanner(f)
		sc.Buffer(make([]byte, 64*1024), 16*1024*1024)
		line := 0
		var events []model.Event
		for sc.Scan() {
			if line >= s.readLine && len(events) < max {
				var ev model.Event
				if json.Unmarshal(sc.Bytes(), &ev) == nil {
					events = append(events, ev)
				}
			}
			line++
			if len(events) >= max && line > s.readLine+max+8 {
				break
			}
		}
		f.Close()
		consumed := s.readLine
		// count how many lines the batch spans (including unparsable ones that were skipped)
		end := s.readLine
		got := 0
		f2, _ := os.Open(s.segPath(seq))
		if f2 != nil {
			sc2 := bufio.NewScanner(f2)
			sc2.Buffer(make([]byte, 64*1024), 16*1024*1024)
			i := 0
			for sc2.Scan() {
				if i >= consumed && got < len(events) {
					end = i + 1
					var ev model.Event
					if json.Unmarshal(sc2.Bytes(), &ev) == nil {
						got++
					}
				}
				i++
			}
			f2.Close()
		}
		closed := seq != s.curSeq || s.current == nil
		total := countLines(s.segPath(seq))
		if len(events) == 0 {
			if closed && seq < s.curSeq {
				_ = os.Remove(s.segPath(seq))
				s.readSeq, s.readLine = seq+1, 0
				s.saveCursorLocked()
				continue
			}
			return nil, nil
		}
		return &Batch{Events: events, endSeq: seq, endLine: end, finished: closed && end >= total}, nil
	}
}

// Ack marks a batch as delivered.
func (s *Spool) Ack(b *Batch) {
	if b == nil {
		return
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	s.readSeq, s.readLine = b.endSeq, b.endLine
	if b.finished && b.endSeq < s.curSeq {
		_ = os.Remove(s.segPath(b.endSeq))
		s.readSeq, s.readLine = b.endSeq+1, 0
	}
	s.saveCursorLocked()
}

func (s *Spool) saveCursorLocked() {
	_ = os.WriteFile(filepath.Join(s.dir, "cursor"), []byte(fmt.Sprintf("%d %d", s.readSeq, s.readLine)), 0o600)
}

// Close flushes and closes the current segment.
func (s *Spool) Close() error {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.current != nil {
		err := s.current.Close()
		s.current = nil
		return err
	}
	return nil
}

// Backlog returns how many bytes of spooled segments exist on disk (roughly: events waiting to
// be delivered, plus the unacknowledged part of the current segment).
func (s *Spool) Backlog() int64 {
	s.mu.Lock()
	defer s.mu.Unlock()
	seqs, err := s.segments()
	if err != nil {
		return 0
	}
	var total int64
	for _, q := range seqs {
		if st, err := os.Stat(s.segPath(q)); err == nil {
			total += st.Size()
		}
	}
	return total
}
