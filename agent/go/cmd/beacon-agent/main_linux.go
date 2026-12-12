//go:build linux

// beacon-agent is the Beacon endpoint agent for Linux. It runs as a systemd (or OpenRC/SysV)
// service named "beacon-agent" and forwards system activity to a Beacon server over HTTPS.
package main

import (
	"context"
	"flag"
	"fmt"
	"log"
	"os"
	"os/exec"
	"os/signal"
	"path/filepath"
	"sort"
	"strings"
	"syscall"
	"time"

	"beaconagent/internal/agent"
	"beaconagent/internal/collector"
	"beaconagent/internal/config"
	"beaconagent/internal/health"
	"beaconagent/internal/liveness"
	"beaconagent/internal/model"
	"beaconagent/internal/platform"
	"beaconagent/internal/spool"
	"beaconagent/internal/transport"
)

func main() {
	if len(os.Args) < 2 {
		usage()
		os.Exit(exitUsage)
	}
	switch os.Args[1] {
	case "setup":
		os.Exit(cmdSetup(os.Args[2:]))
	case "uninstall":
		os.Exit(cmdUninstall(os.Args[2:]))
	case "test-server":
		os.Exit(cmdTestServer(os.Args[2:]))
	case "status":
		os.Exit(cmdStatus())
	case "diagnose":
		os.Exit(cmdDiagnose())
	case "run":
		ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
		defer stop()
		log.SetFlags(log.LUTC | log.LstdFlags)
		runAgent(ctx)
	case "version", "--version", "-v":
		fmt.Println("Beacon Agent", version)
	default:
		usage()
		os.Exit(exitUsage)
	}
}

func usage() {
	fmt.Println(`Beacon Agent ` + version + ` (Linux)

  beacon-agent setup --server ADDRESS [--pin SHA256] [--audit=true|false]
                     register this computer and write the configuration
  beacon-agent setup --server ADDRESS --device-id ID --token-file FILE
                     use a device that was already created in Beacon
  beacon-agent test-server --server ADDRESS [--pin SHA256]
  beacon-agent uninstall [--keep-data]
  beacon-agent status
  beacon-agent diagnose       check log sources, auditd and the connection
  beacon-agent run            run in the foreground (this is what the service runs)
  beacon-agent version

The service itself is installed by install.sh.`)
}

func configPath() string { return platform.ConfigPath() }

func elevated() bool { return os.Geteuid() == 0 }

// ---------- the agent itself ----------

func runAgent(ctx context.Context) {
	cfg, err := config.Load(configPath())
	if err != nil {
		log.Printf("cannot load configuration: %v", err)
		return
	}
	token, err := platform.Unprotect(cfg.TokenProtected)
	if err != nil {
		log.Printf("cannot read the stored agent token: %v", err)
		return
	}
	sp, err := spool.Open(filepath.Join(platform.DataDir(), "spool"), 256<<20)
	if err != nil {
		log.Printf("cannot open the spool: %v", err)
		return
	}
	defer sp.Close()

	client := transport.New(cfg.ServerURL, token, version, cfg.TLSPinSHA256)
	logf := log.Printf
	hs := health.New()
	hs.Set("started_at", time.Now().UTC().Format(time.RFC3339))
	alivePath := filepath.Join(platform.DataDir(), "alive")
	previousGap, hadGap := liveness.Check(alivePath, time.Now())

	// Is the audit subsystem able to tell us who ran which program?
	auditState := platform.CheckAudit()
	hs.Set("audit_gaps", auditState.Gaps())

	var collectors []agent.Collector
	collectors = append(collectors, func(ctx context.Context, sink model.Sink) {
		sink(model.Event{Severity: model.SevNotice, Category: "agent",
			Message: fmt.Sprintf("Beacon Agent %s started on %s (%s)", version, platform.Hostname(), platform.OSVersion()),
			Data:    map[string]any{"action": "agent_start", "version": version}})
		if hadGap {
			reportDowntime(previousGap, sink)
		}
		if gaps := auditState.Gaps(); len(gaps) > 0 && !cfg.AuditEnforce {
			sink(model.Event{Severity: model.SevWarning, Category: "agent",
				Message: "Audit check: " + strings.Join(gaps, "; ") + ". Who ran which program and who owns file changes will be missing until auditd is set up (re-run install.sh with --audit)."})
		}
		if cfg.AuditEnforce {
			go auditGuard(ctx, hs, sink)
		}
	})
	collectors = append(collectors, func(ctx context.Context, _ model.Sink) {
		t := time.NewTicker(time.Minute)
		defer t.Stop()
		for {
			liveness.Touch(alivePath, time.Now())
			select {
			case <-ctx.Done():
				liveness.MarkStopped(alivePath, time.Now())
				return
			case <-t.C:
			}
		}
	})
	collectors = append(collectors, collector.Logs(platform.DataDir(), hs, logf))
	if _, err := os.Stat(collector.AuditLogPath); err == nil {
		collectors = append(collectors, collector.Audit(platform.DataDir(), hs, logf))
	}
	if config.On(cfg.FileMonitor) {
		collectors = append(collectors, collector.Files(existing(cfg.EffectiveLinuxWatchPaths()), cfg.EffectiveLinuxExcludes(), hs, logf))
	}
	if config.On(cfg.NetworkMonitor) {
		collectors = append(collectors, collector.Network(logf))
	}
	if config.On(cfg.ProcessMonitor) && !auditState.ExecRule {
		collectors = append(collectors, collector.Processes())
	}

	a := agent.New(agent.Options{Client: client, DeviceID: cfg.DeviceID, Spool: sp, Logf: logf, Collectors: collectors, Health: hs.Snapshot})
	log.Printf("Beacon Agent %s running; server %s, device %d", version, cfg.ServerURL, cfg.DeviceID)
	a.Run(ctx)
	log.Printf("Beacon Agent stopped")
}

