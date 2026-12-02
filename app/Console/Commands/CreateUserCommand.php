<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class CreateUserCommand extends Command
{
    protected $signature = 'beacon:user-create {name} {email} {--role=admin}';

    protected $description = 'Create a Beacon user and assign a role';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        $email = (string) $this->argument('email');
        $roleSlug = (string) $this->option('role');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('A valid email address is required.');

            return self::FAILURE;
        }

        $password = $this->secret('Password (minimum 12 characters)');

        if (! is_string($password) || strlen($password) < 12) {
            $this->error('Password must contain at least 12 characters.');

            return self::FAILURE;
        }

        $role = Role::where('slug', $roleSlug)->first();

        if (! $role) {
            $this->error("Role [{$roleSlug}] does not exist. Run database seeders first.");

            return self::FAILURE;
        }

        $user = User::updateOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => Hash::make($password)]
        );
        $user->roles()->syncWithoutDetaching([$role->id]);

        $this->info("User [{$email}] is ready with role [{$roleSlug}].");

        return self::SUCCESS;
    }
}
