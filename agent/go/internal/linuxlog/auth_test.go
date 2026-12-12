package linuxlog

import "testing"

func TestAuthLines(t *testing.T) {
	cases := []struct {
		prog, msg, activity, actor, peer string
	}{
		{"sshd", "Accepted publickey for hadi from 192.168.7.5 port 51022 ssh2: ED25519 SHA256:abc", "ssh_logon", "hadi", "192.168.7.5"},
		{"sshd", "Failed password for root from 10.9.8.7 port 40022 ssh2", "ssh_failed", "root", "10.9.8.7"},
		{"sshd", "Failed password for invalid user admin from 10.9.8.7 port 40023 ssh2", "ssh_failed", "admin", "10.9.8.7"},
		{"sshd", "Invalid user test from 10.9.8.7 port 40024", "ssh_invalid_user", "test", "10.9.8.7"},
		{"sshd", "Disconnected from user hadi 192.168.7.5 port 51022", "ssh_logoff", "hadi", "192.168.7.5"},
		{"sudo", "  hadi : TTY=pts/0 ; PWD=/home/hadi ; USER=root ; COMMAND=/usr/bin/apt update", "sudo", "hadi", ""},
		{"sudo", "  hadi : 3 incorrect password attempts ; TTY=pts/0 ; PWD=/home/hadi ; USER=root ; COMMAND=/bin/ls", "sudo_failed", "hadi", ""},
		{"su", "FAILED SU (to root) hadi on pts/1", "su_failed", "hadi", ""},
		{"login", "FAILED LOGIN (1) on '/dev/tty1' FOR 'bob', Authentication failure", "logon_failed", "bob", ""},
		{"systemd-logind", "New session 12 of user hadi.", "logon", "hadi", ""},
		{"useradd", "new user: name=eve, UID=1002, GID=1002, home=/home/eve, shell=/bin/bash", "account_change", "", ""},
		{"usermod", "add 'eve' to group 'sudo'", "account_change", "", ""},
		{"passwd", "pam_unix(passwd:chauthtok): password changed for eve", "account_change", "", ""},
	}
	for _, c := range cases {
		p, ok := ParseAuth(c.prog, c.msg)
		if !ok {
			t.Errorf("not recognised: %s %s", c.prog, c.msg)
			continue
		}
		if p.Data["activity"] != c.activity {
			t.Errorf("%q: activity %v, want %s", c.msg, p.Data["activity"], c.activity)
		}
		if c.actor != "" && p.Data["actor"] != c.actor {
			t.Errorf("%q: actor %v, want %s", c.msg, p.Data["actor"], c.actor)
		}
		if c.peer != "" && p.Data["peer_ip"] != c.peer {
			t.Errorf("%q: peer %v, want %s", c.msg, p.Data["peer_ip"], c.peer)
		}
	}
}

func TestUninterestingLinesAreIgnoredAndFailuresAreNotDoubleCounted(t *testing.T) {
	for _, c := range [][2]string{
		{"sshd", "Connection closed by authenticating user root 10.9.8.7 port 40022 [preauth]"},
		{"sudo", "pam_unix(sudo:auth): authentication failure; logname=hadi uid=1000 euid=0 tty=/dev/pts/0 ruser=hadi rhost=  user=hadi"},
		{"CRON", "(root) CMD (run-parts /etc/cron.hourly)"},
	} {
		if _, ok := ParseAuth(c[0], c[1]); ok {
			t.Errorf("should be ignored: %s", c[1])
		}
	}
}

func TestLoopbackAndHostnamePeersAreNotReported(t *testing.T) {
	p, _ := ParseAuth("sshd", "Accepted password for bob from 127.0.0.1 port 22 ssh2")
	if p.Data["peer_ip"] != "" {
		t.Fatalf("%v", p.Data)
	}
}
