<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Monitoring\IcmpProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeviceAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private function createIcmpDevice(array $attributes = []): Device
    {
        return Device::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'name' => 'Cisco Switch',
            'platform' => 'cisco',
            'ip_address' => '192.0.2.10',
            'availability_method' => 'icmp',
            'agent_token_hash' => hash('sha256', Str::random(64)),
        ], $attributes));
    }

    public function test_icmp_device_status_uses_probe_results_instead_of_syslog_activity(): void
    {
        $device = $this->createIcmpDevice([
            'last_seen_at' => now()->subHours(2),
            'last_probe_at' => now()->subMinute(),
            'last_probe_success_at' => now()->subMinute(),
        ]);

        $this->assertSame('online', $device->status);

        $device->forceFill([
            'last_probe_at' => now(),
            'last_probe_success_at' => now()->subMinutes(3),
        ])->save();

        $this->assertSame('offline', $device->fresh()->status);
    }

    public function test_agent_device_status_keeps_using_agent_heartbeat(): void
    {
        $device = $this->createIcmpDevice([
            'availability_method' => 'agent',
            'last_seen_at' => now()->subMinute(),
            'last_probe_success_at' => now()->subHours(2),
        ]);

        $this->assertSame('online', $device->status);
    }

    public function test_probe_command_updates_reachability_without_changing_last_log_time(): void
    {
        $lastLog = now()->subHours(2);
        $device = $this->createIcmpDevice(['last_seen_at' => $lastLog]);

        $probe = new class extends IcmpProbe
        {
            public function isReachable(string $ipAddress): bool
            {
                return $ipAddress === '192.0.2.10';
            }
        };
        $this->app->instance(IcmpProbe::class, $probe);

        $this->artisan('beacon:devices-probe')->assertSuccessful();

        $device->refresh();
        $this->assertSame($lastLog->toDateTimeString(), $device->last_seen_at->toDateTimeString());
        $this->assertNotNull($device->last_probe_at);
        $this->assertNotNull($device->last_probe_success_at);
        $this->assertSame('online', $device->status);
    }
}
