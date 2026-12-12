package linuxlog

import (
	"strings"
	"testing"
	"time"
)

func feed(t *testing.T, a *Assembler, lines string) []Timed {
	t.Helper()
	var out []Timed
	for _, l := range strings.Split(strings.TrimSpace(lines), "\n") {
		r, ok := ParseRecord(l)
		if !ok {
			t.Fatalf("unparsable: %s", l)
		}
		out = append(out, a.Add(r)...)
	}
	return out
}

func names(uid string) string {
	return map[string]string{"1000": "hadi", "0": "root"}[uid]
}

func TestExecIsReportedWithUserAndCommand(t *testing.T) {
	out := feed(t, NewAssembler(names), `
type=SYSCALL msg=audit(1765540800.123:501): arch=c000003e syscall=59 success=yes exit=0 ppid=900 pid=1234 auid=1000 uid=0 euid=0 comm="rm" exe="/usr/bin/rm" key="beacon_exec"
type=EXECVE msg=audit(1765540800.123:501): argc=3 a0="rm" a1="-rf" a2="/tmp/old"
type=CWD msg=audit(1765540800.123:501): cwd="/home/hadi"
type=EOE msg=audit(1765540800.123:501):
`)
	if len(out) != 1 {
		t.Fatalf("%d events", len(out))
	}
	d := out[0].Data
	if d["activity"] != "process_start" || d["actor"] != "hadi" || d["command"] != "rm -rf /tmp/old" || d["cwd"] != "/home/hadi" {
		t.Fatalf("%v", d)
	}
}

func TestHexEncodedArgumentsAreDecoded(t *testing.T) {
	out := feed(t, NewAssembler(names), `
type=SYSCALL msg=audit(1765540801.000:502): arch=c000003e syscall=59 ppid=1 pid=2 auid=1000 uid=1000 euid=1000 exe="/usr/bin/echo" key="beacon_exec"
type=EXECVE msg=audit(1765540801.000:502): argc=2 a0="echo" a1=68656C6C6F20776F726C64
type=EOE msg=audit(1765540801.000:502):
`)
	if len(out) != 1 || out[0].Data["command"] != "echo hello world" {
		t.Fatalf("%+v", out)
	}
}

func TestSystemProcessesWithoutLoginUserAreAttributedToTheirUid(t *testing.T) {
	out := feed(t, NewAssembler(names), `
type=SYSCALL msg=audit(1765540802.000:503): arch=c000003e syscall=59 ppid=1 pid=2 auid=4294967295 uid=0 euid=0 exe="/usr/bin/ls" key="beacon_exec"
type=EXECVE msg=audit(1765540802.000:503): argc=1 a0="ls"
type=EOE msg=audit(1765540802.000:503):
`)
	if len(out) != 1 || out[0].Data["actor"] != "root" {
		t.Fatalf("%+v", out)
	}
}

func TestFileChangesUseTheNameType(t *testing.T) {
	out := feed(t, NewAssembler(names), `
type=SYSCALL msg=audit(1765540803.000:504): arch=c000003e syscall=263 success=yes ppid=1 pid=7 auid=1000 uid=1000 exe="/usr/bin/rm" key="beacon_file"
type=CWD msg=audit(1765540803.000:504): cwd="/etc"
type=PATH msg=audit(1765540803.000:504): item=0 name="/etc/" inode=1 nametype=PARENT
type=PATH msg=audit(1765540803.000:504): item=1 name="/etc/ssh/sshd_config" inode=2 nametype=DELETE
type=EOE msg=audit(1765540803.000:504):
`)
	if len(out) != 1 || out[0].Data["change"] != "deleted" || out[0].Data["path"] != "/etc/ssh/sshd_config" || out[0].Data["actor"] != "hadi" {
		t.Fatalf("%+v", out)
	}
}

func TestOtherKeysAndAgentItselfAreIgnored(t *testing.T) {
	out := feed(t, NewAssembler(names), `
type=SYSCALL msg=audit(1765540804.000:505): arch=c000003e syscall=2 auid=1000 uid=1000 exe="/usr/bin/vim" key="other"
type=EOE msg=audit(1765540804.000:505):
type=SYSCALL msg=audit(1765540805.000:506): arch=c000003e syscall=2 auid=0 uid=0 exe="/opt/beacon-agent/beacon-agent" key="beacon_file"
type=PATH msg=audit(1765540805.000:506): item=0 name="/var/lib/beacon-agent/spool/1" nametype=CREATE
type=EOE msg=audit(1765540805.000:506):
`)
	if len(out) != 0 {
		t.Fatalf("%+v", out)
	}
}

func TestGroupsWithoutEOEAreFlushedWhenOld(t *testing.T) {
	a := NewAssembler(names)
	feed(t, a, `
type=SYSCALL msg=audit(1765540806.000:507): arch=c000003e syscall=59 ppid=1 pid=2 auid=1000 uid=1000 euid=1000 exe="/usr/bin/id" key="beacon_exec"
type=EXECVE msg=audit(1765540806.000:507): argc=1 a0="id"
`)
	if got := a.Flush(time.Now(), time.Hour); len(got) != 0 {
		t.Fatal("not old enough")
	}
	if got := a.Flush(time.Now(), 0); len(got) != 1 {
		t.Fatalf("%d", len(got))
	}
}
