<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class AgencySeeder extends Seeder
{
    public function run(): void
    {
        // Dev default — override with SEED_USER_PASSWORD on shared/test servers.
        $password = env('SEED_USER_PASSWORD', 'Agency@12345');

        foreach ([
            ['admin@agency.local', 'Agency Administrator', 'Admin'],
            ['ops@agency.local', 'Agency Ops (Ships & Marketing)', 'Ops'],
            ['finance@agency.local', 'Agency Finance (Invoicing)', 'Finance'],
        ] as [$email, $name, $role]) {
            User::updateOrCreate(
                ['email' => $email],
                ['name' => $name, 'role' => $role, 'password' => $password, 'is_active' => true],
            );
        }
    }
}
