<?php

namespace Tests\Unit;

use App\Ingest\Parsers\LogEnricher;
use PHPUnit\Framework\TestCase;

class LogParsersTest extends TestCase
{
    private function parse(string $message): ?array
    {
        $parsed = LogEnricher::default()->enrich($message);

        return $parsed === null ? null : [$parsed->activity, $parsed->actor, $parsed->peerIp, $parsed->port];
    }

    public function test_cisco_link_and_line_protocol_changes(): void
    {
        $this->assertSame(['link_down', 'GigabitEthernet0/1', null, null], $this->parse('%LINK-3-UPDOWN: Interface GigabitEthernet0/1, changed state to down'));
        $this->assertSame(['link_up', 'GigabitEthernet0/1', null, null], $this->parse('%LINEPROTO-5-UPDOWN: Line protocol on Interface GigabitEthernet0/1, changed state to up'));
        $this->assertSame(['link_down', 'FastEthernet0/3', null, null], $this->parse('%LINK-5-CHANGED: Interface FastEthernet0/3, changed state to administratively down'));
    }

    public function test_cisco_logins_logout_and_config_changes(): void
    {
        $this->assertSame(['logon_failed', 'admin', '10.0.0.9', 22], $this->parse('%SEC_LOGIN-4-LOGIN_FAILED: Login failed [user: admin] [Source: 10.0.0.9] [localport: 22] [Reason: Login Authentication Failed] at 10:00:00 UTC Mon Dec 7 2026'));
        $this->assertSame(['logon_ok', 'hadi', '10.0.0.5', 22], $this->parse('%SEC_LOGIN-5-LOGIN_SUCCESS: Login Success [user: hadi] [Source: 10.0.0.5] [localport: 22] at 10:01:00 UTC'));
        $this->assertSame(['logoff', 'hadi', '10.0.0.5', null], $this->parse('%SYS-6-LOGOUT: User hadi has exited tty session 2(10.0.0.5)'));
        $this->assertSame(['config_change', 'hadi', '10.0.0.5', null], $this->parse('%SYS-5-CONFIG_I: Configured from console by hadi on vty0 (10.0.0.5)'));
        $this->assertSame(['config_change', 'admin', null, null], $this->parse('%SYS-5-CONFIG_I: Configured from console by admin'));
    }

    public function test_cisco_routing_and_acl_events(): void
    {
        $this->assertSame(['neighbor_change', null, '10.0.0.2', null], $this->parse('%OSPF-5-ADJCHG: Process 1, Nbr 10.0.0.2 on GigabitEthernet0/1 from FULL to DOWN, Neighbor Down: Dead timer expired'));
        $this->assertSame(['neighbor_change', null, '10.0.0.2', null], $this->parse('%DUAL-5-NBRCHANGE: EIGRP-IPv4 100: Neighbor 10.0.0.2 (GigabitEthernet0/1) is down: holding time expired'));
        $this->assertSame(['neighbor_change', null, '10.0.0.2', null], $this->parse('%BGP-5-ADJCHANGE: neighbor 10.0.0.2 Down BGP Notification sent'));
        $this->assertSame(['acl_denied', null, '203.0.113.9', 22], $this->parse('%SEC-6-IPACCESSLOGP: list ACL-IN denied tcp 203.0.113.9(51514) -> 10.0.0.1(22), 1 packet'));
    }

    public function test_mikrotik_logins(): void
    {
        $this->assertSame(['logon_ok', 'admin', '10.0.0.2', 8291], $this->parse('system,info,account user admin logged in from 10.0.0.2 via winbox'));
        $this->assertSame(['logon_ok', 'admin', '10.0.0.2', 22], $this->parse('user admin logged in from 10.0.0.2 via ssh'));
        $this->assertSame(['logon_failed', 'root', '198.51.100.7', 22], $this->parse('system,error,critical login failure for user root from 198.51.100.7 via ssh'));
        $this->assertSame(['logoff', 'admin', '10.0.0.2', 8291], $this->parse('system,info,account user admin logged out from 10.0.0.2 via winbox'));
        $this->assertSame(['logon_ok', 'vpnuser', '172.16.0.5', null], $this->parse('l2tp,ppp,info,account vpnuser logged in, 172.16.0.5'));
    }

