<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\PortCall;
use Database\Seeders\E2eFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class E2eFixtureSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_the_requested_volume_and_is_idempotent(): void
    {
        (new E2eFixtureSeeder)->withCounts(12, 8, 10)->run();

        $this->assertSame(12, Client::count());
        $this->assertSame(8, AgencyVessel::count());
        $this->assertSame(10, PortCall::count());

        // A second run only tops up what is missing.
        (new E2eFixtureSeeder)->withCounts(15, 8, 10)->run();

        $this->assertSame(15, Client::count());
        $this->assertSame(8, AgencyVessel::count());
        $this->assertSame(10, PortCall::count());
    }

    public function test_it_refuses_to_run_outside_sqlite(): void
    {
        config(['database.default' => 'pgsql']);

        try {
            (new E2eFixtureSeeder)->run();
            $this->fail('The seeder ran against a non-SQLite connection.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('only runs on SQLite', $e->getMessage());
        } finally {
            // RefreshDatabase rolls back on the default connection during teardown.
            config(['database.default' => 'sqlite']);
        }
    }
}
