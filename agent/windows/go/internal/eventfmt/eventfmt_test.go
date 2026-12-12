package eventfmt

import (
	"strings"
	"testing"
)

func TestProcessCreationAndRedaction(t *testing.T) {
	x := `<Event><System><Provider Name="Microsoft-Windows-Security-Auditing"/><EventID>4688</EventID><Level>0</Level><Keywords>0x8020000000000000</Keywords>
<TimeCreated SystemTime="2026-12-08T09:30:00.123456700Z"/><EventRecordID>42</EventRecordID><Channel>Security</Channel><Computer>WS-01</Computer></System>
<EventData><Data Name="SubjectUserName">ali</Data><Data Name="SubjectDomainName">ACME</Data>
<Data Name="NewProcessName">C:\Windows\System32\cmd.exe</Data><Data Name="CommandLine">cmd.exe /c net use z: \\srv\share /user:bob password=hunter2</Data>
<Data Name="ParentProcessName">C:\Windows\explorer.exe</Data></EventData></Event>`
	ev, err := Parse(x)
	if err != nil {
		t.Fatal(err)
	}
	if ev.Category != "process" || !strings.Contains(ev.Message, `Process started: C:\Windows\System32\cmd.exe`) || !strings.Contains(ev.Message, `ACME\ali`) {
		t.Fatalf("unexpected message: %s", ev.Message)
	}
	if strings.Contains(ev.Message, "hunter2") {
		t.Fatalf("password leaked: %s", ev.Message)
	}
	if ev.OccurredAt.Year() != 2026 || ev.Data["event_id"].(int) != 4688 {
		t.Fatalf("bad metadata: %+v", ev)
	}
}

func TestFileAccessMaskAndDelete(t *testing.T) {
	x := `<Event><System><Provider Name="Microsoft-Windows-Security-Auditing"/><EventID>4663</EventID><Level>0</Level><Keywords>0x8020000000000000</Keywords>
<TimeCreated SystemTime="2026-12-08T09:30:00Z"/><EventRecordID>9</EventRecordID><Channel>Security</Channel><Computer>WS-01</Computer></System>
<EventData><Data Name="SubjectUserName">sara</Data><Data Name="SubjectDomainName">ACME</Data><Data Name="ObjectName">C:\Users\sara\Documents\budget.xlsx</Data>
<Data Name="AccessMask">0x10000</Data><Data Name="ProcessName">C:\Windows\explorer.exe</Data><Data Name="ObjectType">File</Data></EventData></Event>`
	ev, _ := Parse(x)
	if ev.Category != "file" || !strings.Contains(ev.Message, "[Delete]") || !strings.Contains(ev.Message, "budget.xlsx") {
		t.Fatalf("unexpected: %s", ev.Message)
	}
}

func TestFailedLogonIsWarningAndLogClearedIsCritical(t *testing.T) {
	x := `<Event><System><Provider Name="Microsoft-Windows-Security-Auditing"/><EventID>4625</EventID><Level>0</Level><Keywords>0x8010000000000000</Keywords>
<TimeCreated SystemTime="2026-12-08T09:30:00Z"/><EventRecordID>1</EventRecordID><Channel>Security</Channel><Computer>WS-01</Computer></System>
<EventData><Data Name="TargetUserName">admin</Data><Data Name="TargetDomainName">ACME</Data><Data Name="LogonType">3</Data><Data Name="IpAddress">10.1.1.9</Data></EventData></Event>`
	ev, _ := Parse(x)
	if ev.Severity != 4 || !strings.HasPrefix(ev.Message, "FAILED logon") {
		t.Fatalf("unexpected: %+v", ev)
	}
	y := strings.Replace(strings.Replace(x, "4625", "1102", 1), "0x8010000000000000", "0x4020000000000000", 1)
	ev, _ = Parse(y)
	if ev.Severity != 2 || !strings.Contains(ev.Message, "SECURITY LOG CLEARED") {
		t.Fatalf("unexpected: %+v", ev)
	}
}

func TestGenericFallbackAndSecretsByName(t *testing.T) {
	x := `<Event><System><Provider Name="SomeApp"/><EventID>77</EventID><Level>2</Level><Keywords>0x80000000000000</Keywords>
<TimeCreated SystemTime="2026-12-08T09:30:00Z"/><EventRecordID>5</EventRecordID><Channel>Application</Channel><Computer>WS-01</Computer></System>
<EventData><Data Name="Message">disk failure</Data><Data Name="DbPassword">topsecret</Data></EventData></Event>`
	ev, _ := Parse(x)
	if ev.Severity != 3 || !strings.Contains(ev.Message, "disk failure") || strings.Contains(ev.Message, "topsecret") {
		t.Fatalf("unexpected: %+v", ev)
	}
	if ev.Data["fields"].(map[string]string)["DbPassword"] != "[REDACTED]" {
		t.Fatalf("secret field not redacted: %+v", ev.Data)
	}
}

func TestAccessNames(t *testing.T) {
	if got := AccessNames("0x10002"); got != "Delete+Write" {
		t.Fatalf("got %s", got)
	}
}

