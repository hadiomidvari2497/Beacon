<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Device;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RemoteAgentInstallationTest extends TestCase
{
    use RefreshDatabase;

    private function authenticatedAs(string $role = 'admin'): string
    {
        $roleModel = Role::create(['name' => ucfirst($role), 'slug' => $role]);
        $user = User::create([
            'name' => 'SSH Installer',
            'email' => $role.'@ssh-test.example',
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

        return $token->id.'|'.$secret;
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

    #[Test]
    public function testLocalhostTargetIsRejected(): void
    {
        $token = $this->authenticatedAs();
        $device = $this->device();

        $this->withToken($token)
            ->postJson('/api/devices/'.$device->id.'/ssh/test', [
                ...$this->credentials(),
                'host' => '127.0.0.1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('host');
    }

    #[Test]
    public function testViewerCannotTestSshInstallation(): void
    {
        $token = $this->authenticatedAs('viewer');
        $device = $this->device();

        $this->withToken($token)
            ->postJson('/api/devices/'.$device->id.'/ssh/test', $this->credentials())
            ->assertForbidden();
    }
}
