// Package agent runs the collect → spool → upload pipeline.
package agent

import (
	"context"
	"errors"
	"fmt"
	"log"
	"strings"
	"sync"
	"sync/atomic"
	"time"
	"unicode/utf8"

	"beaconagent/internal/model"
	"beaconagent/internal/spool"
	"beaconagent/internal/transport"
)

// Collector produces events until ctx is cancelled.
type Collector func(ctx context.Context, sink model.Sink)

// Options configures the pipeline.
type Options struct {
	Client      *transport.Client
	DeviceID    int64
	Spool       *spool.Spool
	Logf        func(format string, args ...any)
	BatchSize   int
	Heartbeat   time.Duration
	PendingWait time.Duration
	Collectors  []Collector
	// Health returns extra health values to include in each heartbeat (may be nil).
	Health func() map[string]any
}

// Agent moves events from collectors to the server.
type Agent struct {
	o            Options
	queue        chan model.Event
	dropped      atomic.Int64
	droppedTotal atomic.Int64
	wg           sync.WaitGroup
}

// New builds an agent with sensible defaults.
func New(o Options) *Agent {
	if o.BatchSize == 0 {
		o.BatchSize = 200
	}
	if o.Heartbeat == 0 {
		o.Heartbeat = time.Minute
	}
	if o.PendingWait == 0 {
		o.PendingWait = 20 * time.Second
	}
	if o.Logf == nil {
		o.Logf = log.Printf
	}
	return &Agent{o: o, queue: make(chan model.Event, 20000)}
}

// Sink is what collectors call. It never blocks: if the in-memory buffer is full the event is
// counted as dropped and reported later, so a slow disk cannot stall the whole machine.
func (a *Agent) Sink(e model.Event) {
	if e.OccurredAt.IsZero() {
		e.OccurredAt = time.Now().UTC()
	}
	e = sanitize(e)
	select {
	case a.queue <- e:
	default:
		a.dropped.Add(1)
		a.droppedTotal.Add(1)
	}
}

// Run blocks until ctx is cancelled and all goroutines have stopped.
func (a *Agent) Run(ctx context.Context) {
	for _, c := range a.o.Collectors {
		c := c
		a.wg.Add(1)
		go func() {
			defer a.wg.Done()
			defer func() {
				if r := recover(); r != nil {
					a.o.Logf("collector crashed: %v", r)
					a.Sink(model.Event{Severity: model.SevError, Category: "agent", Message: fmt.Sprintf("A collector crashed and stopped: %v", r)})
				}
			}()
			c(ctx, a.Sink)
		}()
	}
	a.wg.Add(2)
	go func() { defer a.wg.Done(); a.writer(ctx) }()
	go func() { defer a.wg.Done(); a.sender(ctx) }()
	a.wg.Wait()
}

func (a *Agent) writer(ctx context.Context) {
	ticker := time.NewTicker(time.Second)
	defer ticker.Stop()
	var buf []model.Event
	flush := func() {
		if d := a.dropped.Swap(0); d > 0 {
			buf = append(buf, model.Event{OccurredAt: time.Now().UTC(), Severity: model.SevWarning, Category: "agent",
				Message: fmt.Sprintf("%d events were dropped because the agent's memory buffer was full", d)})
		}
		if d := a.o.Spool.TakeDropped(); d > 0 {
			buf = append(buf, model.Event{OccurredAt: time.Now().UTC(), Severity: model.SevWarning, Category: "agent",
				Message: fmt.Sprintf("%d old events were discarded because the offline spool reached its size limit", d)})
		}
		if len(buf) == 0 {
			return
		}
		if err := a.o.Spool.Append(buf); err != nil {
			a.o.Logf("spool write failed: %v", err)
		}
		buf = buf[:0]
	}
	for {
		select {
		case e := <-a.queue:
			buf = append(buf, e)
			if len(buf) >= 500 {
				flush()
			}
		case <-ticker.C:
			flush()
		case <-ctx.Done():
			for {
				select {
				case e := <-a.queue:
					buf = append(buf, e)
				default:
					flush()
					return
				}
			}
		}
	}
}

