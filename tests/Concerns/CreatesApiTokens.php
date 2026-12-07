<?php

namespace Tests\Concerns;

use App\Models\ApiToken;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Str;

trait CreatesApiTokens
{
    private function tokenFor(string $role): string
    {
        $roleModel = Role::firstOrCreate(['slug' => $role], ['name' => ucfirst($role)]);
        $user = User::create([
            'name' => 'Test '.$role,
            'email' => $role.'-'.Str::random(6).'@example.test',
            'password' => 'correct horse battery staple',
        ]);
        $user->roles()->attach($roleModel);

        $secret = Str::random(40);
        $token = ApiToken::create([
            'user_id' => $user->id,
            'name' => 'test-token',
            'token_hash' => hash('sha256', $secret),
            'abilities' => ['*'],
        ]);

        return $token->id.'|'.$secret;
    }
}
