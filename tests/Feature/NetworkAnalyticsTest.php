<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\LogEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesApiTokens;
use Tests\TestCase;

class NetworkAnalyticsTest extends TestCase
{
    use CreatesApiTokens, RefreshDatabase;

    private function event(string $activity, string $host, ?string $peer, ?string $actor, ?int $port = null, ?string $at = null): void
    {
        LogEvent::create([
            'received_at' => $at ?? now('UTC')->format('Y-m-d H:i:s.u'),
            'source_ip' => '10.0.0.5',
            'hostname' => $host,
            'severity' => 6,
            'app_name' => 'security',
            'protocol' => 'https',
            'format' => 'agent',
            'message' => $activity,
            'raw' => '{}',
            'activity' => $activity,
            'peer_ip' => $peer,
            'port' => $port,
            'actor' => $actor,
        ]);
    }

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/analytics/network')->assertUnauthorized();
    }

    public function test_one_rdp_connection_is_not_counted_once_per_event(): void
    {
        foreach (['rdp_auth', 'rdp_session', 'rdp_logon'] as $activity) {
            $this->event($activity, 'SRV-01', '10.0.0.9', 'ali');
        }
        $this->event('rdp_auth', 'SRV-01', '10.0.0.9', 'ali');
        $this->event('rdp_failed', 'SRV-01', '10.0.0.77', 'admin');

        $data = $this->withToken($this->tokenFor('viewer'))->getJson('/api/analytics/network')
            ->assertOk()->json('data');

        $this->assertSame(2, $data['summary']['rdp_connections']);
        $this->assertSame(1, $data['summary']['rdp_failed']);
        $this->assertSame('10.0.0.9', $data['rdp'][0]['source_ip']);
        $this->assertSame(2, $data['rdp'][0]['connections']);
    }

    public function test_failed_logons_are_grouped_and_old_events_are_ignored(): void
    {
        $this->event('logon_failed', 'WS-01', null, 'hadi');
        $this->event('logon_failed', 'WS-01', null, 'hadi');
        $this->event('logon_failed', 'WS-01', null, 'hadi', null, now('UTC')->subDays(3)->format('Y-m-d H:i:s.u'));

        $data = $this->withToken($this->tokenFor('viewer'))->getJson('/api/analytics/network?hours=24')
            ->assertOk()->json('data');

        $this->assertCount(1, $data['failed_logons']);
        $this->assertSame(2, $data['failed_logons'][0]['attempts']);
        $this->assertSame('hadi', $data['failed_logons'][0]['user']);
    }

    public function test_ssh_sign_ins_are_grouped_per_source_and_user(): void
    {
        $this->event('ssh_logon', 'LNX-01', '10.0.0.9', 'hadi');
        $this->event('ssh_logon', 'LNX-01', '10.0.0.9', 'hadi');
        $this->event('ssh_failed', 'LNX-01', '10.0.0.9', 'hadi');
        $this->event('ssh_failed', 'LNX-01', '10.9.9.9', 'root');
        $this->event('ssh_logoff', 'LNX-01', '10.0.0.9', 'hadi');

        $data = $this->withToken($this->tokenFor('viewer'))->getJson('/api/analytics/network')
            ->assertOk()->json('data');

        $this->assertSame(2, $data['summary']['ssh_connections']);
        $this->assertSame(2, $data['summary']['ssh_failed']);
        $this->assertSame(2, $data['summary']['failed_logons']);
        $this->assertCount(2, $data['ssh']);
        $this->assertSame('10.0.0.9', $data['ssh'][0]['source_ip']);
        $this->assertSame(2, $data['ssh'][0]['connections']);
        $this->assertSame(1, $data['ssh'][0]['failed']);
    }

    public function test_summary_tells_events_with_and_without_activity_apart(): void
    {
        $this->event('rdp_logon', 'SRV-01', '10.0.0.9', 'ali');
        LogEvent::create([
            'received_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'source_ip' => '10.0.0.5', 'hostname' => 'SRV-01',
            'severity' => 6, 'app_name' => 'x', 'protocol' => 'https', 'format' => 'agent', 'message' => 'plain', 'raw' => '{}',
        ]);

        $summary = $this->withToken($this->tokenFor('viewer'))->getJson('/api/analytics/network')
            ->assertOk()->json('data.summary');

        $this->assertSame(2, $summary['total_events']);
        $this->assertSame(1, $summary['activity_events']);
    }

    public function test_talkers_show_direction_and_port(): void
    {
        $this->event('net_out', 'WS-01', '8.8.8.8', null, 443);
        $this->event('net_in', 'SRV-01', '10.0.0.9', null, 3389);

        $data = $this->withToken($this->tokenFor('viewer'))->getJson('/api/analytics/network')
            ->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(['in', 'out'], array_column($data['talkers'], 'direction'));
    }

    public function test_agent_events_fill_structured_columns(): void
    {
        $enrolled = $this->postJson('/api/agent/enroll', [
            'machine_id' => 'MACHINE-ANALYTICS-1', 'hostname' => 'SRV-01', 'platform' => 'Windows',
            'os_version' => 'Windows Server 2022', 'agent_version' => '1.1.0',
        ])->assertCreated()->json();
        Device::findOrFail($enrolled['device_id'])->forceFill(['enrollment_status' => 'approved'])->save();

        $this->withHeader('X-Beacon-Agent-Token', $enrolled['agent_token'])
            ->postJson('/api/devices/'.$enrolled['device_id'].'/events', ['events' => [[
                'category' => 'rdp', 'message' => 'RDP logon', 'severity' => 6,
                'data' => ['activity' => 'rdp_logon', 'peer_ip' => '10.0.0.9', 'port' => 3389, 'actor' => 'ali'],
            ], [
                'category' => 'rdp', 'message' => 'bad port', 'data' => ['port' => 99999],
            ]]])->assertStatus(202);

        $this->assertDatabaseHas('log_events', ['activity' => 'rdp_logon', 'peer_ip' => '10.0.0.9', 'port' => 3389, 'actor' => 'ali']);
        $this->assertDatabaseHas('log_events', ['message' => 'bad port', 'port' => null]);
    }

    public function test_network_feed_lists_every_activity_and_filters_by_service(): void
    {
        $this->event('logon_ok', 'RTR-01', '10.0.0.9', 'ali', 23);
        $this->event('logon_ok', 'SRV-02', '10.0.0.9', 'ali', 22);
        $this->event('net_out', 'WS-01', '8.8.8.8', 'ali', 443);
        $token = $this->tokenFor('viewer');

        $this->withToken($token)->getJson('/api/events?feed=network')->assertOk()->assertJsonCount(3, 'data');
        $this->withToken($token)->getJson('/api/events?feed=network&service=telnet')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.hostname', 'RTR-01');
        $this->withToken($token)->getJson('/api/analytics/network')->assertOk()
            ->assertJsonPath('data.summary.ssh_connections', 1);
    }

    public function test_failed_sign_ins_are_named_after_their_service(): void
    {
        $this->event('logon_failed', 'RTR-01', '10.0.0.9', 'a', 23);
        $this->event('logon_failed', 'RTR-01', '10.0.0.9', 'b', 8291);
        $this->event('logon_failed', 'RTR-01', '10.0.0.9', 'c');
        $this->event('logon_failed', 'WS-01', null, 'd');
        $this->event('radius_reject', 'NAS-01', null, 'e');
        $this->event('sip_auth_failed', 'PBX-01', '10.0.0.9', 'f', 5060);

        $data = $this->withToken($this->tokenFor('viewer'))->getJson('/api/analytics/network')
            ->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(
            ['telnet_failed', 'winbox_failed', 'remote_failed', 'logon_failed', 'radius_reject', 'sip_auth_failed'],
            array_column($data['failed_logons'], 'kind'),
        );
    }

    public function test_network_feed_leaves_out_process_and_file_activity(): void
    {
        $this->event('process_start', 'WS-01', null, 'ali');
        $this->event('dns_query', 'WS-01', '93.184.216.34', null);

        $this->withToken($this->tokenFor('viewer'))->getJson('/api/events?feed=network')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.activity', 'dns_query');
    }

    public function test_rdp_table_shows_a_bare_connection_and_an_nla_failure(): void
    {
        $this->event('rdp_connect', 'WS-01', '10.0.0.9', null, 3389);
        $this->event('net_in', 'WS-02', '10.0.0.9', null, 3389);
        $this->event('net_in', 'WS-03', '10.0.0.7', null, 3389);
        $this->event('logon_failed', 'WS-03', '10.0.0.7', 'admin');

        $rows = collect($this->withToken($this->tokenFor('viewer'))->getJson('/api/analytics/network')
            ->assertOk()->json('data.rdp'))->keyBy('host');

        $this->assertSame(1, $rows['WS-01']['connections']);
        $this->assertSame(1, $rows['WS-02']['connections']);
        $this->assertSame([0, 1, 'admin'], [$rows['WS-03']['connections'], $rows['WS-03']['failed'], $rows['WS-03']['user']]);
        $this->assertCount(3, $rows);
    }
}
