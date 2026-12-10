<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ============================================================================
 * Class JobOrderSchemaTest
 * ============================================================================
 * Deskripsi: Memverifikasi struktur skema akhir `agency_vessels`, `job_orders`,
 *            `job_order_crew`, `follow_ups`, `service_items`, `job_order_items`,
 *            `invoices`, dan `invoice_payments` pasca konsolidasi migrasi
 *            (penamaan tabel, kolom baru, foreign key, indeks, serta siklus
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

        foreach (['secondary_vessel_id', 'secondary_vessel_name', 'call_type', 'subject', 'appointed_at'] as $column) {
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
        $this->assertFalse(Schema::hasTable('job_order_crew'));
        $this->assertFalse(Schema::hasTable('follow_ups'));
        $this->assertFalse(Schema::hasTable('invoices'));
        $this->assertFalse(Schema::hasTable('invoice_payments'));

        $jobOrders->up();
        $jobSheet->up();
        $invoicing->up();

        $this->assertTrue(Schema::hasTable('job_orders'));
        $this->assertTrue(Schema::hasTable('job_order_crew'));
        $this->assertTrue(Schema::hasTable('follow_ups'));
        $this->assertTrue(Schema::hasTable('invoice_payments'));
        $this->assertContains('invoices_job_order_id_index', array_column(Schema::getIndexes('invoices'), 'name'));
    }

    public function test_phase_5_vessel_crew_quotation_sort_and_payment_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumn('agency_vessels', 'default_client_id'));
        $vesselFk = collect(Schema::getForeignKeys('agency_vessels'))->first(fn (array $f) => $f['columns'] === ['default_client_id']);
        $this->assertNotNull($vesselFk);
        $this->assertSame('clients', $vesselFk['foreign_table']);
        $this->assertSame('set null', $vesselFk['on_delete']);

        $this->assertTrue(Schema::hasTable('job_order_crew'));
        foreach (['id', 'job_order_id', 'name', 'role_type', 'nationality', 'passport_no', 'notes', 'sort_order'] as $column) {
            $this->assertTrue(Schema::hasColumn('job_order_crew', $column), "job_order_crew.{$column}");
        }
        $crewFk = collect(Schema::getForeignKeys('job_order_crew'))->first(fn (array $f) => $f['columns'] === ['job_order_id']);
        $this->assertNotNull($crewFk);
        $this->assertSame('job_orders', $crewFk['foreign_table']);
        $this->assertSame('cascade', $crewFk['on_delete']);

        $this->assertTrue(Schema::hasColumn('service_items', 'quotation_section'));
        $this->assertTrue(Schema::hasColumn('job_order_items', 'sort_order'));
        $this->assertContains(
            'job_order_items_job_order_id_sort_order_index',
            array_column(Schema::getIndexes('job_order_items'), 'name')
        );

        $this->assertTrue(Schema::hasTable('invoice_payments'));
        foreach (['id', 'invoice_id', 'payment_date', 'amount', 'bank_account_id', 'reference', 'notes', 'recorded_by'] as $column) {
            $this->assertTrue(Schema::hasColumn('invoice_payments', $column), "invoice_payments.{$column}");
        }
        $paymentInvoiceFk = collect(Schema::getForeignKeys('invoice_payments'))->first(fn (array $f) => $f['columns'] === ['invoice_id']);
        $this->assertNotNull($paymentInvoiceFk);
        $this->assertSame('invoices', $paymentInvoiceFk['foreign_table']);
        $this->assertSame('cascade', $paymentInvoiceFk['on_delete']);

        $paymentBankFk = collect(Schema::getForeignKeys('invoice_payments'))->first(fn (array $f) => $f['columns'] === ['bank_account_id']);
        $this->assertNotNull($paymentBankFk);
        $this->assertSame('bank_accounts', $paymentBankFk['foreign_table']);
        $this->assertSame('set null', $paymentBankFk['on_delete']);
    }
}
