package transport

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"beaconagent/internal/model"
)

func TestNormalizeServer(t *testing.T) {
	cases := map[string]string{
		"beacon.example.com":          "https://beacon.example.com",
		"10.0.0.5:8443":               "https://10.0.0.5:8443",
		"http://192.168.1.10/":        "http://192.168.1.10",
		"https://b.example.com/app/x": "https://b.example.com",
	}
	for in, want := range cases {
		got, err := NormalizeServer(in)
		if err != nil || got != want {
			t.Errorf("%q => %q, %v (want %q)", in, got, err, want)
		}
	}
	for _, bad := range []string{"", "  ", "ftp://x", "http://"} {
		if _, err := NormalizeServer(bad); err == nil {
			t.Errorf("%q should be rejected", bad)
		}
	}
}

func TestEnrollHeartbeatAndSend(t *testing.T) {
	var gotToken string
	mux := http.NewServeMux()
	mux.HandleFunc("/api/agent/enroll", func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(201)
		_ = json.NewEncoder(w).Encode(map[string]any{"device_id": 7, "device_uuid": "u", "agent_token": "tok", "enrollment_status": "pending"})
	})
	mux.HandleFunc("/api/devices/7/heartbeat", func(w http.ResponseWriter, r *http.Request) {
		gotToken = r.Header.Get("X-Beacon-Agent-Token")
		_ = json.NewEncoder(w).Encode(map[string]any{"enrollment_status": "approved"})
	})
	pending := true
	mux.HandleFunc("/api/devices/7/events", func(w http.ResponseWriter, r *http.Request) {
		if pending {
			w.WriteHeader(403)
			_ = json.NewEncoder(w).Encode(map[string]any{"status": "pending_approval"})
			return
		}
		w.WriteHeader(202)
	})
	srv := httptest.NewServer(mux)
	defer srv.Close()

	c := New(srv.URL, "", "1.0.0", "")
	res, err := c.Enroll(context.Background(), EnrollRequest{MachineID: "M-12345678", Hostname: "h"})
	if err != nil || res.DeviceID != 7 || res.AgentToken != "tok" {
		t.Fatalf("enroll: %+v %v", res, err)
	}

	c.Token = res.AgentToken
	st, err := c.Heartbeat(context.Background(), 7, map[string]any{"spool_bytes": 0})
	if err != nil || st != "approved" || gotToken != "tok" {
		t.Fatalf("heartbeat: %q %v token=%q", st, err, gotToken)
	}

	ev := []model.Event{{OccurredAt: time.Now(), Severity: 6, Category: "x", Message: "m"}}
	if err := c.SendEvents(context.Background(), 7, ev); err != ErrPending {
		t.Fatalf("expected ErrPending, got %v", err)
	}
	pending = false
	if err := c.SendEvents(context.Background(), 7, ev); err != nil {
		t.Fatalf("send: %v", err)
	}
}

func TestPinAcceptsCommonFingerprintFormats(t *testing.T) {
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(200) }))
	defer srv.Close()
	sum := sha256.Sum256(srv.Certificate().Raw)
	hexFP := hex.EncodeToString(sum[:])
	var colon []string
	for i := 0; i < len(hexFP); i += 2 {
		colon = append(colon, strings.ToUpper(hexFP[i:i+2]))
	}
	for _, pin := range []string{hexFP, "sha256:" + hexFP, "SHA256:" + strings.Join(colon, ":"), " " + strings.Join(colon, ":") + " "} {
		c := New(srv.URL, "", "t", pin)
		if _, err := c.http.Get(srv.URL); err != nil {
			t.Errorf("pin %q was refused: %v", pin, err)
		}
	}
	if _, err := New(srv.URL, "", "t", strings.Repeat("0", 64)).http.Get(srv.URL); err == nil {
		t.Error("a wrong pin must be refused")
	}
}
