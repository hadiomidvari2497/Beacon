// Package fsmon turns raw file-system change notifications into meaningful file events:
// created, modified, deleted, renamed, moved and (inferred) copied.
package fsmon

import (
	"fmt"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"time"

	"beaconagent/internal/model"
)

// Action is a raw change reported by the operating system.
type Action int

const (
	Created Action = iota + 1
	Modified
	Deleted
	RenamedOld
	RenamedNew
)

// Change is one raw notification.
type Change struct {
	Action Action
	Path   string
	At     time.Time
}

// StatFunc reports a path's size and whether it is a directory.
type StatFunc func(path string) (size int64, isDir bool, err error)

// Processor correlates raw changes. It is safe for concurrent use.
type Processor struct {
	sink     model.Sink
	stat     StatFunc
	excludes []*regexp.Regexp

	mu         sync.Mutex
	pendingMod map[string]time.Time // debounce of Modified events
	renameFrom string
	renameAt   time.Time
	deleted    map[string]deletedFile // by lowercase base name
	known      map[string]knownFile   // by lowercase base name
}

type deletedFile struct {
	path string
	at   time.Time
}

type knownFile struct {
	path string
	size int64
	at   time.Time
}

const (
	debounce     = 1500 * time.Millisecond
	moveWindow   = 5 * time.Second
	copyWindow   = 10 * time.Minute
	maxTracked   = 5000
	minCopyBytes = 1
	renameWindow = 2 * time.Second
)

// NewProcessor creates a processor. excludes are case-insensitive globs where * matches anything.
func NewProcessor(sink model.Sink, stat StatFunc, excludes []string) *Processor {
	p := &Processor{
		sink:       sink,
		stat:       stat,
		pendingMod: map[string]time.Time{},
		deleted:    map[string]deletedFile{},
		known:      map[string]knownFile{},
	}
	for _, g := range excludes {
		if re := globToRegexp(g); re != nil {
			p.excludes = append(p.excludes, re)
		}
	}
	return p
}

func globToRegexp(glob string) *regexp.Regexp {
	var b strings.Builder
	b.WriteString("(?i)^")
	for _, r := range glob {
		if r == '*' {
			b.WriteString(".*")
		} else {
			b.WriteString(regexp.QuoteMeta(string(r)))
		}
	}
	b.WriteString("$")
	re, err := regexp.Compile(b.String())
	if err != nil {
		return nil
	}
	return re
}

// Excluded reports whether a path matches an exclusion glob.
func (p *Processor) Excluded(path string) bool {
	for _, re := range p.excludes {
		if re.MatchString(path) {
			return true
		}
	}
	return false
}

