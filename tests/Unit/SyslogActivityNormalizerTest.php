<?php

namespace Tests\Unit;

use App\Ingest\Syslog\SyslogActivityNormalizer;
use PHPUnit\Framework\TestCase;

class SyslogActivityNormalizerTest extends TestCase
{
    private SyslogActivityNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->normalizer = new SyslogActivityNormalizer;
    }

    public function test_it_extracts_mikrotik_successful_admin_login(): void
    {
        $event = $this->normalizer->normalize('system,info,account user admin logged in from 10.0.0.2 via winbox');

        $this->assertSame('admin_login', $event['activity']);
        $this->assertSame('10.0.0.2', $event['peer_ip']);
        $this->assertSame('admin', $event['actor']);
    }

    public function test_it_extracts_mikrotik_firewall_drop_peer_and_destination_port(): void
    {
        $event = $this->normalizer->normalize('firewall,info input: 192.0.2.10:54321->198.51.100.8:443 drop');

        $this->assertSame('firewall_block', $event['activity']);
        $this->assertSame('192.0.2.10', $event['peer_ip']);
        $this->assertSame(443, $event['port']);
    }

    public function test_it_normalizes_fortigate_traffic_logs(): void
    {
        $event = $this->normalizer->normalize('date=2026-12-14 time=10:15:00 type=traffic subtype=forward srcip=10.0.0.9 dstip=203.0.113.8 srcport=51515 dstport=443 action=deny');

        $this->assertSame('firewall_block', $event['activity']);
        $this->assertSame('10.0.0.9', $event['peer_ip']);
        $this->assertSame(443, $event['port']);
    }

    public function test_it_extracts_fortigate_admin_login_from_quoted_log_description(): void
    {
        $event = $this->normalizer->normalize('date=2026-12-14 time=10:15:00 type=event subtype=system logdesc="Admin login successful" user="net admin" srcip=192.0.2.44');

        $this->assertSame('admin_login', $event['activity']);
        $this->assertSame('192.0.2.44', $event['peer_ip']);
        $this->assertSame('net admin', $event['actor']);
    }

    public function test_unknown_messages_keep_empty_normalized_fields(): void
    {
        $this->assertSame([
            'activity' => null,
            'peer_ip' => null,
            'port' => null,
            'actor' => null,
        ], $this->normalizer->normalize('unclassified message'));
    }
}
