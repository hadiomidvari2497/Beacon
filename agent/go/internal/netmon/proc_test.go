package netmon

import "testing"

const sample4 = `  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
   0: 00000000:0016 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 11111 1 0000000000000000 100 0 0 10 0
   1: 0F07A8C0:0016 0507A8C0:C75E 01 00000000:00000000 02:000A5C3A 00000000     0        0 22222 2 0000000000000000 20 4 30 10 -1
   2: 0F07A8C0:A1B2 0101A8C0:01BB 06 00000000:00000000 03:00000000 00000000     0        0 0 3 0000000000000000
`

func TestParseIPv4Table(t *testing.T) {
	rows := ParseProcNetTCP(sample4, false)
	if len(rows) != 2 {
		t.Fatalf("%d rows", len(rows))
	}
	l := rows[0]
	if l.Row.State != StateListen || l.Row.LocalPort != 22 || l.Inode != 11111 {
		t.Fatalf("%+v", l)
	}
	e := rows[1]
	if e.Row.State != StateEstablished || e.Row.LocalIP.String() != "192.168.7.15" || e.Row.RemoteIP.String() != "192.168.7.5" || e.Row.RemotePort != 0xC75E || e.Inode != 22222 {
		t.Fatalf("%+v", e)
	}
}

func TestParseIPv6AndMappedAddresses(t *testing.T) {
	const t6 = `  sl  local_address                         remote_address                        st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
   0: 0000000000000000FFFF00000F07A8C0:0016 0000000000000000FFFF00000507A8C0:C75E 01 00000000:00000000 00:00000000 00000000  1000        0 33333 1 0
   1: B80D0120000000000000000001000000:01BB 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 44444 1 0
`
	rows := ParseProcNetTCP(t6, true)
	if len(rows) != 2 {
		t.Fatalf("%d rows", len(rows))
	}
	if rows[0].Row.RemoteIP.String() != "192.168.7.5" || rows[0].UID != 1000 {
		t.Fatalf("mapped v4: %+v", rows[0])
	}
	if rows[1].Row.LocalIP.String() != "2001:db8::1" {
		t.Fatalf("v6: %s", rows[1].Row.LocalIP)
	}
}

func TestGarbageIsSkipped(t *testing.T) {
	if len(ParseProcNetTCP("header\nnot a row\n", false)) != 0 {
		t.Fatal("should skip")
	}
}