func base(path string) string {
	return strings.ToLower(filepath.Base(strings.ReplaceAll(path, `\`, "/")))
}

func dir(path string) string {
	i := strings.LastIndexAny(path, `\/`)
	if i < 0 {
		return ""
	}
	return strings.ToLower(path[:i])
}

func (p *Processor) emit(at time.Time, sev int, msg string, data map[string]any) {
	p.sink(model.Event{OccurredAt: at.UTC(), Severity: sev, Category: "file", Message: msg, Data: data})
}

// Handle processes one raw change.
func (p *Processor) Handle(c Change) {
	if p.Excluded(c.Path) {
		return
	}
	p.mu.Lock()
	defer p.mu.Unlock()

	switch c.Action {
	case Created:
		p.created(c)
	case Modified:
		if _, ok := p.pendingMod[c.Path]; !ok {
			p.pendingMod[c.Path] = c.At
		}
	case Deleted:
		delete(p.pendingMod, c.Path)
		p.deletedFile(c)
	case RenamedOld:
		p.renameFrom, p.renameAt = c.Path, c.At
	case RenamedNew:
		p.renamed(c)
	}
}

func (p *Processor) kind(path string) (kind string, size int64) {
	if p.stat == nil {
		return "File", -1
	}
	s, isDir, err := p.stat(path)
	if err != nil {
		return "File", -1
	}
	if isDir {
		return "Folder", 0
	}
	return "File", s
}

func (p *Processor) created(c Change) {
	kind, size := p.kind(c.Path)
	b := base(c.Path)

	if d, ok := p.deleted[b]; ok && c.At.Sub(d.at) <= moveWindow && !strings.EqualFold(d.path, c.Path) && kind == "File" {
		delete(p.deleted, b)
		p.emit(c.At, model.SevNotice, fmt.Sprintf("File moved: %s → %s", d.path, c.Path),
			map[string]any{"action": "move", "from": d.path, "path": c.Path, "size": size, "confidence": "inferred"})
		p.remember(b, c.Path, size, c.At)
		return
	}

	if kind == "File" && size >= minCopyBytes {
		if k, ok := p.known[b]; ok && k.size == size && !strings.EqualFold(k.path, c.Path) && c.At.Sub(k.at) <= copyWindow {
			p.emit(c.At, model.SevNotice, fmt.Sprintf("File copied (probable): %s → %s (%d bytes)", k.path, c.Path, size),
				map[string]any{"action": "copy", "from": k.path, "path": c.Path, "size": size, "confidence": "inferred"})
			p.remember(b, c.Path, size, c.At)
			return
		}
	}

	p.emit(c.At, model.SevInfo, fmt.Sprintf("%s created: %s%s", kind, c.Path, sizeText(size)),
		map[string]any{"action": "create", "kind": strings.ToLower(kind), "path": c.Path, "size": size})
	if kind == "File" {
		p.remember(b, c.Path, size, c.At)
	}
}

func sizeText(size int64) string {
	if size < 0 {
		return ""
	}
	return fmt.Sprintf(" (%d bytes)", size)
}

func (p *Processor) remember(b, path string, size int64, at time.Time) {
	if size < 0 {
		return
	}
	if len(p.known) >= maxTracked {
		oldest := ""
		var t time.Time
		for k, v := range p.known {
			if oldest == "" || v.at.Before(t) {
				oldest, t = k, v.at
			}
		}
		delete(p.known, oldest)
	}
	p.known[b] = knownFile{path: path, size: size, at: at}
}

func (p *Processor) deletedFile(c Change) {
	b := base(c.Path)
	if len(p.deleted) >= maxTracked {
		for k, v := range p.deleted {
			if c.At.Sub(v.at) > moveWindow {
				delete(p.deleted, k)
			}
		}
	}
	p.deleted[b] = deletedFile{path: c.Path, at: c.At}
	delete(p.known, b)
	p.emit(c.At, model.SevNotice, "Deleted: "+c.Path, map[string]any{"action": "delete", "path": c.Path})
}

func (p *Processor) renamed(c Change) {
	from := p.renameFrom
	p.renameFrom = ""
	if from == "" || c.At.Sub(p.renameAt) > renameWindow {
		p.created(c)
		return
	}
	verb := "renamed"
	if dir(from) != dir(c.Path) {
		verb = "moved"
	}
	_, size := p.kind(c.Path)
	p.emit(c.At, model.SevNotice, fmt.Sprintf("File %s: %s → %s", verb, from, c.Path),
		map[string]any{"action": map[string]string{"renamed": "rename", "moved": "move"}[verb], "from": from, "path": c.Path})
	p.remember(base(c.Path), c.Path, size, c.At)
}

// Flush emits debounced "modified" events whose bursts have settled. Call it about once a second.
func (p *Processor) Flush(now time.Time) {
	p.mu.Lock()
	defer p.mu.Unlock()
	for path, first := range p.pendingMod {
		if now.Sub(first) < debounce {
			continue
		}
		delete(p.pendingMod, path)
		kind, size := p.kind(path)
		if kind == "Folder" {
			continue
		}
		if size < 0 && p.stat != nil {
			continue // vanished before we could look; the delete event covers it
		}
		p.emit(now, model.SevInfo, fmt.Sprintf("File modified: %s%s", path, sizeText(size)),
			map[string]any{"action": "modify", "path": path, "size": size})
		p.remember(base(path), path, size, now)
	}
}
