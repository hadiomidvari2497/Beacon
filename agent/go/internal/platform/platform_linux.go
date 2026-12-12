//go:build linux

// Package platform holds the operating-system specific parts of the agent (Linux).
package platform

import (
	"bufio"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"time"
)

// DataDir holds the configuration, the offline spool and the read positions.
func DataDir() string { return "/var/lib/beacon-agent" }

// InstallDir holds the agent binary.
func InstallDir() string { return "/opt/beacon-agent" }

// ConfigPath is the agent configuration file.
func ConfigPath() string { return filepath.Join(DataDir(), "agent.json") }

const plainPrefix = "plain:"

// Protect stores the token as-is. Linux has no machine-bound key store equivalent to DPAPI, so
// the protection is the file mode: the configuration is root-only (0600) in a 0700 directory.
func Protect(plain string) (string, error) { return plainPrefix + plain, nil }

// Unprotect reverses Protect.
func Unprotect(encoded string) (string, error) {
	if !strings.HasPrefix(encoded, plainPrefix) {
		return "", errors.New("unrecognised token format")
	}
	return strings.TrimPrefix(encoded, plainPrefix), nil
}

// MachineID returns a stable identifier for this computer (systemd's machine-id, or one the
// agent generates once and keeps).
func MachineID() (string, error) {
	for _, p := range []string{"/etc/machine-id", "/var/lib/dbus/machine-id"} {
		if b, err := os.ReadFile(p); err == nil {
			if id := strings.TrimSpace(string(b)); len(id) >= 8 {
				return id, nil
			}
		}
	}
	own := filepath.Join(DataDir(), "machine-id")
	if b, err := os.ReadFile(own); err == nil && len(strings.TrimSpace(string(b))) >= 8 {
		return strings.TrimSpace(string(b)), nil
	}
	raw := make([]byte, 16)
	if _, err := rand.Read(raw); err != nil {
		return "", err
	}
	id := hex.EncodeToString(raw)
	if err := os.MkdirAll(DataDir(), 0o700); err != nil {
		return "", err
	}
	return id, os.WriteFile(own, []byte(id+"\n"), 0o600)
}

// OSVersion is a readable distribution and kernel description.
func OSVersion() string {
	name := "Linux"
	if f, err := os.Open("/etc/os-release"); err == nil {
		defer f.Close()
		sc := bufio.NewScanner(f)
		for sc.Scan() {
			if v, ok := strings.CutPrefix(sc.Text(), "PRETTY_NAME="); ok {
				name = strings.Trim(v, `"'`)
			}
		}
	}
	var u syscall.Utsname
	if syscall.Uname(&u) == nil {
		name += " (kernel " + cstr(u.Release[:]) + ")"
	}
	return name
}

func cstr(b []int8) string {
	var out []byte
	for _, c := range b {
		if c == 0 {
			break
		}
		out = append(out, byte(c))
	}
	return string(out)
}

// Hostname returns the computer name.
func Hostname() string {
	h, _ := os.Hostname()
	return h
}

// Run executes a command with a timeout and returns its combined output.
func Run(timeout time.Duration, name string, args ...string) (string, error) {
	cmd := exec.Command(name, args...)
	var out strings.Builder
	cmd.Stdout, cmd.Stderr = &out, &out
	if err := cmd.Start(); err != nil {
		return "", err
	}
	done := make(chan error, 1)
	go func() { done <- cmd.Wait() }()
	select {
	case err := <-done:
		return out.String(), err
	case <-time.After(timeout):
		_ = cmd.Process.Kill()
		return out.String(), fmt.Errorf("%s: timed out", name)
	}
}

// SecureDataDir creates the data directory readable by root only.
func SecureDataDir() error {
	if err := os.MkdirAll(DataDir(), 0o700); err != nil {
		return err
	}
	return os.Chmod(DataDir(), 0o700)
}

// CopySelf installs the running binary at dst (replacing a running copy safely).
func CopySelf(dst string) error {
	src, err := os.Executable()
	if err != nil {
		return err
	}
	if abs, _ := filepath.Abs(src); abs == dst {
		return nil
	}
	if err := os.MkdirAll(filepath.Dir(dst), 0o755); err != nil {
		return err
	}
	in, err := os.ReadFile(src)
	if err != nil {
		return err
	}
	tmp := dst + ".new"
	if err := os.WriteFile(tmp, in, 0o755); err != nil {
		return err
	}
	return os.Rename(tmp, dst) // rename works even while the old binary is running
}