func existing(paths []string) []string {
	var out []string
	for _, p := range paths {
		if st, err := os.Stat(p); err == nil && st.IsDir() {
			out = append(out, p)
		}
	}
	return out
}

// auditGuard keeps Beacon's audit rules loaded and reports anyone who removes them.
func auditGuard(ctx context.Context, hs *health.Store, sink model.Sink) {
	first := true
	for {
		repaired, st := platform.EnforceAudit()
		hs.Set("audit", map[string]any{"installed": st.Installed, "enabled": st.Enabled, "exec_rule": st.ExecRule, "file_rule": st.FileRule})
		hs.Set("audit_gaps", st.Gaps())
		hs.Set("audit_enforced_at", time.Now().UTC().Format(time.RFC3339))
		if len(repaired) > 0 {
			msg := "The audit configuration had been changed and Beacon restored it (was: %s)"
			if first {
				msg = "The audit configuration was incomplete at start-up and Beacon repaired it (was: %s)"
			}
			sink(model.Event{Severity: model.SevWarning, Category: "agent", Message: fmt.Sprintf(msg, strings.Join(repaired, "; ")),
				Data: map[string]any{"action": "audit_restored", "changes": repaired}})
		}
		first = false
		select {
		case <-ctx.Done():
			return
		case <-time.After(10 * time.Minute):
		}
	}
}

// ---------- commands ----------

func cmdSetup(args []string) int {
	fs := flag.NewFlagSet("setup", flag.ContinueOnError)
	server := fs.String("server", "", "Beacon server address, e.g. beacon.example.com")
	pin := fs.String("pin", "", "SHA-256 fingerprint of a self-signed server certificate to trust")
	audit := fs.Bool("audit", true, "install auditd rules (who ran which program, who changed sensitive files)")
	deviceID := fs.Int64("device-id", 0, "use a device that already exists in Beacon (with --token-file)")
	tokenFile := fs.String("token-file", "", "file holding that device's agent token (deleted after reading)")
	if err := fs.Parse(args); err != nil {
		return exitUsage
	}
	if !elevated() {
		fmt.Println("ERROR: run as root (for example with sudo).")
		return exitNotElevated
	}
	base, err := transport.NormalizeServer(*server)
	if err != nil {
		fmt.Println("ERROR:", err)
		return exitUsage
	}
	if code := probe(base, *pin); code != exitOK {
		return code
	}
	if err := platform.SecureDataDir(); err != nil {
		fmt.Println("ERROR: cannot prepare", platform.DataDir(), "-", err)
		return exitSystem
	}

	cfg := &config.Config{}
	if existing, err := config.Load(configPath()); err == nil && existing.ServerURL == base && existing.TokenProtected != "" {
		cfg = existing
		fmt.Println("Existing registration found; keeping it.")
	}
	cfg.ServerURL, cfg.TLSPinSHA256 = base, *pin

	switch {
	case *deviceID > 0 && *tokenFile != "": // an explicit identity wins over a previous registration
		raw, err := os.ReadFile(*tokenFile)
		if err != nil || strings.TrimSpace(string(raw)) == "" {
			fmt.Println("ERROR: cannot read the token file")
			return exitUsage
		}
		protected, _ := platform.Protect(strings.TrimSpace(string(raw)))
		id, _ := platform.MachineID()
		cfg.DeviceID, cfg.MachineID, cfg.TokenProtected = *deviceID, id, protected
		_ = os.Remove(*tokenFile)
		fmt.Println("Using the existing Beacon device", *deviceID)
	case cfg.TokenProtected != "":
	default:
		machineID, err := platform.MachineID()
		if err != nil {
			fmt.Println("ERROR: cannot read the machine identity:", err)
			return exitSystem
		}
		ctx, cancel := context.WithTimeout(context.Background(), time.Minute)
		res, err := transport.New(base, "", version, *pin).Enroll(ctx, transport.EnrollRequest{
			MachineID: machineID, Hostname: platform.Hostname(), Platform: "Linux",
			OSVersion: platform.OSVersion(), AgentVersion: version,
		})
		cancel()
		if err != nil {
			fmt.Println("ERROR:", err)
			return exitEnroll
		}
		protected, err := platform.Protect(res.AgentToken)
		if err != nil {
			fmt.Println("ERROR: cannot protect the agent token:", err)
			return exitSystem
		}
		cfg.DeviceID, cfg.DeviceUUID, cfg.MachineID, cfg.TokenProtected = res.DeviceID, res.DeviceUUID, machineID, protected
		fmt.Println("Registered this computer as device", res.DeviceID, "- waiting for approval in Beacon.")
	}

	if *audit {
		fmt.Println("Setting up auditd rules (who ran which program, who changed sensitive files)...")
		report, err := platform.EnsureAuditRules()
		for _, l := range report {
			fmt.Println("  " + l)
		}
		if err != nil {
			fmt.Println("  WARNING: auditing is not active; the agent will fall back to polling and cannot tell file owners.")
		}
		cfg.AuditEnforce = true
	}
	if err := cfg.Save(configPath()); err != nil {
		fmt.Println("ERROR: cannot save the configuration:", err)
		return exitSystem
	}
	fmt.Println("OK: configuration saved to", configPath())
	return exitOK
}

