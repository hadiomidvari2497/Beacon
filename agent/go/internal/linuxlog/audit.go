package linuxlog

import (
	"encoding/hex"
	"fmt"
	"path"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

// Audit rule keys the agent installs; they tag the records it wants.
const (
	KeyExec = "beacon_exec"
	KeyFile = "beacon_file"
)

var (
	auditHead = regexp.MustCompile(`^type=(\S+) msg=audit\((\d+)\.(\d+):(\d+)\): ?(.*)$`)
	auditKV   = regexp.MustCompile(`(\w+)=("[^"]*"|\S*)`)
)

// Record is one line of the audit log.
type Record struct {
	Type   string
	Serial string
	At     time.Time
	Fields map[string]string
}

// ParseRecord reads one audit.log line.
func ParseRecord(line string) (Record, bool) {
	m := auditHead.FindStringSubmatch(strings.TrimSpace(line))
	if m == nil {
		return Record{}, false
	}
	sec, _ := strconv.ParseInt(m[2], 10, 64)
	ms, _ := strconv.ParseInt(m[3], 10, 64)
	r := Record{Type: m[1], Serial: m[4], At: time.Unix(sec, ms*int64(time.Millisecond)).UTC(), Fields: map[string]string{}}
	for _, kv := range auditKV.FindAllStringSubmatch(m[5], -1) {
		r.Fields[kv[1]] = unquote(kv[2])
	}
	return r, true
}

func unquote(s string) string { return strings.Trim(s, `"`) }

// decode turns auditd's hex-encoded strings (used when a value has spaces or control bytes) back
// into text. Quoted values are already text.
func decode(raw string, wasQuoted bool) string {
	if wasQuoted || len(raw)%2 != 0 || raw == "" {
		return raw
	}
	b, err := hex.DecodeString(raw)
	if err != nil {
		return raw
	}
	return strings.ReplaceAll(string(b), "\x00", " ")
}

// Assembler groups the records of one audit event (they share a serial number) and turns the
// ones tagged with Beacon's keys into events. Call Add for every record and Flush periodically.
type Assembler struct {
	pending map[string]*group
	lookup  func(uid string) string
}

type group struct {
	recs    []Record
	arrived time.Time // wall clock: audit timestamps can differ from ours
}

// NewAssembler returns an assembler; lookup maps a numeric user id to a name (may be nil).
func NewAssembler(lookup func(uid string) string) *Assembler {
	if lookup == nil {
		lookup = func(s string) string { return s }
	}
	return &Assembler{pending: map[string]*group{}, lookup: lookup}
}

// Timed is a recognised audit event with the time the kernel recorded it.
type Timed struct {
	Parsed
	At time.Time
}

// Add feeds one record and returns events for any group the record completed (type EOE).
func (a *Assembler) Add(r Record) []Timed {
	g := a.pending[r.Serial]
	if g == nil {
		g = &group{arrived: time.Now()}
		a.pending[r.Serial] = g
	}
	g.recs = append(g.recs, r)
	if r.Type == "EOE" {
		delete(a.pending, r.Serial)
		if p, ok := a.build(g.recs); ok {
			return []Timed{{p, g.first()}}
		}
	}
	return nil
}

// Flush emits groups that never received an EOE (older audit versions) once they are old enough.
func (a *Assembler) Flush(now time.Time, olderThan time.Duration) []Timed {
	var out []Timed
	serials := make([]string, 0, len(a.pending))
	for s := range a.pending {
		serials = append(serials, s)
	}
	sort.Strings(serials)
	for _, s := range serials {
		g := a.pending[s]
		if now.Sub(g.arrived) < olderThan {
			continue
		}
		delete(a.pending, s)
		if p, ok := a.build(g.recs); ok {
			out = append(out, Timed{p, g.first()})
		}
	}
	return out
}

func (g *group) first() time.Time {
	if len(g.recs) > 0 {
		return g.recs[0].At
	}
	return time.Now().UTC()
}

const auditUnset = "4294967295"

func (a *Assembler) user(uid string) string {
	if uid == "" || uid == auditUnset || uid == "-1" {
		return ""
	}
	return a.lookup(uid)
}

func (a *Assembler) build(recs []Record) (Parsed, bool) {
	var sc *Record
	var exec *Record
	var cwd string
	var paths []Record
	for i := range recs {
		switch recs[i].Type {
		case "SYSCALL":
			sc = &recs[i]
		case "EXECVE":
			exec = &recs[i]
		case "CWD":
			cwd = recs[i].Fields["cwd"]
		case "PATH":
			paths = append(paths, recs[i])
		}
	}
	if sc == nil {
		return Parsed{}, false
	}
	key := unquote(sc.Fields["key"])
	actor := a.user(sc.Fields["auid"])
	if actor == "" {
		actor = a.user(sc.Fields["uid"])
	}
	exe := unquote(sc.Fields["exe"])
	switch key {
	case KeyExec:
		if exec == nil {
			return Parsed{}, false
		}
		args := execArgs(exec.Fields)
		cmd := strings.Join(args, " ")
		if cmd == "" {
			cmd = exe
		}
		return Parsed{6, "process", fmt.Sprintf("%s ran: %s", orUnknown(actor), cmd), map[string]any{
			"activity": "process_start", "actor": actor, "image": exe, "command": cmd, "cwd": cwd,
			"pid": sc.Fields["pid"], "ppid": sc.Fields["ppid"], "euid_user": a.user(sc.Fields["euid"]),
		}}, true
	case KeyFile:
		return fileEvent(actor, exe, sc, paths)
	}
	return Parsed{}, false
}

func orUnknown(s string) string {
	if s == "" {
		return "A system process"
	}
	return s
}

func execArgs(f map[string]string) []string {
	n, _ := strconv.Atoi(f["argc"])
	var out []string
	for i := 0; i < n; i++ {
		raw, ok := f["a"+strconv.Itoa(i)]
		if !ok {
			break
		}
		out = append(out, decode(raw, false))
	}
	return out
}

// fileEvent describes what a process did to a watched file, using the nametype of the PATH record
// (CREATE, DELETE, NORMAL) so it does not depend on CPU architecture or system call numbers.
func fileEvent(actor, exe string, sc *Record, paths []Record) (Parsed, bool) {
	var verb, target string
	for _, p := range paths {
		name := decode(p.Fields["name"], strings.Contains(p.Fields["name"], "/"))
		nt := p.Fields["nametype"]
		switch nt {
		case "DELETE":
			verb, target = "deleted", name
		case "CREATE":
			if verb != "deleted" {
				verb, target = "created", name
			}
		case "NORMAL":
			if verb == "" {
				verb, target = "modified", name
			}
		}
	}
	if target == "" {
		return Parsed{}, false
	}
	if path.Base(exe) == "beacon-agent" {
		return Parsed{}, false
	}
	return Parsed{5, "file", fmt.Sprintf("%s %s %s (using %s)", orUnknown(actor), verb, target, path.Base(exe)), map[string]any{
		"activity": "file_access", "actor": actor, "path": target, "change": verb, "image": exe,
	}}, true
}
