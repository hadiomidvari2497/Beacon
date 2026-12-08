<?php

namespace Tests\Feature;

use App\Ingest\DeviceResolver;
use App\Models\ApiToken;
use App\Models\Device;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private function enroll(string $machineId = 'MACHINE-0001-AAAA'): array
    {
        return $this->postJson('/api/agent/enroll', [
            'machine_id' => $machineId,
            'hostname' => 'WS-ACCOUNTING-01',
            'platform' => 'Windows',
            'os_version' => 'Windows 11 Pro 23H2',
            'agent_version' => '1.0.0',
        ])->assertCreated()->json();
    }

    private function batch(int $count = 2): array
    {
        $events = [];
        for ($i = 0; $i < $count; $i++) {
            $events[] = [
                'occurred_at' => '2026-12-08T09:30:00.123Z',
                'severity' => 5,
                'category' => 'file',
                'message' => 'File deleted: C:\\Users\\ali\\Documents\\report'.$i.'.docx',
                'data' => ['path' => 'C:\\Users\\ali\\Documents\\report'.$i.'.docx', 'action' => 'delete'],
            ];
        }

        return ['events' => $events];
    }

    public function test_agent_can_enroll_with_only_machine_details_and_starts_pending(): void
    {
        $result = $this->enroll();

        $this->assertSame('pending', $result['enrollment_status']);
        $device = Device::firstOrFail();
        $this->assertSame('unapproved', $device->status);
        $this->assertSame(hash('sha256', $result['agent_token']), $device->agent_token_hash);
        $this->assertSame('WS-ACCOUNTING-01', $device->name);
    }

    public function test_the_same_machine_cannot_enroll_twice(): void
    {
        $this->enroll();

        $this->postJson('/api/agent/enroll', [
            'machine_id' => 'MACHINE-0001-AAAA',
            'hostname' => 'WS-ACCOUNTING-01',
        ])->assertStatus(409);

        $this->assertSame(1, Device::count());
    }

    public function test_enrollment_rejects_malformed_machine_ids(): void
    {
        $this->postJson('/api/agent/enroll', ['machine_id' => 'bad id!', 'hostname' => 'x'])
            ->assertStatus(422);
    }

    public function test_enrollment_can_be_disabled(): void
    {
        config(['beacon.enrollment.enabled' => false]);

        $this->postJson('/api/agent/enroll', ['machine_id' => 'MACHINE-0001-AAAA', 'hostname' => 'x'])
            ->assertForbidden();
    }

    public function test_pending_agents_are_capped(): void
    {
        config(['beacon.enrollment.max_pending' => 1]);
        $this->enroll('MACHINE-0001-AAAA');

        $this->postJson('/api/agent/enroll', ['machine_id' => 'MACHINE-0002-BBBB', 'hostname' => 'second'])
            ->assertStatus(429);
    }

    public function test_pending_device_events_are_refused_until_approved(): void
    {
        $result = $this->enroll();

        $this->withHeader('X-Beacon-Agent-Token', $result['agent_token'])
            ->postJson('/api/devices/'.$result['device_id'].'/events', $this->batch())
            ->assertForbidden()
            ->assertJsonPath('status', 'pending_approval');

        $this->assertDatabaseCount('log_events', 0);
    }

    public function test_events_require_a_valid_device_token(): void
    {
        $result = $this->enroll();

        $this->withHeader('X-Beacon-Agent-Token', 'wrong')
            ->postJson('/api/devices/'.$result['device_id'].'/events', $this->batch())
            ->assertUnauthorized();
    }

    public function test_approved_device_events_are_stored_with_structured_raw_payload(): void
    {
        $result = $this->enroll();
        Device::findOrFail($result['device_id'])->forceFill(['enrollment_status' => 'approved'])->save();

        $this->withHeader('X-Beacon-Agent-Token', $result['agent_token'])
            ->postJson('/api/devices/'.$result['device_id'].'/events', $this->batch(3))
            ->assertStatus(202)
            ->assertJsonPath('accepted', 3);

        $this->assertDatabaseCount('log_events', 3);
        $this->assertDatabaseHas('log_events', [
            'device_id' => $result['device_id'],
            'app_name' => 'file',
            'protocol' => 'https',
            'format' => 'agent',
            'severity' => 5,
            'hostname' => 'WS-ACCOUNTING-01',
        ]);

        $row = DB::table('log_events')->first();
        $this->assertSame('2026-12-08 09:30:00.123000', $row->occurred_at);
        $this->assertSame('delete', json_decode($row->raw, true)['data']['action']);
        $this->assertNotNull(Device::first()->last_seen_at);
    }

    public function test_batches_are_validated(): void
    {
        $result = $this->enroll();
        Device::findOrFail($result['device_id'])->forceFill(['enrollment_status' => 'approved'])->save();

        $this->withHeader('X-Beacon-Agent-Token', $result['agent_token'])
            ->postJson('/api/devices/'.$result['device_id'].'/events', ['events' => []])
            ->assertStatus(422);

        $this->withHeader('X-Beacon-Agent-Token', $result['agent_token'])
            ->postJson('/api/devices/'.$result['device_id'].'/events', ['events' => [['category' => 'file']]])
            ->assertStatus(422);
    }

    public function test_heartbeat_reports_enrollment_status_so_the_agent_can_detect_approval(): void
    {
        $result = $this->enroll();

        $this->withHeader('X-Beacon-Agent-Token', $result['agent_token'])
            ->postJson('/api/devices/'.$result['device_id'].'/heartbeat', ['agent_version' => '1.0.0'])
            ->assertOk()
            ->assertJsonPath('enrollment_status', 'pending');
    }

    public function test_operator_can_approve_a_pending_device(): void
    {
        $result = $this->enroll();
        $role = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $user = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'correct horse battery staple']);
        $user->roles()->attach($role);
        $secret = Str::random(40);
        $token = ApiToken::create([
            'user_id' => $user->id,
            'name' => 'approval-test',
            'token_hash' => hash('sha256', $secret),
            'abilities' => ['*'],
        ]);

        $this->withToken($token->id.'|'.$secret)
            ->patchJson('/api/devices/'.$result['device_id'], ['approved' => true])
            ->assertOk()
            ->assertJsonPath('data.enrollment_status', 'approved');

        $this->withHeader('X-Beacon-Agent-Token', $result['agent_token'])
            ->postJson('/api/devices/'.$result['device_id'].'/events', $this->batch(1))
            ->assertStatus(202);
    }

    public function test_syslog_is_not_attributed_to_a_device_that_is_still_pending(): void
    {
        $result = $this->enroll();
        $device = Device::findOrFail($result['device_id']);
        $device->forceFill(['ip_address' => '192.0.2.50'])->save();

        $resolver = new DeviceResolver(0);
        $this->assertNull($resolver->resolve('192.0.2.50'));

        $device->forceFill(['enrollment_status' => 'approved'])->save();
        $resolver->refresh();
        $this->assertSame($device->id, $resolver->resolve('192.0.2.50')['device_id']);
    }
}
