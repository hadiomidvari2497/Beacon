<?php

namespace Tests\Feature;

use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesApiTokens;
use Tests\TestCase;

class AgentHealthTest extends TestCase
{
    use CreatesApiTokens, RefreshDatabase;

    private function device(string $secret): Device
    {
        return Device::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'WS-01',
            'platform' => 'Windows',
            'agent_token_hash' => hash('sha256', $secret),
            'enrollment_status' => 'approved',
        ]);
    }

    public function test_heartbeat_stores_health_and_flags_problems(): void
    {
        $secret = Str::random(64);
        $device = $this->device($secret);

        $this->withHeader('X-Beacon-Agent-Token', $secret)
            ->postJson('/api/devices/'.$device->id.'/heartbeat', [
                'agent_version' => '1.1.0',
                'health' => [
                    'channels_active' => 12,
                    'channels_failed' => null,
                    'audit_gaps' => ['Logon'],
                    'spool_bytes' => 10,
                    'dropped_total' => 0,
                ],
            ])->assertOk();

        $fresh = $device->fresh();
        $this->assertSame(12, $fresh->agent_health['channels_active']);
        $this->assertNotNull($fresh->agent_health_at);
        $this->assertSame(['audit_off'], $fresh->health_issues);

        $this->withToken($this->tokenFor('operator'))->getJson('/api/devices/'.$device->id)
            ->assertOk()
            ->assertJsonPath('data.health_issues', ['audit_off']);
    }

    public function test_healthy_agent_has_no_issues_and_a_heartbeat_without_health_keeps_the_last_report(): void
    {
        $secret = Str::random(64);
        $device = $this->device($secret);
        $url = '/api/devices/'.$device->id.'/heartbeat';

        $this->withHeader('X-Beacon-Agent-Token', $secret)
            ->postJson($url, ['health' => ['audit_gaps' => [], 'spool_bytes' => 0]])->assertOk();
        $this->assertSame([], $device->fresh()->health_issues);

        $this->withHeader('X-Beacon-Agent-Token', $secret)->postJson($url, ['agent_version' => '1.1.0'])->assertOk();
        $this->assertNotNull($device->fresh()->agent_health);
    }

    public function test_oversized_health_is_ignored(): void
    {
        $secret = Str::random(64);
        $device = $this->device($secret);

        $this->withHeader('X-Beacon-Agent-Token', $secret)
            ->postJson('/api/devices/'.$device->id.'/heartbeat', ['health' => ['blob' => str_repeat('x', 20000)]])
            ->assertOk();

        $this->assertNull($device->fresh()->agent_health);
    }

    public function test_heartbeat_does_not_replace_an_address_set_in_the_panel(): void
    {
        $secret = Str::random(64);
        $device = $this->device($secret);
        $device->forceFill(['ip_address' => '192.0.2.50'])->save();

        $this->withHeader('X-Beacon-Agent-Token', $secret)
            ->postJson('/api/devices/'.$device->id.'/heartbeat')->assertOk();

        $this->assertSame('192.0.2.50', $device->fresh()->ip_address);
    }

    public function test_heartbeat_updates_the_address_of_a_self_enrolled_machine(): void
    {
        $secret = Str::random(64);
        $device = $this->device($secret);
        $device->forceFill(['machine_id' => 'machine-0001', 'ip_address' => '192.0.2.50'])->save();

        $this->withHeader('X-Beacon-Agent-Token', $secret)
            ->postJson('/api/devices/'.$device->id.'/heartbeat')->assertOk();

        $this->assertSame('127.0.0.1', $device->fresh()->ip_address);
    }
}
