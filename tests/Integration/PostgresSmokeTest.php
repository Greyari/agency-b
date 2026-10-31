<?php

namespace Tests\Integration;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

final class PostgresSmokeTest extends PostgresTestCase
{
    use RefreshDatabase;

    public function test_the_suite_runs_on_a_migrated_postgresql_database(): void
    {
        $this->assertSame('pgsql', DB::getDriverName());
        $this->assertSame(1, (int) DB::selectOne('select 1 as one')->one);
    }
}
