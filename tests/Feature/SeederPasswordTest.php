<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AgencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/**
 * AgencySeeder used to fall back to a literal password committed to git, and to reset every
 * operator account to it on each run. Both are gone; these tests pin that.
 */
class SeederPasswordTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Runs $callback with SEED_USER_PASSWORD set to $value in every layer env() reads
     * (null = absent), then restores the previous value. Going through the real environment
     * is the point: asserting on a config value the test just wrote would pass whether or not
     * the fallback survived.
     */
    private function withSeedPassword(?string $value, callable $callback): void
    {
        $saved = $_SERVER['SEED_USER_PASSWORD'] ?? $_ENV['SEED_USER_PASSWORD'] ?? (getenv('SEED_USER_PASSWORD') ?: null);

        $apply = function (?string $v): void {
            if ($v === null) {
                unset($_SERVER['SEED_USER_PASSWORD'], $_ENV['SEED_USER_PASSWORD']);
                putenv('SEED_USER_PASSWORD');

                return;
            }

            $_SERVER['SEED_USER_PASSWORD'] = $_ENV['SEED_USER_PASSWORD'] = $v;
            putenv("SEED_USER_PASSWORD={$v}");
        };

        $apply($value);

        try {
            $callback();
        } finally {
            $apply($saved);
        }
    }

    /** Same as withSeedPassword(), for SEED_ADMIN_EMAIL. */
    private function withAdminEmail(?string $value, callable $callback): void
    {
        $saved = getenv('SEED_ADMIN_EMAIL') ?: null;
        $apply = function (?string $v): void {
            if ($v === null) {
                unset($_SERVER['SEED_ADMIN_EMAIL'], $_ENV['SEED_ADMIN_EMAIL']);
                putenv('SEED_ADMIN_EMAIL');

                return;
            }
            $_SERVER['SEED_ADMIN_EMAIL'] = $_ENV['SEED_ADMIN_EMAIL'] = $v;
            putenv("SEED_ADMIN_EMAIL={$v}");
        };

        $apply($value);
        try {
            $callback();
        } finally {
            $apply($saved);
        }
    }

    public function test_production_seeds_one_admin_named_by_the_environment(): void
    {
        $this->app['env'] = 'production';

        // Called directly: db:seed itself asks for confirmation in production.
        $this->withAdminEmail('owner@aslmarine.com', fn () => (new AgencySeeder)->run());

        $admin = User::sole();
        $this->assertSame('owner@aslmarine.com', $admin->email);
        $this->assertSame('Admin', $admin->role);
        $this->assertTrue(Hash::check(env('SEED_USER_PASSWORD'), $admin->password));
    }

    public function test_production_refuses_to_seed_without_an_admin_email(): void
    {
        $this->app['env'] = 'production';

        $this->withAdminEmail(null, function () {
            try {
                (new AgencySeeder)->run();
                $this->fail('AgencySeeder ran in production without SEED_ADMIN_EMAIL.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('SEED_ADMIN_EMAIL', $e->getMessage());
            }
        });

        $this->assertDatabaseCount('users', 0);
    }

    public function test_seeder_refuses_to_run_without_a_seed_password(): void
    {
        $this->withSeedPassword(null, function () {
            try {
                $this->seed(AgencySeeder::class);
                $this->fail('AgencySeeder ran without SEED_USER_PASSWORD.');
            } catch (RuntimeException $e) {
                // Whoever hits this is usually mid-cutover; the message must name the setting.
                $this->assertStringContainsString('SEED_USER_PASSWORD', $e->getMessage());
            }
        });

        $this->assertDatabaseCount('users', 0);
    }

    public function test_seeder_refuses_an_empty_seed_password(): void
    {
        // The realistic failure is an app setting whose Key Vault reference did not resolve,
        // not an absent variable. That must abort too, not create accounts with a blank password.
        $this->withSeedPassword('', function () {
            $this->expectException(RuntimeException::class);
            $this->seed(AgencySeeder::class);
        });
    }

    public function test_seeder_creates_operator_accounts_with_the_supplied_password(): void
    {
        $password = 'Seeded@Password9';

        $this->withSeedPassword($password, function () use ($password) {
            $this->seed(AgencySeeder::class);

            foreach (['admin@agency.local' => 'Admin', 'ops@agency.local' => 'Ops', 'finance@agency.local' => 'Finance', 'pr@agency.local' => 'PR'] as $email => $role) {
                $user = User::where('email', $email)->first();

                $this->assertNotNull($user, "{$email} was not seeded.");
                $this->assertSame($role, $user->role);
                $this->assertTrue((bool) $user->is_active);
                $this->assertTrue(Hash::check($password, $user->password));
            }

            // The removed default must not survive as a second credential.
            $this->assertFalse(Hash::check('Agency@12345', (string) User::where('email', 'admin@agency.local')->value('password')));
        });
    }

    public function test_a_second_run_does_not_touch_an_existing_account(): void
    {
        $this->seed(AgencySeeder::class);

        $admin = User::where('email', 'admin@agency.local')->firstOrFail();
        $admin->forceFill(['password' => 'ChangedByOperator@9'])->save();

        $this->seed(AgencySeeder::class);

        $this->assertTrue(
            Hash::check('ChangedByOperator@9', $admin->fresh()->password),
            'Re-seeding reset an operator password that had been changed on purpose.',
        );
    }
}
