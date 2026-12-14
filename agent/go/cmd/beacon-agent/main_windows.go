//go:build windows

// beacon-agent is the Beacon endpoint agent for Windows. It runs as a visible Windows service
// named "Beacon Agent" and forwards system activity to a Beacon server over HTTPS.
package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"log"
	"os"
	"os/signal"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"golang.org/x/sys/windows"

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
	if platform.IsService() {
		setupLog()
		if err := platform.RunService(runAgent); err != nil {
			log.Printf("service failed: %v", err)
			os.Exit(exitSystem)
		}
		return
	}
	if len(os.Args) < 2 {
		usage()
		os.Exit(exitUsage)
	}
	switch os.Args[1] {
	case "install":
		os.Exit(cmdInstall(os.Args[2:]))
	case "uninstall":
		os.Exit(cmdUninstall(os.Args[2:]))
	case "test-server":
		os.Exit(cmdTestServer(os.Args[2:]))
	case "status":
		os.Exit(cmdStatus())
	case "diagnose":
		os.Exit(cmdDiagnose())
	case "run":
		ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt)
		defer stop()
		log.SetFlags(log.LstdFlags)
		runAgent(ctx)
	case "version", "--version", "-v":
		fmt.Println("Beacon Agent", version)
	default:
		usage()
		os.Exit(exitUsage)
	}
}

func usage() {
	fmt.Println(`Beacon Agent ` + version + `

  beacon-agent install --server ADDRESS [--pin SHA256] [--audit=true|false]
  beacon-agent test-server --server ADDRESS [--pin SHA256]
  beacon-agent uninstall [--keep-data]
  beacon-agent status
  beacon-agent diagnose       check every log channel and the Windows audit policy
  beacon-agent run            run in the foreground (for troubleshooting)
  beacon-agent version`)
}

func configPath() string { return filepath.Join(platform.DataDir(), "agent.json") }

// ---------- logging ----------

