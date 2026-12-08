<?php

namespace Tests\Integration;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Class JobOrderRenameCatalogTest
 * ============================================================================
 * Deskripsi: Memverifikasi pada katalog sistem PostgreSQL bahwa seluruh
 * constraint dan indeks pada `job_orders`, `follow_ups`, dan `invoices`
 * menggunakan penamaan `job_orders` (tanpa sisa penamaan `port_call`)
 * serta mendukung rollback/reapply migrasi konsolidasi secara bersih.
 * ============================================================================
 */
final class JobOrderRenameCatalogTest extends PostgresTestCase
{
    use RefreshDatabase;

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
            'job_orders_jo_number_unique', 'job_orders_marketing_pic_id_index', 'job_orders_ops_pic_id_index',
            'follow_ups_job_order_id_foreign', 'follow_ups_job_order_id_index',
            'invoices_job_order_id_foreign', 'invoices_job_order_id_index',
        ] as $expected) {
            $this->assertContains($expected, $names);
        }
    }

    public function test_the_consolidated_migrations_roll_back_and_forward_cleanly_on_postgres(): void
    {
        $invoicing = require database_path('migrations/2026_07_04_200007_create_invoicing_tables.php');
        $jobSheet = require database_path('migrations/2026_07_04_200006_create_job_sheet_tables.php');
        $jobOrders = require database_path('migrations/2026_07_04_200004_create_job_orders_tables.php');

        $invoicing->down();
        $jobSheet->down();
        $jobOrders->down();

        $this->assertFalse(Schema::hasTable('job_orders'));
        $this->assertFalse(Schema::hasTable('invoices'));

        $jobOrders->up();
        $jobSheet->up();
        $invoicing->up();

        $this->assertContains('job_orders_pkey', $this->names(['job_orders', 'follow_ups', 'invoices']));
    }
}