func ev4(t *testing.T, x string) map[string]any {
	t.Helper()
	e, err := Parse(x)
	if err != nil {
		t.Fatal(err)
	}
	return e.Data
}

func TestRemoteDesktopEventsAreNormalized(t *testing.T) {
	// Security 4625 failed RDP logon
	failed := `<Event><System><Provider Name="Microsoft-Windows-Security-Auditing"/><EventID>4625</EventID><Level>0</Level><Keywords>0x8010000000000000</Keywords>
<TimeCreated SystemTime="2026-12-08T09:30:00Z"/><EventRecordID>1</EventRecordID><Channel>Security</Channel><Computer>SRV-01</Computer></System>
<EventData><Data Name="TargetUserName">admin</Data><Data Name="TargetDomainName">ACME</Data><Data Name="LogonType">10</Data><Data Name="IpAddress">10.1.1.9</Data></EventData></Event>`
	d := ev4(t, failed)
	if d["activity"] != "rdp_failed" || d["peer_ip"] != "10.1.1.9" || d["port"] != 3389 || d["actor"] != `ACME\admin` {
		t.Fatalf("%v", d)
	}

	// Local session manager 21: session logon succeeded
	lsm := `<Event><System><Provider Name="Microsoft-Windows-TerminalServices-LocalSessionManager"/><EventID>21</EventID><Level>4</Level><Keywords>0x1000000000000000</Keywords>
<TimeCreated SystemTime="2026-12-08T09:31:00Z"/><EventRecordID>2</EventRecordID><Channel>Microsoft-Windows-TerminalServices-LocalSessionManager/Operational</Channel><Computer>SRV-01</Computer></System>
<UserData><EventXML xmlns="Event_NS"><User>ACME\\sara</User><SessionID>3</SessionID><Address>10.1.1.20</Address></EventXML></UserData></Event>`
	e, _ := Parse(lsm)
	if e.Data["activity"] != "rdp_session" || e.Data["peer_ip"] != "10.1.1.20" || !strings.Contains(e.Message, "Remote Desktop session logon") {
		t.Fatalf("%v %s", e.Data, e.Message)
	}
	if e.Category != "rdp" {
		t.Fatalf("category %s", e.Category)
	}

	// Remote connection manager 1149: authentication succeeded
	rcm := `<Event><System><Provider Name="Microsoft-Windows-TerminalServices-RemoteConnectionManager"/><EventID>1149</EventID><Level>4</Level><Keywords>0x4000000000000000</Keywords>
<TimeCreated SystemTime="2026-12-08T09:30:30Z"/><EventRecordID>3</EventRecordID><Channel>Microsoft-Windows-TerminalServices-RemoteConnectionManager/Operational</Channel><Computer>SRV-01</Computer></System>
<UserData><EventXML xmlns="Event_NS"><Param1>sara</Param1><Param2>ACME</Param2><Param3>10.1.1.20</Param3></EventXML></UserData></Event>`
	e, _ = Parse(rcm)
	if e.Data["activity"] != "rdp_auth" || e.Data["actor"] != `ACME\sara` {
		t.Fatalf("%v", e.Data)
	}
}

func TestLocalLogonHasNoPeer(t *testing.T) {
	x := `<Event><System><Provider Name="Microsoft-Windows-Security-Auditing"/><EventID>4624</EventID><Level>0</Level><Keywords>0x8020000000000000</Keywords>
<TimeCreated SystemTime="2026-12-08T09:30:00Z"/><EventRecordID>1</EventRecordID><Channel>Security</Channel><Computer>PC</Computer></System>
<EventData><Data Name="TargetUserName">ali</Data><Data Name="TargetDomainName">PC</Data><Data Name="LogonType">2</Data><Data Name="IpAddress">127.0.0.1</Data></EventData></Event>`
	d := ev4(t, x)
	if d["activity"] != "logon" {
		t.Fatalf("%v", d)
	}
	if _, has := d["peer_ip"]; has {
		t.Fatalf("loopback must not be reported as a peer: %v", d)
	}
}

func TestRdpCoreTSWrongPasswordIsAFailedRemoteLogon(t *testing.T) {
	x := `<Event><System><Provider Name="Microsoft-Windows-RemoteDesktopServices-RdpCoreTS"/><EventID>140</EventID><Level>3</Level><Keywords>0x4000000000000000</Keywords>
<TimeCreated SystemTime="2026-12-09T09:00:00Z"/><EventRecordID>9</EventRecordID><Channel>Microsoft-Windows-RemoteDesktopServices-RdpCoreTS/Operational</Channel><Computer>SRV-01</Computer></System>
<EventData><Data Name="IPString">10.1.1.77</Data></EventData></Event>`
	e, err := Parse(x)
	if err != nil {
		t.Fatal(err)
	}
	if e.Data["activity"] != "rdp_failed" || e.Data["peer_ip"] != "10.1.1.77" || e.Category != "rdp" || !strings.Contains(e.Message, "failed") {
		t.Fatalf("%v %s", e.Data, e.Message)
	}
}