func setupLog() {
	dir := platform.DataDir()
	_ = os.MkdirAll(dir, 0o700)
	path := filepath.Join(dir, "agent.log")
	if st, err := os.Stat(path); err == nil && st.Size() > 5<<20 {
		_ = os.Remove(path + ".1")
		_ = os.Rename(path, path+".1")
	}
	f, err := os.OpenFile(path, os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o600)
	if err == nil {
		log.SetOutput(f)
	} else {
		log.SetOutput(io.Discard)
	}
	log.SetFlags(log.LstdFlags | log.LUTC)
}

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
	// Read the previous run's marker now: the liveness collector below overwrites it.
	previousGap, hadGap := liveness.Check(alivePath, time.Now())

	var collectors []agent.Collector
	collectors = append(collectors, func(ctx context.Context, sink model.Sink) {
		sink(model.Event{Severity: model.SevNotice, Category: "agent",
			Message: fmt.Sprintf("Beacon Agent %s started on %s (%s)", version, platform.Hostname(), platform.OSVersion()),
			Data:    map[string]any{"action": "agent_start", "version": version}})
		if hadGap {
			reportDowntime(previousGap, sink)
		}
		if cfg.AuditEnforce {
			go auditGuard(ctx, hs, sink)
		} else {
			reportAuditPolicy(sink, hs)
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
	collectors = append(collectors, collector.EventLog(cfg.EffectiveChannels(), platform.DataDir(), logf, hs))

	if config.On(cfg.FileMonitor) {
		collectors = append(collectors, fileCollector(cfg, logf))
	}
	if config.On(cfg.NetworkMonitor) {
		collectors = append(collectors, collector.Network(logf))
	}
	if config.On(cfg.ProcessMonitor) && !cfg.ProcessAudit {
		collectors = append(collectors, collector.Processes())
	}

	a := agent.New(agent.Options{Client: client, DeviceID: cfg.DeviceID, Spool: sp, Logf: logf, Collectors: collectors, Health: hs.Snapshot})
	log.Printf("Beacon Agent %s running; server %s, device %d", version, cfg.ServerURL, cfg.DeviceID)
	a.Run(ctx)
	log.Printf("Beacon Agent stopped")
}

// reportAuditPolicy tells the server which Windows audit categories are really on, because a
// category that is off silently produces no events (for example no "failed sign-in" records).
func reportAuditPolicy(sink model.Sink, hs *health.Store) {
	settings := platform.AuditSummary()
	if len(settings) == 0 {
		return
	}
	policy := map[string]string{}
	var gaps []string
	for _, s := range settings {
		policy[s.Name] = s.Setting
		if (s.Name == "Logon" || s.Name == "Account Lockout") && platform.AuditLacksFailure(s.Setting) {
			gaps = append(gaps, s.Name+" failures")
		}
		if s.Name == "Process Creation" && platform.AuditOff(s.Setting) {
			gaps = append(gaps, "Process Creation")
		}
		if s.Name == "File System" && platform.AuditOff(s.Setting) {
			gaps = append(gaps, "File System (who deleted/created files)")
		}
	}
	sev, msg := model.SevInfo, "Windows audit policy check: all key categories are enabled"
	if len(gaps) > 0 {
		sev = model.SevWarning
		msg = "Windows audit policy check: NOT audited on this PC: " + strings.Join(gaps, ", ") + ". These events will be missing until auditing is enabled (re-run the installer with detailed auditing ticked)."
	}
	hs.Set("audit", policy)
	hs.Set("audit_gaps", gaps)
	sink(model.Event{Severity: sev, Category: "agent", Message: msg, Data: map[string]any{"action": "audit_check", "audit": policy}})
}

// fileCollector watches personal folders, follows removable drives and keeps folder auditing applied.
func fileCollector(cfg *config.Config, logf func(string, ...any)) agent.Collector {
	return func(ctx context.Context, sink model.Sink) {
		fw := collector.NewFileWatcher(sink, cfg.EffectiveExcludes(), logf)
		fw.SetContext(ctx)
		go fw.Run(ctx)

		add := func() {
			paths := cfg.WatchPaths
			if len(paths) == 0 {
				paths = collector.DefaultWatchPaths()
			}
			for _, p := range paths {
				fw.AddRoot(p)
			}
			if cfg.AuditFolders {
				go func(p []string) {
					for _, line := range platform.AuditFolders(p) {
						if strings.HasPrefix(line, "FAILED") {
							logf("%s", line)
						}
					}
				}(paths)
			}
		}
		add()
		if config.On(cfg.DriveMonitor) {
			go collector.Drives(fw.AddRoot, fw.RemoveRoot)(ctx, sink)
		}
		t := time.NewTicker(10 * time.Minute) // pick up new user profiles
		defer t.Stop()
		for {
			select {
			case <-ctx.Done():
				return
			case <-t.C:
				add()
			}
		}
	}
}

// ---------- commands ----------

func elevated() bool { return windows.GetCurrentProcessToken().IsElevated() }

func cmdInstall(args []string) int {
	_, server, pin, audit, _ := serverFlags("install", args)
	if !elevated() {
		fmt.Println("ERROR: run the installer as Administrator.")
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
		fmt.Println("WARNING: could not restrict permissions on", platform.DataDir(), "-", err)
	}

	cfg := &config.Config{}
	if existing, err := config.Load(configPath()); err == nil && existing.ServerURL == base && existing.TokenProtected != "" {
		cfg = existing // reinstall / upgrade: keep the device identity
		fmt.Println("Existing registration found; keeping it.")
	}
	cfg.ServerURL, cfg.TLSPinSHA256 = base, *pin

	if cfg.TokenProtected == "" {
		machineID, err := platform.MachineID()
		if err != nil {
			fmt.Println("ERROR: cannot read the machine identity:", err)
			return exitSystem
		}
		ctx, cancel := context.WithTimeout(context.Background(), time.Minute)
		res, err := transport.New(base, "", version, *pin).Enroll(ctx, transport.EnrollRequest{
			MachineID: machineID, Hostname: platform.Hostname(), Platform: "Windows",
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
		fmt.Println("Enabling Windows auditing...")
		report := platform.EnableAuditPolicy()
		for _, l := range report {
			fmt.Println("  " + l)
		}
		cfg.ProcessAudit = true
		for _, l := range report {
			if strings.HasPrefix(l, "FAILED") && strings.Contains(l, "Process Creation") {
				cfg.ProcessAudit = false
			}
		}
		cfg.AuditFolders = true
		cfg.AuditEnforce = true
	}

	if err := cfg.Save(configPath()); err != nil {
		fmt.Println("ERROR: cannot save the configuration:", err)
		return exitSystem
	}

	exe := filepath.Join(platform.InstallDir(), "beacon-agent.exe")
	if err := platform.CopySelf(exe); err != nil {
		fmt.Println("ERROR: cannot copy the agent:", err)
		return exitSystem
	}
	if err := platform.InstallService(exe); err != nil {
		fmt.Println("ERROR: cannot install the service:", err)
		return exitSystem
	}
	fmt.Println("OK: the Beacon Agent service is installed and running.")
	return exitOK
}

func cmdUninstall(args []string) int {
	_, _, _, _, keep := serverFlags("uninstall", args)
	if !elevated() {
		fmt.Println("ERROR: run as Administrator.")
		return exitNotElevated
	}
	if err := platform.RemoveService(); err != nil {
		fmt.Println("ERROR: cannot remove the service:", err)
		return exitSystem
	}
	if !*keep {
		for _, name := range []string{"spool", "bookmarks"} {
			_ = os.RemoveAll(filepath.Join(platform.DataDir(), name))
		}
		_ = os.Remove(configPath())
	}
	fmt.Println("OK: the Beacon Agent service was removed.")
	return exitOK
}

func cmdStatus() int {
	fmt.Println("Service:", platform.ServiceState())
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
	switch {
	case err == nil:
		fmt.Println("Approval:", st)
	default:
		fmt.Println("Server check failed:", err)
	}
	return exitOK
}

func cmdDiagnose() int {
	fmt.Println("Beacon Agent", version, "-", platform.OSVersion())
	fmt.Println("Service:", platform.ServiceState())
	cfg, err := config.Load(configPath())
	if err != nil {
		fmt.Println("Configuration: not found -", err)
		return exitOK
	}
	fmt.Println("Server:", cfg.ServerURL, "| device", cfg.DeviceID)
	cmdStatus()

	fmt.Println("\nEvent log channels (can this agent read them?):")
	for _, ch := range cfg.EffectiveChannels() {
		if err := collector.CheckChannel(ch); err != nil {
			fmt.Printf("  FAIL  %s: %v\n", ch, err)
		} else {
			fmt.Printf("  ok    %s\n", ch)
		}
	}

	fmt.Println("\nWhat the running service has actually read (updated every 30 s):")
	if updated, chans, err := collector.LoadStats(platform.DataDir()); err != nil {
		fmt.Println("  no statistics yet - the service is not running, or was just started:", err)
	} else {
		fmt.Println("  last update:", updated)
		for _, c := range chans {
			last := c.LastEventAt
			if last == "" {
				last = "-"
			}
			extra := ""
			if c.Backfill {
				extra += " (read last 24h history)"
			}
			if c.Error != "" {
				extra += " error: " + c.Error
			}
			fmt.Printf("  %-12s read=%-6d parse_errors=%-3d last=%s  %s%s\n", c.State, c.Read, c.ParseErrors, last, c.Channel, extra)
		}
	}

	fmt.Println("\nEnd-to-end test (sends one test event to the server):")
	if token, err := platform.Unprotect(cfg.TokenProtected); err != nil {
		fmt.Println("  FAIL  token unreadable:", err)
	} else {
		ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
		err := transport.New(cfg.ServerURL, token, version, cfg.TLSPinSHA256).SendEvents(ctx, cfg.DeviceID, []model.Event{{
			OccurredAt: time.Now().UTC(), Severity: model.SevInfo, Category: "agent",
			Message: "Diagnostic test event sent by 'beacon-agent diagnose'",
			Data:    map[string]any{"action": "diagnose_test"},
		}})
		cancel()
		switch {
		case err == nil:
			fmt.Println("  ok    the server accepted the event - look for it in Log Explorer (category: agent)")
		case errors.Is(err, transport.ErrPending):
			fmt.Println("  WAIT  the device is not approved yet: approve it in the Beacon panel (Devices)")
		default:
			fmt.Println("  FAIL ", err)
		}
	}

	fmt.Println("\nWindows audit policy (what Windows is willing to write):")
	settings := platform.AuditSummary()
	if len(settings) == 0 {
		fmt.Println("  could not read (run as Administrator)")
	}
	for _, s := range settings {
		mark := "  ok   "
		if platform.AuditOff(s.Setting) {
			mark = "  OFF  "
		}
		fmt.Printf("%s%s: %s\n", mark, s.Name, s.Setting)
	}
	fmt.Println("\nIf 'Logon' does not include Failure, failed sign-ins are NOT recorded by Windows at all.")
	fmt.Println("Fix: run the installer again with detailed auditing ticked.")

	if raw, err := os.ReadFile(filepath.Join(platform.DataDir(), "agent.log")); err == nil {
		lines := strings.Split(strings.TrimSpace(string(raw)), "\n")
		if len(lines) > 15 {
			lines = lines[len(lines)-15:]
		}
		fmt.Println("\nLast log lines:")
		for _, l := range lines {
			fmt.Println("  " + l)
		}
	}
	return exitOK
}

// auditGuard keeps the Windows audit policy on. The first pass fixes what an earlier change broke;
// later passes report anyone switching it off again, which is itself a security signal.
func auditGuard(ctx context.Context, hs *health.Store, sink model.Sink) {
	first := true
	for {
		changed, summary := platform.EnforceAudit()
		hs.Set("audit", summary)
		var gaps []string
		for name, setting := range summary {
			if platform.AuditLacksFailure(setting) {
				gaps = append(gaps, name)
			}
		}
		sort.Strings(gaps)
		hs.Set("audit_gaps", gaps)
		hs.Set("audit_enforced_at", time.Now().UTC().Format(time.RFC3339))
		if len(changed) > 0 {
			msg := "Windows audit policy had been changed and Beacon switched it back on: "
			if first {
				msg = "Windows audit policy was not fully enabled at start-up; Beacon switched it on: "
			}
			sink(model.Event{Severity: model.SevWarning, Category: "agent", Message: msg + strings.Join(changed, "; "),
				Data: map[string]any{"action": "audit_restored", "changes": changed}})
		}
		first = false
		select {
		case <-ctx.Done():
			return
		case <-time.After(10 * time.Minute):
		}
	}
}