    public function test_mikrotik_links_config_and_firewall(): void
    {
        $this->assertSame(['link_down', 'ether1', null, null], $this->parse('interface,info ether1 link down'));
        $this->assertSame(['link_up', 'ether2', null, null], $this->parse('ether2 link up (speed 1G, full duplex)'));
        $this->assertSame(['config_change', 'admin', null, null], $this->parse('system,info filter rule added by admin'));
        $this->assertSame(['fw_drop', null, '203.0.113.9', 22], $this->parse('DROP-IN forward: in:ether1 out:ether2, src-mac aa:bb:cc:dd:ee:ff, proto TCP (SYN), 203.0.113.9:51000->10.0.0.5:22, len 60'));
        $this->assertSame(['fw_log', null, '10.0.0.7', 443], $this->parse('forward: in:bridge out:ether1, src-mac aa:bb:cc:dd:ee:01, proto TCP (ACK), 10.0.0.7:50000->8.8.8.8:443, len 52'));
    }

    public function test_asterisk_sip_events(): void
    {
        $this->assertSame(['sip_auth_failed', '1001', '203.0.113.50', 5060], $this->parse("NOTICE[1234] chan_sip.c: Registration from '\"1001\" <sip:1001@10.0.0.1>' failed for '203.0.113.50:5060' - Wrong password"));
        $this->assertSame(['sip_registered', '1002', '10.0.0.20', 5060], $this->parse("NOTICE[1234] chan_sip.c: Registered SIP '1002' at 10.0.0.20:5060"));
        $this->assertSame(['sip_unreachable', '1003', null, null], $this->parse("NOTICE[1234] chan_sip.c: Peer '1003' is now UNREACHABLE!  Last qualify: 12"));
        $this->assertSame(['sip_reachable', '1003', null, null], $this->parse("NOTICE[1234] chan_sip.c: Peer '1003' is now Reachable. (24ms / 2000ms)"));
        $this->assertSame(['sip_unreachable', '1004', '10.0.0.30', 5060], $this->parse('NOTICE[77] res_pjsip/pjsip_options.c: Contact 1004/sip:1004@10.0.0.30:5060 is now Unreachable.  RTT: 0.000 msec'));
    }

    public function test_asterisk_security_log(): void
    {
        $failed = 'SECURITY[2100] res_security_log.c: SecurityEvent="InvalidPassword",EventTV="2026-12-07T10:00:00.000+0330",Severity="Error",Service="PJSIP",EventVersion="1",AccountID="1001",SessionID="abc",LocalAddress="IPV4/UDP/10.0.0.1/5060",RemoteAddress="IPV4/UDP/203.0.113.50/5071"';
        $this->assertSame(['sip_auth_failed', '1001', '203.0.113.50', 5071], $this->parse($failed));

        $probe = 'SecurityEvent="InvalidAccountID",EventTV="x",Service="SIP",AccountID="9000",RemoteAddress="IPV4/UDP/198.51.100.2/5060"';
        $this->assertSame(['sip_auth_failed', '9000', '198.51.100.2', 5060], $this->parse($probe));

        $ok = 'SecurityEvent="SuccessfulAuth",EventTV="x",Service="PJSIP",AccountID="1001",RemoteAddress="IPV4/UDP/10.0.0.20/5060"';
        $this->assertSame(['sip_registered', '1001', '10.0.0.20', 5060], $this->parse($ok));

        $this->assertNull($this->parse('SecurityEvent="SessionLimit",AccountID="1001"'));
        $this->assertNull($this->parse('SecurityEvent="ChallengeSent",AccountID="1001",RemoteAddress="IPV4/UDP/10.0.0.20/5060"'));
    }

