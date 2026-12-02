<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Device;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeviceManagementTest extends TestCase
{
    use RefreshDatabase;

    private function authenticatedAs(string $role = 'admin'): string
    {
        $roleModel = Role::create(['name' => ucfirst($role), 'slug' => $role]);
        $user = User::create([
            'name' => 'Beacon Operator',
            'email' => $role.'@example.test',
            'password' => 'correct horse battery staple',
        ]);
        $user->roles()->attach($roleModel);

        $secret = Str::random(40);
        $token = ApiToken::create([
            'user_id' => $user->id,
            'name' => 'device-management-test',
            'token_hash' => hash('sha256', $secret),
            'abilities' => ['*'],
        ]);

        return $token->id.'|'.$secret;
    }

    public function test_admin_can_register_device_and_receive_one_time_agent_token(): void
    {
        $token = $this->authenticatedAs();

        $response = $this->withToken($token)->postJson('/api/devices', [
            'name' => 'Production Web 01',
            'hostname' => 'web-01.example.test',
            'platform' => 'windows',
            'ip_address' => '192.0.2.10',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Production Web 01')
            ->assertJsonPath('data.status', 'pending');

        $secret = $response->json('agent_token');
        $device = Device::firstOrFail();

        $this->assertNotEmpty($secret);
        $this->assertSame(hash('sha256', $secret), $device->agent_token_hash);
        $this->assertArrayNotHasKey('agent_token_hash', $response->json('data'));
    }

    public function test_device_heartbeat_requires_its_agent_token_and_updates_last_seen(): void
    {
        $secret = Str::random(64);
        $device = Device::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Linux Node',
            'platform' => 'linux',
            'agent_token_hash' => hash('sha256', $secret),
        ]);

        $this->postJson('/api/devices/'.$device->id.'/heartbeat', [
            'agent_version' => '1.0.0',
        ])->assertUnauthorized();

        $this->withHeader('X-Beacon-Agent-Token', $secret)
            ->postJson('/api/devices/'.$device->id.'/heartbeat', ['agent_version' => '1.0.0'])
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $this->assertNotNull($device->fresh()->last_seen_at);
        $this->assertSame('1.0.0', $device->fresh()->agent_version);
        $this->assertSame('online', $device->fresh()->status);
    }

    public function test_disabled_device_cannot_send_heartbeat(): void
    {
        $secret = Str::random(64);
        $device = Device::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Disabled Node',
            'platform' => 'linux',
            'agent_token_hash' => hash('sha256', $secret),
            'disabled_at' => now(),
        ]);

        $this->withHeader('X-Beacon-Agent-Token', $secret)
            ->postJson('/api/devices/'.$device->id.'/heartbeat')
            ->assertUnauthorized();
    }

    public function test_operator_can_create_sources_and_sources_are_scoped_to_device(): void
    {
        $token = $this->authenticatedAs('operator');
        $secret = Str::random(64);
        $device = Device::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'App Server',
            'platform' => 'linux',
            'agent_token_hash' => hash('sha256', $secret),
        ]);

        $response = $this->withToken($token)->postJson('/api/devices/'.$device->id.'/sources', [
            'name' => 'Nginx Access',
            'type' => 'file',
            'config' => ['path' => '/var/log/nginx/access.log'],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.type', 'file')
            ->assertJsonPath('data.status', 'active');

        $this->assertDatabaseHas('sources', [
            'device_id' => $device->id,
            'name' => 'Nginx Access',
        ]);
    }

    public function test_viewer_cannot_manage_devices(): void
    {
        $token = $this->authenticatedAs('viewer');

        $this->withToken($token)->getJson('/api/devices')->assertForbidden();
    }

    public function test_invalid_source_type_is_rejected(): void
    {
        $token = $this->authenticatedAs();
        $secret = Str::random(64);
        $device = Device::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'App Server',
            'platform' => 'linux',
            'agent_token_hash' => hash('sha256', $secret),
        ]);

        $this->withToken($token)->postJson('/api/devices/'.$device->id.'/sources', [
            'name' => 'Unknown Source',
            'type' => 'unsupported',
        ])->assertUnprocessable();
    }
}
