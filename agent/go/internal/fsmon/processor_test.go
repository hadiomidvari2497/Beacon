package fsmon

import (
	"strings"
	"testing"
	"time"

	"beaconagent/internal/model"
)

type rec struct{ events []model.Event }

func (r *rec) sink(e model.Event) { r.events = append(r.events, e) }
func (r *rec) last() model.Event  { return r.events[len(r.events)-1] }

func fixedStat(sizes map[string]int64) StatFunc {
	return func(p string) (int64, bool, error) {
		if s, ok := sizes[p]; ok {
			return s, false, nil
		}
		return 0, false, errNotFound
	}
}

type notFound struct{}

func (notFound) Error() string { return "not found" }

var errNotFound = notFound{}

var t0 = time.Date(2026, 12, 8, 9, 0, 0, 0, time.UTC)

func TestCreateDeleteAndExclusions(t *testing.T) {
	r := &rec{}
	p := NewProcessor(r.sink, fixedStat(map[string]int64{`C:\Users\a\Documents\x.docx`: 10}), []string{`*\~$*`, `*.tmp`})
	p.Handle(Change{Created, `C:\Users\a\Documents\x.docx`, t0})
	p.Handle(Change{Created, `C:\Users\a\Documents\~$x.docx`, t0})
	p.Handle(Change{Created, `C:\Users\a\Documents\foo.TMP`, t0})
	p.Handle(Change{Deleted, `C:\Users\a\Documents\x.docx`, t0.Add(time.Minute)})
	if len(r.events) != 2 {
		t.Fatalf("expected 2 events, got %d: %+v", len(r.events), r.events)
	}
	if !strings.HasPrefix(r.events[0].Message, `File created: C:\Users\a\Documents\x.docx (10 bytes)`) || r.events[1].Message != `Deleted: C:\Users\a\Documents\x.docx` {
		t.Fatalf("unexpected: %+v", r.events)
	}
}

func TestModifiedIsDebouncedIntoOneEvent(t *testing.T) {
	r := &rec{}
	path := `C:\Users\a\Documents\big.xlsx`
	p := NewProcessor(r.sink, fixedStat(map[string]int64{path: 500}), nil)
	for i := 0; i < 20; i++ {
		p.Handle(Change{Modified, path, t0.Add(time.Duration(i) * 50 * time.Millisecond)})
	}
	p.Flush(t0.Add(500 * time.Millisecond))
	if len(r.events) != 0 {
		t.Fatalf("burst should still be settling, got %d events", len(r.events))
	}
	p.Flush(t0.Add(3 * time.Second))
	if len(r.events) != 1 || !strings.HasPrefix(r.events[0].Message, "File modified:") {
		t.Fatalf("unexpected: %+v", r.events)
	}
}

func TestRenameAndMoveAcrossFolders(t *testing.T) {
	r := &rec{}
	p := NewProcessor(r.sink, fixedStat(map[string]int64{`C:\d\b.txt`: 5, `C:\e\b.txt`: 5}), nil)
	p.Handle(Change{RenamedOld, `C:\d\a.txt`, t0})
	p.Handle(Change{RenamedNew, `C:\d\b.txt`, t0})
	if r.last().Message != `File renamed: C:\d\a.txt → C:\d\b.txt` {
		t.Fatalf("got %s", r.last().Message)
	}
	p.Handle(Change{RenamedOld, `C:\d\b.txt`, t0.Add(time.Second)})
	p.Handle(Change{RenamedNew, `C:\e\b.txt`, t0.Add(time.Second)})
	if !strings.HasPrefix(r.last().Message, "File moved:") {
		t.Fatalf("got %s", r.last().Message)
	}
}

func TestDeleteThenCreateElsewhereIsAMove(t *testing.T) {
	r := &rec{}
	p := NewProcessor(r.sink, fixedStat(map[string]int64{`D:\usb\report.pdf`: 2048}), nil)
	p.Handle(Change{Deleted, `C:\Users\a\Documents\Report.pdf`, t0})
	p.Handle(Change{Created, `D:\usb\report.pdf`, t0.Add(time.Second)})
	if !strings.HasPrefix(r.last().Message, "File moved: C:\\Users\\a\\Documents\\Report.pdf → D:\\usb\\report.pdf") {
		t.Fatalf("got %s", r.last().Message)
	}
	if r.last().Data["confidence"] != "inferred" {
		t.Fatal("moves detected by correlation must be marked as inferred")
	}
}

func TestSameNameAndSizeAppearingElsewhereIsAProbableCopy(t *testing.T) {
	r := &rec{}
	p := NewProcessor(r.sink, fixedStat(map[string]int64{`C:\src\data.zip`: 9000, `E:\data.zip`: 9000}), nil)
	p.Handle(Change{Created, `C:\src\data.zip`, t0})
	p.Handle(Change{Created, `E:\data.zip`, t0.Add(time.Minute)})
	if !strings.HasPrefix(r.last().Message, `File copied (probable): C:\src\data.zip → E:\data.zip`) {
		t.Fatalf("got %s", r.last().Message)
	}
}

func TestDifferentSizeIsNotACopy(t *testing.T) {
	r := &rec{}
	p := NewProcessor(r.sink, fixedStat(map[string]int64{`C:\src\data.zip`: 9000, `E:\data.zip`: 1}), nil)
	p.Handle(Change{Created, `C:\src\data.zip`, t0})
	p.Handle(Change{Created, `E:\data.zip`, t0.Add(time.Minute)})
	if strings.Contains(r.last().Message, "copied") {
		t.Fatalf("should not claim a copy: %s", r.last().Message)
	}
}