    public function test_freeradius_results(): void
    {
        $this->assertSame(['radius_reject', 'alice', null, null], $this->parse('Auth: (123) Login incorrect (mschap: MS-CHAP2-Response is incorrect): [alice] (from client mikrotik port 0 via TLS tunnel)'));
        $this->assertSame(['radius_reject', 'bob', null, null], $this->parse('Login incorrect: [bob/<via Auth-Type = eap>] (from client nas1 port 1 cli AA-BB-CC-DD-EE-FF)'));
        $this->assertSame(['radius_accept', 'alice', null, null], $this->parse('Auth: (124) Login OK: [alice] (from client mikrotik port 0)'));
        $this->assertSame(['radius_reject', 'ghost', null, null], $this->parse('Auth: Invalid user (Unknown user): [ghost] (from client mikrotik port 0)'));
    }

    public function test_sshd_messages(): void
    {
        $this->assertSame(['logon_failed', 'root', '203.0.113.9', 22], $this->parse('Failed password for root from 203.0.113.9 port 52344 ssh2'));
        $this->assertSame(['logon_failed', 'oracle', '203.0.113.9', 22], $this->parse('Failed password for invalid user oracle from 203.0.113.9 port 40000 ssh2'));
        $this->assertSame(['logon_failed', 'test', '203.0.113.9', 22], $this->parse('Invalid user test from 203.0.113.9 port 41000'));
        $this->assertSame(['logon_ok', 'hadi', '10.0.0.5', 22], $this->parse('Accepted publickey for hadi from 10.0.0.5 port 50022 ssh2: RSA SHA256:abc'));
        $this->assertSame(['logon_failed', 'root', '203.0.113.9', 22], $this->parse('pam_unix(sshd:auth): authentication failure; logname= uid=0 euid=0 tty=ssh ruser= rhost=203.0.113.9  user=root'));
    }

    public function test_unrelated_and_hostile_messages_are_ignored(): void
    {
        $this->assertNull($this->parse('Plain application message with nothing to extract'));
        $this->assertNull($this->parse(''));
        $this->assertNull($this->parse('%LINK-3-UPDOWN: garbage without interface'));
        $this->assertNull($this->parse('user admin logged in from not-an-ip via ssh'));
        // A syntactically IP-like but invalid address is dropped instead of stored.
        $this->assertSame(['logon_ok', 'admin', null, 22], $this->parse('user admin logged in from 999.1.1.1 via ssh'));
        $this->assertNull($this->parse(str_repeat('A', 100000)));
    }

    public function test_fortigate_traffic_and_admin_events(): void
    {
        $this->assertSame(
            ['fw_drop', null, '10.0.0.9', 443],
            $this->parse('date=2026-12-14 time=10:15:00 type=traffic subtype=forward srcip=10.0.0.9 dstip=203.0.113.8 dstport=443 action=deny'),
        );
        $this->assertSame(
            ['logon_ok', 'net admin', '192.0.2.44', null],
            $this->parse('date=2026-12-14 time=10:15:00 type=event subtype=system logdesc="Admin login successful" user="net admin" srcip=192.0.2.44'),
        );
        $this->assertSame(
            ['security_alert', null, '198.51.100.8', 8080],
            $this->parse('date=2026-12-14 time=10:15:00 type=utm subtype=webfilter srcip=198.51.100.8 dstport=8080 action=blocked'),
        );
    }

    public function test_fortigate_forward_traffic_preserves_session_fields(): void
    {
        $message = 'date=2026-12-15 time=12:00:00 type=traffic subtype=forward srcip=10.1.2.3 dstip=203.0.113.8 srcport=51514 dstport=443 proto=6 service="HTTPS" action=accept policyid=12 srcintf="lan" dstintf="wan1" sentbyte=1200 rcvdbyte=8400 sentpkt=10 rcvdpkt=12 duration=60 sessionid=98765';
        $parsed = LogEnricher::default()->enrich($message);

        $this->assertNotNull($parsed);
        $this->assertSame('fw_log', $parsed->activity);
        $this->assertSame('10.1.2.3', $parsed->peerIp);
        $this->assertSame(443, $parsed->port);
        $this->assertSame([
            'srcip' => '10.1.2.3',
            'dstip' => '203.0.113.8',
            'srcport' => 51514,
            'dstport' => 443,
            'proto' => 6,
            'service' => 'HTTPS',
            'action' => 'accept',
            'policyid' => 12,
            'srcintf' => 'lan',
            'dstintf' => 'wan1',
            'sentbyte' => 1200,
            'rcvdbyte' => 8400,
            'sentpkt' => 10,
            'rcvdpkt' => 12,
            'duration' => 60,
            'sessionid' => 98765,
        ], $parsed->context);
    }

