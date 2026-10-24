<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class AgencySeeder extends Seeder
{
    public function run(): void
    {
        // No fallback on purpose. The literal default this used to carry was a credential
        // published in git for admin@agency.local on every environment that forgot to
        // override it. Failing loudly is the only outcome nobody can ignore by accident.
        $password = env('SEED_USER_PASSWORD');

        if (! is_string($password) || $password === '') {
            throw new RuntimeException(
                'SEED_USER_PASSWORD is not set. AgencySeeder refuses to create operator accounts '
                .'with a built-in password. Set it in the environment (an app setting on Azure, '
                .'.env locally) and run db:seed again.'
            );
        }

        foreach ([
            ['admin@agency.local', 'Agency Administrator', 'Admin'],
            ['ops@agency.local', 'Agency Ops (Ships & Marketing)', 'Ops'],
            ['finance@agency.local', 'Agency Finance (Invoicing)', 'Finance'],
            ['pr@agency.local', 'Agency PR (Public Relations)', 'PR'],
        ] as [$email, $name, $role]) {
            // Create only. With the password in an updateOrCreate payload every re-run reset
            // these accounts to SEED_USER_PASSWORD, silently undoing a password an operator
            // had changed while their tokens stayed valid.
            User::firstOrCreate(
                ['email' => $email],
                ['name' => $name, 'role' => $role, 'password' => $password, 'is_active' => true],
            );
        }
    }
}
