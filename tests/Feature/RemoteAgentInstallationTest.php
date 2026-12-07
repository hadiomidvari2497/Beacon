<?php

namespace Tests\\Feature;

use App\\Models\\ApiToken;
use App\\Models\\Device;
use App\\Models\\Role;
use App\\Models\\User;
use App\\Services\\RemoteAgentInstaller;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Str;
use Mockery;
use Tests\\TestCase;

class RemoteAgentInstallationTest extends TestCase
{
    use RefreshDatabase;

    private function authenticatedAs(string $role = 'admin'): string
    {
        $roleModel = Role::create(['name' => ucfirst($role), 'slug' => $role]);
        $user = User::create([
            'name' => 'SSH Installer',
            'email' => $role . '@ssh-test.example',
            'password' => 'correct horse battery staple',
        ]);
        $user->roles()->attach($roleModel);

        $secret = Str::random(40);
        $token = ApiToken::create([
            'user_id' => $user->id,
            'name' => 'ssh-install-test',
            'token_hash' => hash('sha256', $secret),
            'abilities' => ['*'],
        ]);

        return $token->id . '|' . $secret;
    }

    private function device(): Device
    {
        return Device::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Linux Test Host',
            'platform' => 'linux',
            'agent_token_hash' => hash('sha256', Str::random(64)),
        ]);
    }

    private function credentials(): array
    {
        return [
            'host' => '192.0.2.10',
            'port' => 22,
            'username' => 'root',
            'auth_type' => 'password',
            'password' => 'test-password',
        ];
    }

    public function test_admin_can_test_ssh_and_receive_host_fingerprint(): void
    {
        $token = $this->authenticatedAs();
        $device = $this->device();

        $installer = Mockery::mock(RemoteAgentInstaller::class);
        $installer->shouldReceive('testConnection')
            ->once()
            ->with($this->credentials())
            ->andReturn('SHA256:verified-host-fingerprint');
        $this->app->instance(RemoteAgentInstaller::class, $installer);

        $this->withToken($token)
            ->postJson('/api/devices/' . $device->id . '/ssh/test', $this->credentials())
            ->assertOk()
            ->assertJsonPath('status', 'connected')
            ->assertJsonPath('host_key_fingerprint', 'SHA256:verified-host-fingerprint');
    }

    public function test_admin_can_start_install_after_confirming_host_fingerprint(): void
    {
        $token = $this->authenticatedAs();
        $device = $this->device();
        $credentials = $this->credentials();
        $agentToken = Str::random(64);

        $installer = Mockery::mock(RemoteAgentInstaller::class);
        $installer->shouldReceive('install')
            ->once()
            ->with($credentials, 'SHA256:verified-host-fingerprint', $device->id, $agentToken)
            ->andReturn(['status' => 'installed', 'output' => 'Beacon Agent installed with systemd.']);
        $this->app->instance(RemoteAgentInstaller::class, $installer);

        $this->withToken($token)
            ->postJson('/api/devices/' . $device->id . '/ssh/install', [
                ...$credentials,
                'host_key_fingerprint' => 'SHA256:verified-host-fingerprint',
                'agent_token' => $agentToken,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'installed');
    }

    public function test_ssh_installation_rejects_localhost_targets(): void
    {
        $token = $this->authenticatedAs();
        $device = $this->device();

        $this->withToken($token)
            ->postJson('/api/devices/' . $device->id . '/ssh/test', [
                ...$this->credentials(),
                'host' => '127.0.0.1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('host');
    }

    public function test_viewer_cannot_test_ssh_installation(): void
    {
        $token = $this->authenticatedAs('viewer');
        $device = $this->device();

        $this->withToken($token)
            ->postJson('/api/devices/' . $device->id . '/ssh/test', $this->credentials())
            ->assertForbidden();
    }
}
