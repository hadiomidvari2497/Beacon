package agent

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
	"time"
	"unicode/utf8"

	"beaconagent/internal/model"
	"beaconagent/internal/spool"
	"beaconagent/internal/transport"
)

func TestEventsWaitWhilePendingThenAreDelivered(t *testing.T) {
	var mu sync.Mutex
	approved := false
	var received []string
	mux := http.NewServeMux()
	mux.HandleFunc("/api/devices/3/heartbeat", func(w http.ResponseWriter, r *http.Request) {
		_ = json.NewEncoder(w).Encode(map[string]any{"enrollment_status": "x"})
	})
	mux.HandleFunc("/api/devices/3/events", func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		if !approved {
			w.WriteHeader(403)
			_ = json.NewEncoder(w).Encode(map[string]any{"status": "pending_approval"})
			return
		}
		var body struct {
			Events []model.Event `json:"events"`
		}
		_ = json.NewDecoder(r.Body).Decode(&body)
		for _, e := range body.Events {
			received = append(received, e.Message)
		}
		w.WriteHeader(202)
	})
	srv := httptest.NewServer(mux)
	defer srv.Close()

	sp, err := spool.Open(t.TempDir(), 1<<30)
	if err != nil {
		t.Fatal(err)
	}
	a := New(Options{
		Client:      transport.New(srv.URL, "tok", "test", ""),
		DeviceID:    3,
		Spool:       sp,
		Logf:        func(string, ...any) {},
		PendingWait: 100 * time.Millisecond,
		Collectors: []Collector{func(ctx context.Context, sink model.Sink) {
			sink(model.Event{Severity: 6, Category: "t", Message: "one"})
			sink(model.Event{Severity: 6, Category: "t", Message: "two"})
			<-ctx.Done()
		}},
	})
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { a.Run(ctx); close(done) }()

	time.Sleep(1500 * time.Millisecond) // written to the spool, refused while pending
	mu.Lock()
	if len(received) != 0 {
		t.Fatal("nothing may be stored before approval")
	}
	approved = true
	mu.Unlock()

	deadline := time.Now().Add(5 * time.Second)
	for time.Now().Before(deadline) {
		mu.Lock()
		n := len(received)
		mu.Unlock()
		if n == 2 {
			break
		}
		time.Sleep(50 * time.Millisecond)
	}
	cancel()
	<-done
	mu.Lock()
	defer mu.Unlock()
	if len(received) != 2 || received[0] != "one" || received[1] != "two" {
		t.Fatalf("received %v", received)
	}
}

func TestOneRejectedEventDoesNotDropItsNeighbours(t *testing.T) {
	var mu sync.Mutex
	var received []string
	mux := http.NewServeMux()
	mux.HandleFunc("/api/devices/3/heartbeat", func(w http.ResponseWriter, r *http.Request) {
		_ = json.NewEncoder(w).Encode(map[string]any{})
	})
	mux.HandleFunc("/api/devices/3/events", func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Events []model.Event `json:"events"`
		}
		_ = json.NewDecoder(r.Body).Decode(&body)
		for _, e := range body.Events {
			if e.Message == "BAD" {
				w.WriteHeader(422)
				_ = json.NewEncoder(w).Encode(map[string]any{"message": "invalid", "errors": map[string][]string{"events.2.message": {"is bad"}}})
				return
			}
		}
		mu.Lock()
		for _, e := range body.Events {
			received = append(received, e.Message)
		}
		mu.Unlock()
		w.WriteHeader(202)
	})
	srv := httptest.NewServer(mux)
	defer srv.Close()

	sp, _ := spool.Open(t.TempDir(), 1<<30)
	a := New(Options{
		Client: transport.New(srv.URL, "tok", "test", ""), DeviceID: 3, Spool: sp, Logf: func(string, ...any) {},
		Collectors: []Collector{func(ctx context.Context, sink model.Sink) {
			for _, m := range []string{"a", "b", "BAD", "d", "e"} {
				sink(model.Event{Severity: 6, Category: "t", Message: m})
			}
			<-ctx.Done()
		}},
	})
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { a.Run(ctx); close(done) }()
	deadline := time.Now().Add(6 * time.Second)
	for time.Now().Before(deadline) {
		mu.Lock()
		n := len(received)
		mu.Unlock()
		if n >= 5 { // 4 good events + the agent's own "rejected" notice
			break
		}
		time.Sleep(50 * time.Millisecond)
	}
	cancel()
	<-done
	mu.Lock()
	defer mu.Unlock()
	got := map[string]bool{}
	for _, m := range received {
		got[m] = true
	}
	for _, want := range []string{"a", "b", "d", "e"} {
		if !got[want] {
			t.Fatalf("event %q was lost; received %v", want, received)
		}
	}
	if got["BAD"] {
		t.Fatal("the rejected event must not be delivered")
	}
}

func TestSanitizeMakesEventsValid(t *testing.T) {
	e := sanitize(model.Event{Severity: 99, Message: "   ", Category: ""})
	if e.Message == "" || e.Category == "" || e.Severity != model.SevInfo {
		t.Fatalf("%+v", e)
	}
	long := sanitize(model.Event{Message: strings.Repeat("é", 9000), Category: "x"})
	if len(long.Message) > 7100 || !utf8.ValidString(long.Message) {
		t.Fatalf("bad truncation: %d bytes valid=%v", len(long.Message), utf8.ValidString(long.Message))
	}
}
