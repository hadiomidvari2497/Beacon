package eventfmt

import (
	"fmt"
	"testing"
)

const evHead = `<Event xmlns="http://schemas.microsoft.com/win/2004/08/events/event"><System><Provider Name="%s" Guid="{x}"/><EventID>%d</EventID><Level>4</Level><Keywords>0x4000000000000000</Keywords><TimeCreated SystemTime="2026-12-14T08:00:00.123456700Z"/><EventRecordID>10</EventRecordID><Channel>%s</Channel><Computer>PC1</Computer><Security UserID="S-1-5-18"/></System>`

func parseSample(t *testing.T, provider string, id int, channel, body string) map[string]any {
	t.Helper()
	xml := fmt.Sprintf(evHead, provider, id, channel) + body + `</Event>`
	ev, err := Parse(xml)
	if err != nil {
		t.Fatalf("parse: %v", err)
	}
	return ev.Data
}

func TestRealWorldRDPEvents(t *testing.T) {
	cases := []struct {
		name, provider, channel, body string
		id                            int
		activity, peer, actor         string
	}{
		{"rcm 1149", "Microsoft-Windows-TerminalServices-RemoteConnectionManager", "Microsoft-Windows-TerminalServices-RemoteConnectionManager/Operational",
			`<UserData><EventXML xmlns="Event_TerminalServices-RemoteConnectionManager"><Param1>hadi</Param1><Param2>PC1</Param2><Param3>192.168.1.50</Param3></EventXML></UserData>`,
			1149, "rdp_auth", "192.168.1.50", `PC1\hadi`},
		{"lsm 21", "Microsoft-Windows-TerminalServices-LocalSessionManager", "Microsoft-Windows-TerminalServices-LocalSessionManager/Operational",
			`<UserData><EventXML xmlns="Event_TerminalServices-LocalSessionManager"><User>PC1\hadi</User><SessionID>2</SessionID><Address>192.168.1.50</Address></EventXML></UserData>`,
			21, "rdp_session", "192.168.1.50", `PC1\hadi`},
		{"security 4624 type 10", "Microsoft-Windows-Security-Auditing", "Security",
			`<EventData><Data Name="TargetUserName">hadi</Data><Data Name="TargetDomainName">PC1</Data><Data Name="LogonType">10</Data><Data Name="IpAddress">192.168.1.50</Data></EventData>`,
			4624, "rdp_logon", "192.168.1.50", `PC1\hadi`},
		{"rdpcorets 131", "Microsoft-Windows-RemoteDesktopServices-RdpCoreTS", "Microsoft-Windows-RemoteDesktopServices-RdpCoreTS/Operational",
			`<EventData><Data Name="ConnType">TCP</Data><Data Name="ClientIP">192.168.1.50:51234</Data></EventData>`,
			131, "rdp_connect", "192.168.1.50", ""},
	}
	for _, c := range cases {
		d := parseSample(t, c.provider, c.id, c.channel, c.body)
		if d["activity"] != c.activity || d["peer_ip"] != c.peer {
			t.Errorf("%s: activity=%v peer=%v, want %s %s", c.name, d["activity"], d["peer_ip"], c.activity, c.peer)
		}
		if c.actor != "" && d["actor"] != c.actor {
			t.Errorf("%s: actor=%v want %s", c.name, d["actor"], c.actor)
		}
	}
}
