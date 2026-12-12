package linuxlog

import (
	"testing"
	"time"
)

func TestJournalLineBecomesAStructuredEvent(t *testing.T) {
	e, err := ParseJournal([]byte(`{"__REALTIME_TIMESTAMP":"1765540800000000","PRIORITY":"5","SYSLOG_IDENTIFIER":"sshd","_SYSTEMD_UNIT":"ssh.service","MESSAGE":"Failed password for root from 10.9.8.7 port 40022 ssh2"}`))
	if err != nil || e.Program != "sshd" || e.Priority != 5 || e.At.Unix() != 1765540800 {
		t.Fatalf("%+v %v", e, err)
	}
	p, ok := ToEvent(e)
	if !ok || p.Data["activity"] != "ssh_failed" {
		t.Fatalf("%+v", p)
	}
}

func TestJournalByteArrayMessagesAndNoise(t *testing.T) {
	e, _ := ParseJournal([]byte(`{"SYSLOG_IDENTIFIER":"app","PRIORITY":"6","MESSAGE":[104,105,255]}`))
	if e.Message != "hi?" {
		t.Fatalf("%q", e.Message)
	}
	for _, skip := range []Entry{
		{Program: "beacon-agent", Message: "x", Priority: 6},
		{Program: "audit", Transport: "audit", Message: "x", Priority: 6},
		{Program: "app", Message: "debug", Priority: 7},
		{Program: "app", Message: "  ", Priority: 6},
	} {
		if _, ok := ToEvent(skip); ok {
			t.Errorf("should be skipped: %+v", skip)
		}
	}
	p, ok := ToEvent(Entry{Program: "kernel", Message: "Out of memory: Killed process 5", Priority: 3})
	if !ok || p.Severity != 3 || p.Category != "kernel" {
		t.Fatalf("%+v", p)
	}
}

func TestSyslogFiles(t *testing.T) {
	now := time.Date(2026, 12, 12, 12, 0, 0, 0, time.UTC)
	e, ok := ParseSyslogLine("Dec 12 10:15:01 srv sshd[1234]: Accepted password for bob from 10.1.1.2 port 5 ssh2", now)
	if !ok || e.Program != "sshd" || e.At.Year() != 2026 || e.At.Hour() != 10 {
		t.Fatalf("%+v %v", e, ok)
	}
	e, ok = ParseSyslogLine("2026-12-12T10:15:01.123456+03:30 srv sudo:   bob : TTY=pts/0 ; USER=root ; COMMAND=/bin/ls", now)
	if !ok || e.Program != "sudo" {
		t.Fatalf("%+v %v", e, ok)
	}
	if _, ok := ParseSyslogLine("garbage", now); ok {
		t.Fatal("garbage")
	}
	old, _ := ParseSyslogLine("Dec 31 23:59:59 srv x: y", time.Date(2027, 1, 1, 0, 5, 0, 0, time.UTC))
	if old.At.Year() != 2026 {
		t.Fatalf("year rollover: %v", old.At)
	}
}
