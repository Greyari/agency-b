<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ============================================================================
 * Class JobOrderSchemaTest
 * ============================================================================
 * Deskripsi: Memverifikasi struktur skema akhir `job_orders`, `follow_ups`,
 *            dan `invoices` pasca konsolidasi migrasi (penamaan tabel,
 *            kolom kapal sekunder/towing, foreign key, indeks, serta siklus
 *            rollback dan migrasi ulang).
 * ============================================================================
 */
final class JobOrderSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_port_calls_is_now_job_orders_down_to_the_foreign_keys(): void
    {
        $this->assertTrue(Schema::hasTable('job_orders'));
        $this->assertFalse(Schema::hasTable('port_calls'));

        foreach (['secondary_vessel_id', 'secondary_vessel_name', 'call_type', 'subject'] as $column) {
            $this->assertTrue(Schema::hasColumn('job_orders', $column), "job_orders.{$column}");
        }

        $secondaryFk = collect(Schema::getForeignKeys('job_orders'))->first(fn (array $f) => $f['columns'] === ['secondary_vessel_id']);
        $this->assertNotNull($secondaryFk);
        $this->assertSame('agency_vessels', $secondaryFk['foreign_table']);
        $this->assertSame('set null', $secondaryFk['on_delete']);

        foreach (['follow_ups', 'invoices'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'job_order_id'), "$table.job_order_id");
            $this->assertFalse(Schema::hasColumn($table, 'port_call_id'), "$table.port_call_id");

            $fk = collect(Schema::getForeignKeys($table))->first(fn (array $f) => $f['columns'] === ['job_order_id']);
            $this->assertNotNull($fk, "$table.job_order_id has no foreign key");
            $this->assertSame('job_orders', $fk['foreign_table']);
        }
    }

    public function test_no_index_is_still_named_after_port_calls(): void
    {
        $names = collect(['job_orders', 'follow_ups', 'invoices'])
            ->flatMap(fn (string $table) => array_column(Schema::getIndexes($table), 'name'))
            ->all();

        $this->assertSame([], array_values(array_filter($names, fn (string $n) => str_contains($n, 'port_call'))));

        foreach ([
            'job_orders_status_index',
            'job_orders_eta_index',
            'job_orders_owner_id_index',
            'job_orders_agency_vessel_id_index',
            'job_orders_secondary_vessel_id_index',
            'job_orders_marketing_pic_id_index',
            'job_orders_ops_pic_id_index',
            'job_orders_jo_number_unique',
            'invoices_job_order_id_index',
            'follow_ups_job_order_id_index',
        ] as $expected) {
            $this->assertContains($expected, $names);
        }
    }

    public function test_the_consolidated_migrations_roll_back_and_forward(): void
    {
        $invoicing = require database_path('migrations/2026_07_04_200007_create_invoicing_tables.php');
        $jobSheet = require database_path('migrations/2026_07_04_200006_create_job_sheet_tables.php');
        $jobOrders = require database_path('migrations/2026_07_04_200004_create_job_orders_tables.php');

        // Rollback dilakukan berurutan dari tabel anak ke induk agar kendala FK tetap terjaga
        $invoicing->down();
        $jobSheet->down();
        $jobOrders->down();

        $this->assertFalse(Schema::hasTable('job_orders'));
        $this->assertFalse(Schema::hasTable('follow_ups'));
        $this->assertFalse(Schema::hasTable('invoices'));

        $jobOrders->up();
        $jobSheet->up();
        $invoicing->up();

        $this->assertTrue(Schema::hasTable('job_orders'));
        $this->assertTrue(Schema::hasTable('follow_ups'));
        $this->assertContains('invoices_job_order_id_index', array_column(Schema::getIndexes('invoices'), 'name'));
    }
}