    public function test_fortigate_login_events_keep_client_ip_and_preserve_traffic_context(): void
    {
        $failedAdmin = 'date=2026-12-14 type="event" subtype="system" logdesc="Admin login failed" user="admin" ui="https(203.0.113.9)" action="login" status="failed" msg="Administrator login failed from https(203.0.113.9)"';
        $parsed = LogEnricher::default()->enrich($failedAdmin);
        $this->assertNotNull($parsed);
        $this->assertSame('logon_failed', $parsed->activity);
        $this->assertSame('203.0.113.9', $parsed->peerIp);

        $vpnFailed = 'date=2026-12-14 type="event" subtype="vpn" logdesc="SSL VPN login fail" action="ssl-login-fail" remip=198.51.100.7 user="bob"';
        $parsed = LogEnricher::default()->enrich($vpnFailed);
        $this->assertNotNull($parsed);
        $this->assertSame('logon_failed', $parsed->activity);
        $this->assertSame('198.51.100.7', $parsed->peerIp);

        $logout = 'date=2026-12-14 type="event" subtype="system" logdesc="Admin logout successful" user="admin" ui="GUI(10.0.0.5)" action="logout"';
        $parsed = LogEnricher::default()->enrich($logout);
        $this->assertNotNull($parsed);
        $this->assertSame('logoff', $parsed->activity);
        $this->assertSame('10.0.0.5', $parsed->peerIp);

        $blocked = 'date=2026-12-14 type="traffic" subtype="forward" srcip=10.0.0.9 dstip=203.0.113.8 dstport=80 action="accept" utmaction="block"';
        $parsed = LogEnricher::default()->enrich($blocked);
        $this->assertNotNull($parsed);
        $this->assertSame('fw_drop', $parsed->activity);

        $traffic = 'date=2026-12-15 type=traffic subtype=forward srcip=10.1.2.3 dstip=203.0.113.8 srcport=51514 dstport=443 proto=6 service="HTTPS" action=accept policyid=12 srcintf="lan" dstintf="wan1" sentbyte=1200 rcvdbyte=8400 sentpkt=10 rcvdpkt=12 duration=60 sessionid=98765';
        $parsed = LogEnricher::default()->enrich($traffic);
        $this->assertNotNull($parsed);
        $this->assertSame('fw_log', $parsed->activity);
        $this->assertSame(12, $parsed->context['policyid']);
        $this->assertSame('203.0.113.8', $parsed->context['dstip']);
        $this->assertSame(8400, $parsed->context['rcvdbyte']);
        $this->assertSame(98765, $parsed->context['sessionid']);
    }

    public function test_destination_of_firewall_and_acl_traffic_is_kept(): void
    {
        $mikrotik = LogEnricher::default()->enrich('forward: in:bridge out:ether1, proto TCP (ACK), 10.0.0.7:50000->8.8.8.8:443, len 52');
        $this->assertSame('8.8.8.8', $mikrotik->context['dstip']);

        $cisco = LogEnricher::default()->enrich('%SEC-6-IPACCESSLOGP: list LOG permitted tcp 10.0.0.7(50000) -> 10.0.0.1(23), 1 packet');
        $this->assertSame(['fw_log', '10.0.0.7', 23], [$cisco->activity, $cisco->peerIp, $cisco->port]);
        $this->assertSame('10.0.0.1', $cisco->context['dstip']);
    }
}
