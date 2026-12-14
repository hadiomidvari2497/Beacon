package collector

import (
	"encoding/json"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"time"
)

// backfillWindow is how far back a channel is read the first time the agent sees it, so that a
// freshly installed agent already shows the sign-ins and Remote Desktop sessions of the last day
// instead of an empty panel until the next event happens.
const backfillWindow = 24 * time.Hour

// noisySecurityQuery drops high-volume Security events that add nothing to an activity log.
const noisySecurityQuery = `*[System[(EventID != 4656 and EventID != 4658 and EventID != 4690 and EventID != 4703 and EventID != 5152 and EventID != 5154 and EventID != 5156 and EventID != 5157 and EventID != 5158 and EventID != 5447)]]`

// backfillSecurityIDs are the Security events worth replaying on first start (who signed in, and
// account / audit changes). Process and file auditing are far too chatty to replay.
var backfillSecurityIDs = []int{4624, 4625, 4634, 4647, 4648, 4778, 4779, 4720, 4722, 4725, 4726, 4732, 4740, 4719, 1102}

// backfills reports whether a channel is replayed on first start.
func backfills(channel string) bool {
	c := strings.ToLower(channel)
	return c == "security" || strings.Contains(c, "terminalservices") || strings.Contains(c, "rdpcorets") || strings.Contains(c, "openssh")
}

// channelQuery builds the XPath query for a channel. backfill selects the "last 24 hours" variant.
func channelQuery(channel string, backfill bool) string {
	security := strings.EqualFold(channel, "Security")
	if !backfill {
		if security {
			return noisySecurityQuery
		}
		return "*"
	}
	age := "TimeCreated[timediff(@SystemTime) <= " + itoa(int(backfillWindow/time.Millisecond)) + "]"
	if !security {
		return "*[System[" + age + "]]"
	}
	ids := make([]string, len(backfillSecurityIDs))
	for i, id := range backfillSecurityIDs {
		ids[i] = "EventID=" + itoa(id)
	}
	return "*[System[(" + strings.Join(ids, " or ") + ") and " + age + "]]"
}

func itoa(n int) string {
	b, _ := json.Marshal(n)
	return string(b)
}

// ChannelStat is what the agent knows about one Event Log channel since it started.
type ChannelStat struct {
	Channel     string `json:"channel"`
	State       string `json:"state"` // running, not_present, failed
	Error       string `json:"error,omitempty"`
	Backfill    bool   `json:"backfill,omitempty"`
	Read        int64  `json:"read"`
	ParseErrors int64  `json:"parse_errors"`
	LastEventAt string `json:"last_event_at,omitempty"`
}

// ChannelStats collects ChannelStat values from the per-channel goroutines.
type ChannelStats struct {
	mu sync.Mutex
	m  map[string]*ChannelStat
}

func NewChannelStats() *ChannelStats { return &ChannelStats{m: map[string]*ChannelStat{}} }

func (s *ChannelStats) update(channel string, f func(*ChannelStat)) {
	s.mu.Lock()
	defer s.mu.Unlock()
	st := s.m[channel]
	if st == nil {
		st = &ChannelStat{Channel: channel}
		s.m[channel] = st
	}
	f(st)
}

// Snapshot returns the stats sorted by channel name.
func (s *ChannelStats) Snapshot() []ChannelStat {
	s.mu.Lock()
	defer s.mu.Unlock()
	out := make([]ChannelStat, 0, len(s.m))
	for _, v := range s.m {
		out = append(out, *v)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Channel < out[j].Channel })
	return out
}

// StatsFile is where the running service publishes its stats for "beacon-agent diagnose".
func StatsFile(dataDir string) string { return filepath.Join(dataDir, "channel-stats.json") }

// Save writes the stats atomically.
func (s *ChannelStats) Save(dataDir string) {
	raw, err := json.MarshalIndent(map[string]any{
		"updated_at": time.Now().UTC().Format(time.RFC3339),
		"channels":   s.Snapshot(),
	}, "", "  ")
	if err != nil {
		return
	}
	tmp := StatsFile(dataDir) + ".tmp"
	if os.WriteFile(tmp, raw, 0o600) == nil {
		_ = os.Rename(tmp, StatsFile(dataDir))
	}
}

// LoadStats reads the file written by the running service.
func LoadStats(dataDir string) (updated string, chans []ChannelStat, err error) {
	raw, err := os.ReadFile(StatsFile(dataDir))
	if err != nil {
		return "", nil, err
	}
	var f struct {
		UpdatedAt string        `json:"updated_at"`
		Channels  []ChannelStat `json:"channels"`
	}
	if err := json.Unmarshal(raw, &f); err != nil {
		return "", nil, err
	}
	return f.UpdatedAt, f.Channels, nil
}
