package spool

import (
	"fmt"
	"testing"
	"time"

	"beaconagent/internal/model"
)

func ev(i int) model.Event {
	return model.Event{OccurredAt: time.Unix(int64(i), 0).UTC(), Severity: 6, Category: "t", Message: fmt.Sprintf("m%d", i)}
}

func TestFifoAckAndResume(t *testing.T) {
	dir := t.TempDir()
	s, err := Open(dir, 1<<30)
	if err != nil {
		t.Fatal(err)
	}
	var in []model.Event
	for i := 0; i < 10; i++ {
		in = append(in, ev(i))
	}
	if err := s.Append(in); err != nil {
		t.Fatal(err)
	}
	b, err := s.Next(4)
	if err != nil || b == nil || len(b.Events) != 4 || b.Events[0].Message != "m0" {
		t.Fatalf("first batch wrong: %+v %v", b, err)
	}
	// Not acked: the same events come back.
	again, _ := s.Next(4)
	if again.Events[0].Message != "m0" {
		t.Fatalf("unacked batch should repeat, got %s", again.Events[0].Message)
	}
	s.Ack(b)
	b2, _ := s.Next(100)
	if len(b2.Events) != 6 || b2.Events[0].Message != "m4" {
		t.Fatalf("second batch wrong: %d first=%s", len(b2.Events), b2.Events[0].Message)
	}
	s.Close()

	// Reopen: resumes after the acked position (m4 onwards still pending).
	s2, _ := Open(dir, 1<<30)
	b3, _ := s2.Next(100)
	if b3 == nil || b3.Events[0].Message != "m4" {
		t.Fatalf("resume wrong: %+v", b3)
	}
	s2.Ack(b3)
	if e, _ := s2.Next(10); e != nil {
		t.Fatalf("spool should be empty, got %d events", len(e.Events))
	}
}

func TestSizeLimitDropsOldest(t *testing.T) {
	dir := t.TempDir()
	s, _ := Open(dir, 3<<20)
	big := make([]model.Event, 0, 400)
	pad := make([]byte, 4000)
	for i := range pad {
		pad[i] = 'x'
	}
	for i := 0; i < 2000; i++ {
		e := ev(i)
		e.Message = string(pad)
		big = append(big, e)
		if len(big) == 400 {
			if err := s.Append(big); err != nil {
				t.Fatal(err)
			}
			big = big[:0]
		}
	}
	if s.TakeDropped() == 0 {
		t.Fatal("expected events to be dropped once the budget is exceeded")
	}
	if b, _ := s.Next(1); b == nil {
		t.Fatal("spool should still hold the newest events")
	}
}