func (a *Agent) sender(ctx context.Context) {
	backoff := time.Second
	lastBeat := time.Time{}
	sleep := func(d time.Duration) bool {
		t := time.NewTimer(d)
		defer t.Stop()
		select {
		case <-ctx.Done():
			return false
		case <-t.C:
			return true
		}
	}
	for ctx.Err() == nil {
		if time.Since(lastBeat) >= a.o.Heartbeat {
			lastBeat = time.Now()
			if _, err := a.o.Client.Heartbeat(ctx, a.o.DeviceID, a.healthSnapshot()); err != nil && !errors.Is(err, context.Canceled) {
				a.o.Logf("heartbeat: %v", err)
			}
		}
		batch, err := a.o.Spool.Next(a.o.BatchSize)
		if err != nil {
			a.o.Logf("spool read failed: %v", err)
			if !sleep(5 * time.Second) {
				return
			}
			continue
		}
		if batch == nil {
			if !sleep(time.Second) {
				return
			}
			continue
		}
		err = a.o.Client.SendEvents(ctx, a.o.DeviceID, batch.Events)
		var rejected *transport.RejectedError
		if errors.As(err, &rejected) {
			// One bad event must not discard its 199 neighbours: find and drop only the offender(s).
			err = a.isolate(ctx, batch.Events, rejected)
			rejected = nil
		}
		switch {
		case err == nil:
			a.o.Spool.Ack(batch)
			backoff = time.Second
		case errors.Is(err, transport.ErrPending):
			if !sleep(a.o.PendingWait) { // events stay safely in the spool until an operator approves the device
				return
			}
		case errors.Is(err, transport.ErrUnauthorized):
			a.o.Logf("server rejected the agent token; retrying in 5 minutes (was the device removed or its token rotated?)")
			if !sleep(5 * time.Minute) {
				return
			}
		case errors.Is(err, context.Canceled):
			return
		default:
			a.o.Logf("upload failed (will retry): %v", err)
			if !sleep(backoff) {
				return
			}
			if backoff < 2*time.Minute {
				backoff *= 2
			}
		}
	}
}

const maxMessageBytes = 7000

// sanitize makes sure an event can never fail the server's validation by itself.
func sanitize(e model.Event) model.Event {
	if strings.TrimSpace(e.Message) == "" {
		e.Message = "(no message)"
	}
	if len(e.Message) > maxMessageBytes {
		cut := maxMessageBytes
		for cut > 0 && !utf8.RuneStart(e.Message[cut]) {
			cut--
		}
		e.Message = e.Message[:cut] + "…[truncated]"
	}
	if e.Category == "" {
		e.Category = "eventlog"
	}
	if len(e.Category) > 40 {
		e.Category = e.Category[:40]
	}
	if e.Severity < 0 || e.Severity > 7 {
		e.Severity = model.SevInfo
	}
	return e
}

// isolate re-sends a rejected batch in halves until the events the server refuses are found.
// Those are dropped (and reported); everything else is delivered. A non-nil error means a
// transient failure: the caller retries the whole batch later.
func (a *Agent) isolate(ctx context.Context, events []model.Event, first *transport.RejectedError) error {
	if len(events) == 1 {
		a.o.Logf("dropping an event the server rejects: %v | %s", first, events[0].Message)
		a.Sink(model.Event{Severity: model.SevWarning, Category: "agent",
			Message: fmt.Sprintf("The server rejected one event (%s) and it was skipped: %s", first.Message, truncate(events[0].Message, 200)),
			Data:    map[string]any{"action": "event_rejected", "category": events[0].Category}})
		return nil
	}
	mid := len(events) / 2
	for _, half := range [][]model.Event{events[:mid], events[mid:]} {
		err := a.o.Client.SendEvents(ctx, a.o.DeviceID, half)
		var rejected *transport.RejectedError
		if errors.As(err, &rejected) {
			err = a.isolate(ctx, half, rejected)
		}
		if err != nil {
			return err
		}
	}
	return nil
}

func truncate(s string, n int) string {
	if len(s) <= n {
		return s
	}
	return s[:n] + "…"
}

// healthSnapshot is what each heartbeat reports about the agent itself.
func (a *Agent) healthSnapshot() map[string]any {
	h := map[string]any{}
	if a.o.Health != nil {
		for k, v := range a.o.Health() {
			h[k] = v
		}
	}
	h["spool_bytes"] = a.o.Spool.Backlog()
	h["queued_in_memory"] = len(a.queue)
	h["dropped_total"] = a.droppedTotal.Load()
	return h
}
