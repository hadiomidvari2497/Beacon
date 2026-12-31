package eventfmt

import (
	"testing"
	"time"
)

func netEvent(channel, provider, id, data string) string {
	return `<Event><System><Provider Name="` + provider + `"/><EventID>` + id + `</EventID><Level>4</Level>
<TimeCreated SystemTime="2026-12-31T09:00:00Z"/><Channel>` + channel + `</Channel><Computer>WS-01</Computer></System><EventData>` + data + `</EventData></Event>`
}

func TestNetworkActivities(t *testing.T) {
	cases := []struct{ xml, activity, key, value string }{
		{netEvent("Microsoft-Windows-TerminalServices-RDPClient/Operational", "Microsoft-Windows-TerminalServices-ClientActiveXCore", "1024", `<Data Name="Value">srv-01</Data>`), "rdp_client", "domain", "srv-01"},
		{netEvent("OpenSSH/Operational", "OpenSSH", "4", `<Data Name="payload">Failed password for invalid user bob from 10.0.0.9 port 5000 ssh2</Data>`), "ssh_failed", "peer_ip", "10.0.0.9"},
		{netEvent("Application", "RasClient", "20225", `<Data>{id}</Data><Data>ali</Data><Data>Office</Data>`), "vpn_event", "actor", "ali"},
		{netEvent("Microsoft-Windows-DNS-Client/Operational", "Microsoft-Windows-DNS-Client", "3008", `<Data Name="QueryName">Example.com</Data><Data Name="QueryStatus">0</Data><Data Name="QueryResults">type: 5 x.net;::ffff:93.184.216.34;</Data>`), "dns_query", "peer_ip", "93.184.216.34"},
	}
	for _, c := range cases {
		ev, err := Parse(c.xml)
		if err != nil {
			t.Fatal(err)
		}
		if ev.Data["activity"] != c.activity || ev.Data[c.key] != c.value {
			t.Fatalf("%s: unexpected %+v", c.activity, ev.Data)
		}
	}
}

func TestDNSFilterDropsRepeatsAndNoise(t *testing.T) {
	ev, _ := Parse(netEvent("Microsoft-Windows-DNS-Client/Operational", "Microsoft-Windows-DNS-Client", "3008", `<Data Name="QueryName">example.com</Data><Data Name="QueryStatus">0</Data>`))
	noise, _ := Parse(netEvent("Microsoft-Windows-DNS-Client/Operational", "Microsoft-Windows-DNS-Client", "3006", `<Data Name="QueryName">example.com</Data>`))
	f := &DNSFilter{Window: time.Minute}
	now := time.Now()
	if !f.Keep(ev, now) || f.Keep(ev, now.Add(time.Second)) || f.Keep(noise, now) || !f.Keep(ev, now.Add(2*time.Minute)) {
		t.Fatal("unexpected DNS filtering")
	}
}
