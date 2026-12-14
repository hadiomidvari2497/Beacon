package collector

import (
	"strings"
	"testing"
)

func TestChannelQuery(t *testing.T) {
	if q := channelQuery("System", false); q != "*" {
		t.Fatalf("live System query = %q", q)
	}
	if q := channelQuery("Security", false); !strings.Contains(q, "EventID != 4656") {
		t.Fatalf("live Security query = %q", q)
	}
	q := channelQuery("Microsoft-Windows-TerminalServices-LocalSessionManager/Operational", true)
	if q != "*[System[TimeCreated[timediff(@SystemTime) <= 86400000]]]" {
		t.Fatalf("backfill RDP query = %q", q)
	}
	q = channelQuery("Security", true)
	if !strings.Contains(q, "EventID=4624") || !strings.Contains(q, "timediff(@SystemTime) <= 86400000") || strings.Contains(q, "4688") {
		t.Fatalf("backfill Security query = %q", q)
	}
}

func TestBackfills(t *testing.T) {
	for ch, want := range map[string]bool{
		"Security": true, "System": false, "Application": false,
		"Microsoft-Windows-RemoteDesktopServices-RdpCoreTS/Operational":          true,
		"Microsoft-Windows-TerminalServices-RemoteConnectionManager/Operational": true,
		"Microsoft-Windows-PowerShell/Operational":                               false,
	} {
		if backfills(ch) != want {
			t.Errorf("backfills(%q) != %v", ch, want)
		}
	}
}

func TestStatsRoundTrip(t *testing.T) {
	dir := t.TempDir()
	s := NewChannelStats()
	s.update("Security", func(c *ChannelStat) { c.State = "running"; c.Read = 7 })
	s.Save(dir)
	_, got, err := LoadStats(dir)
	if err != nil || len(got) != 1 || got[0].Read != 7 {
		t.Fatalf("got %+v err %v", got, err)
	}
}