func cmdUninstall(args []string) int {
	_, _, _, _, keep := serverFlags("uninstall", args)
	if !elevated() {
		fmt.Println("ERROR: run as root.")
		return exitNotElevated
	}
	platform.RemoveAuditRules()
	if !*keep {
		_ = os.RemoveAll(platform.DataDir())
	}
	fmt.Println("OK: audit rules removed", map[bool]string{true: "(data kept).", false: "and data deleted."}[*keep])
	return exitOK
}

func serviceState() string {
	if _, err := exec.LookPath("systemctl"); err == nil {
		out, _ := platform.Run(10*time.Second, "systemctl", "is-active", "beacon-agent")
		return strings.TrimSpace(out)
	}
	if b, err := os.ReadFile("/var/run/beacon-agent.pid"); err == nil {
		return "pid file present (" + strings.TrimSpace(string(b)) + ")"
	}
	return "unknown"
}

func cmdStatus() int {
	fmt.Println("Service:", serviceState())
	cfg, err := config.Load(configPath())
	if err != nil {
		fmt.Println("Configuration: not found")
		return exitOK
	}
	fmt.Println("Server:", cfg.ServerURL)
	fmt.Println("Device ID:", cfg.DeviceID)
	token, err := platform.Unprotect(cfg.TokenProtected)
	if err != nil {
		fmt.Println("Token: unreadable")
		return exitOK
	}
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	st, err := transport.New(cfg.ServerURL, token, version, cfg.TLSPinSHA256).Heartbeat(ctx, cfg.DeviceID, nil)
	if err != nil {
		fmt.Println("Server check failed:", err)
		return exitOK
	}
	fmt.Println("Approval:", st)
	return exitOK
}

func cmdDiagnose() int {
	fmt.Println("Beacon Agent", version, "on", platform.OSVersion())
	fmt.Println("Running as root:", elevated())
	cmdStatus()

	fmt.Println("\nLog sources:")
	if _, err := exec.LookPath("journalctl"); err == nil {
		if st, err := os.Stat("/run/systemd/journal"); err == nil && st.IsDir() {
			fmt.Println("  systemd journal: OK")
		} else {
			fmt.Println("  journalctl exists but the journal is not running")
		}
	}
	for _, f := range []string{"/var/log/auth.log", "/var/log/secure", "/var/log/syslog", "/var/log/messages", collector.AuditLogPath} {
		if st, err := os.Stat(f); err == nil {
			fmt.Printf("  %s: present (%d bytes)\n", f, st.Size())
		}
	}

	fmt.Println("\nAudit (who ran which program):")
	st := platform.CheckAudit()
	fmt.Println("  installed:", st.Installed, " running:", st.Enabled, " exec rule:", st.ExecRule, " file rules:", st.FileRule)
	if gaps := st.Gaps(); len(gaps) > 0 {
		sort.Strings(gaps)
		fmt.Println("  PROBLEM:", strings.Join(gaps, "; "))
		fmt.Println("  Fix: sudo beacon-agent setup --server <address>   (or re-run install.sh)")
	}

	if b, err := os.ReadFile("/proc/sys/fs/inotify/max_user_watches"); err == nil {
		fmt.Println("\nFile monitoring: inotify watch limit", strings.TrimSpace(string(b)))
	}
	if _, err := exec.LookPath("journalctl"); err == nil {
		fmt.Println("\nLast agent log lines:")
		out, _ := platform.Run(10*time.Second, "journalctl", "-u", "beacon-agent", "-n", "15", "--no-pager")
		fmt.Print(out)
	}
	return exitOK
}
