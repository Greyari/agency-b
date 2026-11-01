<?php

namespace Tests\Integration;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/** PostgreSQL keeps index and constraint names through a table or column rename; the B3 migration renames them itself. */
final class JobOrderRenameCatalogTest extends PostgresTestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_10_29_100002_rename_port_calls_to_job_orders.php';

    /** @param list<string> $tables  @return list<string> every constraint and index name on those tables */
    private function names(array $tables): array
    {
        $list = '{'.implode(',', $tables).'}';

        return collect(DB::select(
            'select c.conname as name from pg_constraint c join pg_class t on t.oid = c.conrelid '
            .'where t.relname::text = any(?::text[]) '
            .'union select indexname as name from pg_indexes where tablename::text = any(?::text[])',
            [$list, $list],
        ))->pluck('name')->all();
    }

    public function test_every_index_and_constraint_is_named_after_job_orders(): void
    {
        $names = $this->names(['job_orders', 'follow_ups', 'invoices']);

        $this->assertSame([], array_values(array_filter($names, fn (string $n) => str_contains($n, 'port_call'))));

        foreach ([
            'job_orders_pkey', 'job_orders_agency_vessel_id_foreign', 'job_orders_agency_vessel_id_index',
            'job_orders_owner_id_index', 'job_orders_status_index', 'job_orders_eta_index',
            'follow_ups_job_order_id_foreign', 'follow_ups_job_order_id_index',
            'invoices_job_order_id_foreign', 'invoices_job_order_id_index',
        ] as $expected) {
            $this->assertContains($expected, $names);
        }
    }

    public function test_the_migration_rolls_back_and_forward_cleanly(): void
    {
        $migration = require database_path('migrations/'.self::MIGRATION);

        $migration->down();
        $old = $this->names(['port_calls', 'follow_ups', 'invoices']);
        $this->assertContains('port_calls_pkey', $old);
        $this->assertContains('invoices_port_call_id_foreign', $old);
        $this->assertSame([], array_values(array_filter($old, fn (string $n) => str_contains($n, 'job_order'))));

        $migration->up();
        $this->assertContains('job_orders_pkey', $this->names(['job_orders', 'follow_ups', 'invoices']));
    }
}
