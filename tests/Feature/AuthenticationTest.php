<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_login_and_receive_a_hashed_bearer_token(): void
    {
        $user = User::create([
            'name' => 'Beacon Admin',
            'email' => 'admin@example.test',
            'password' => 'correct horse battery staple',
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'admin@example.test',
            'password' => 'correct horse battery staple',
            'token_name' => 'integration-test',
        ]);

        $response->assertCreated()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $user->id);

        $plainTextToken = $response->json('access_token');
        [$tokenId, $secret] = explode('|', $plainTextToken, 2);

        $this->assertDatabaseHas('api_tokens', [
            'id' => $tokenId,
            'user_id' => $user->id,
            'name' => 'integration-test',
            'token_hash' => hash('sha256', $secret),
        ]);
        $this->assertDatabaseMissing('api_tokens', ['token_hash' => $secret]);

        $this->withToken($plainTextToken)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'admin@example.test');
    }

    public function test_invalid_credentials_are_rejected(): void
    {
        User::create([
            'name' => 'Beacon User',
            'email' => 'user@example.test',
            'password' => 'correct horse battery staple',
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'user@example.test',
            'password' => 'incorrect password',
        ])->assertUnprocessable();
    }

    public function test_logout_revokes_the_current_token(): void
    {
        $user = User::create([
            'name' => 'Beacon User',
            'email' => 'user@example.test',
            'password' => 'correct horse battery staple',
        ]);
        $secret = 'test-secret-value';
        $token = ApiToken::create([
            'user_id' => $user->id,
            'name' => 'test',
            'token_hash' => hash('sha256', $secret),
            'abilities' => ['*'],
        ]);
        $plainTextToken = $token->id.'|'.$secret;

        $this->withToken($plainTextToken)->postJson('/api/auth/logout')->assertOk();
        $this->withToken($plainTextToken)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_role_middleware_allows_admin_and_rejects_viewer(): void
    {
        $adminRole = Role::create(['name' => 'Administrator', 'slug' => 'admin']);
        $viewerRole = Role::create(['name' => 'Viewer', 'slug' => 'viewer']);

        $admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => Hash::make('correct horse battery staple'),
        ]);
        $admin->roles()->attach($adminRole);

        $viewer = User::create([
            'name' => 'Viewer',
            'email' => 'viewer@example.test',
            'password' => Hash::make('correct horse battery staple'),
        ]);
        $viewer->roles()->attach($viewerRole);

        $adminSecret = 'admin-token-secret';
        $adminToken = ApiToken::create([
            'user_id' => $admin->id,
            'name' => 'test',
            'token_hash' => hash('sha256', $adminSecret),
            'abilities' => ['*'],
        ]);
        $viewerSecret = 'viewer-token-secret';
        $viewerToken = ApiToken::create([
            'user_id' => $viewer->id,
            'name' => 'test',
            'token_hash' => hash('sha256', $viewerSecret),
            'abilities' => ['*'],
        ]);

        $this->withToken($adminToken->id.'|'.$adminSecret)
            ->getJson('/api/admin/access-check')
            ->assertOk();

        $this->withToken($viewerToken->id.'|'.$viewerSecret)
            ->getJson('/api/admin/access-check')
            ->assertForbidden();
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $user = User::create([
            'name' => 'Expired User',
            'email' => 'expired@example.test',
            'password' => 'correct horse battery staple',
        ]);
        $secret = 'expired-token-secret';
        $token = ApiToken::create([
            'user_id' => $user->id,
            'name' => 'expired',
            'token_hash' => hash('sha256', $secret),
            'abilities' => ['*'],
            'expires_at' => now()->subMinute(),
        ]);

        $this->withToken($token->id.'|'.$secret)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_protected_routes_reject_missing_or_invalid_tokens(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized();
        $this->withToken('invalid-token')->getJson('/api/auth/me')->assertUnauthorized();
    }
}
