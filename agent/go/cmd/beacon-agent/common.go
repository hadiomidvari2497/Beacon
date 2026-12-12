//go:build windows || linux

package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"os"
	"strings"
	"time"

	"beaconagent/internal/liveness"
	"beaconagent/internal/model"
	"beaconagent/internal/transport"
)

// version is set at build time with -ldflags "-X main.version=...".
var version = "1.0.0"

// Exit codes understood by the installer.
const (
	exitOK          = 0
	exitUsage       = 2
	exitUnreachable = 10
	exitCert        = 20
	exitHTTPOnly    = 25
	exitEnroll      = 30
	exitSystem      = 40
	exitNotElevated = 50
)

func serverFlags(name string, args []string) (*flag.FlagSet, *string, *string, *bool, *bool) {
	fs := flag.NewFlagSet(name, flag.ContinueOnError)
	server := fs.String("server", "", "Beacon server address, e.g. beacon.example.com")
	pin := fs.String("pin", "", "SHA-256 fingerprint of a self-signed server certificate to trust")
	audit := fs.Bool("audit", true, "enable the operating system's audit policy so security events are recorded")
	keep := fs.Bool("keep-data", false, "keep configuration and spool when uninstalling")
	if err := fs.Parse(args); err != nil {
		os.Exit(exitUsage)
	}
	return fs, server, pin, audit, keep
}

func cmdTestServer(args []string) int {
	_, server, pin, _, _ := serverFlags("test-server", args)
	base, err := transport.NormalizeServer(*server)
	if err != nil {
		fmt.Println("ERROR:", err)
		return exitUsage
	}
	code := probe(base, *pin)
	// A bare address defaults to https. Many Beacon installs answer on plain http (port 80), so
	// when https cannot connect, check http and let the installer ask before using it.
	if code == exitUnreachable && !strings.Contains(*server, "://") && strings.HasPrefix(base, "https://") {
		plain := "http://" + strings.TrimPrefix(base, "https://")
		if probe(plain, "") == exitOK {
			fmt.Println("HTTP_FALLBACK=" + plain)
			return exitHTTPOnly
		}
	}
	return code
}

func probe(base, pin string) int {
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
	defer cancel()
	err := transport.New(base, "", version, pin).Health(ctx)
	var ce *transport.CertError
	switch {
	case err == nil:
		fmt.Println("OK: Beacon server reachable at", base)
		return exitOK
	case errors.As(err, &ce):
		fmt.Println("CERT_FINGERPRINT=" + ce.Fingerprint)
		fmt.Println("ERROR: the server's HTTPS certificate is not trusted by this computer.")
		return exitCert
	default:
		fmt.Println("ERROR:", err)
		return exitUnreachable
	}
}

func reportDowntime(gap liveness.Gap, sink model.Sink) {
	sev, why := model.SevWarning, "it stopped unexpectedly (crash, power loss or the process was killed)"
	if gap.Clean {
		sev, why = model.SevNotice, "the service was stopped"
	}
	sink(model.Event{Severity: sev, Category: "agent",
		Message: fmt.Sprintf("Beacon Agent was not running from %s to %s: %s. Nothing was recorded in that period.",
			gap.From.Local().Format("2006-01-02 15:04"), gap.To.Local().Format("2006-01-02 15:04"), why),
		Data: map[string]any{"action": "agent_gap", "from": gap.From.Format(time.RFC3339), "to": gap.To.Format(time.RFC3339), "clean": gap.Clean}})
}
