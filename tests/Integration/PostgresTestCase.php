<?php

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tests that only PostgreSQL can prove: row locks, constraint names, type errors SQLite forgives.
 * On another driver they skip, unless INTEGRATION_REQUIRE_PG is set, as it is in CI, where they fail instead.
 */
abstract class PostgresTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $message = 'PostgreSQL only (driver: '.DB::getDriverName().'). See tests/Integration/README.md.';

            if (filter_var(env('INTEGRATION_REQUIRE_PG', false), FILTER_VALIDATE_BOOL)) {
                $this->fail($message);
            }

            $this->markTestSkipped($message);
        }
    }
}
