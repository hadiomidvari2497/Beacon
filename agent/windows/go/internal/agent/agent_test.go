package agent

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"sync"
	"testing"
	"time"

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
