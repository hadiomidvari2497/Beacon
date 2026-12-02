<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['name' => 'Administrator', 'slug' => 'admin'],
            ['name' => 'Operator', 'slug' => 'operator'],
            ['name' => 'Viewer', 'slug' => 'viewer'],
        ] as $role) {
            Role::updateOrCreate(['slug' => $role['slug']], ['name' => $role['name']]);
        }
    }
}
