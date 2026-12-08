<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * ============================================================================
 * Class InvoiceRebuildMigrationTest
 * ============================================================================
 * Deskripsi: Memverifikasi skema akhir penagihan terkonsolidasi (`bank_accounts`,
 * `invoices`, dan `invoice_lines`), termasuk indeks unik parsial, foreign key
 * `on_delete`, penghapusan tabel lama, serta siklus rollback dan migrasi ulang.
 * ============================================================================
 */
final class InvoiceRebuildMigrationTest extends TestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

    public function test_consolidated_invoicing_schema_has_expected_columns_indexes_and_fks(): void
    {
        $this->assertTrue(Schema::hasTable('bank_accounts'));
        $this->assertTrue(Schema::hasTable('invoices'));
        $this->assertTrue(Schema::hasTable('invoice_lines'));
        $this->assertFalse(Schema::hasTable('invoice_line_attachments'));

        foreach (['revision', 'revises_invoice_id', 'due_date', 'bank_account_id', 'issued_at', 'issued_by', 'voided_at', 'void_reason', 'issue_snapshot'] as $column) {
            $this->assertTrue(Schema::hasColumn('invoices', $column), $column);
        }

        foreach (['client_id', 'billed_to', 'total', 'sent_at', 'deleted_at'] as $column) {
            $this->assertFalse(Schema::hasColumn('invoices', $column), $column);
        }

        foreach (['job_order_item_id', 'qty', 'unit_price'] as $column) {
            $this->assertTrue(Schema::hasColumn('invoice_lines', $column), $column);
        }

        $this->assertFalse(Schema::hasColumn('invoice_lines', 'cost'));
        $this->assertFalse(Schema::hasColumn('invoice_lines', 'deleted_at'));

        $indexes = array_column(Schema::getIndexes('invoices'), 'name');
        $this->assertContains('invoices_job_order_id_index', $indexes);
        $this->assertContains('invoices_invoice_number_revision_unique', $indexes);
        $this->assertContains('invoices_revises_invoice_id_unique', $indexes);
        $this->assertContains('invoice_lines_invoice_id_job_order_item_id_line_kind_unique', array_column(Schema::getIndexes('invoice_lines'), 'name'));
        $this->assertContains('bank_accounts_one_default_per_currency', array_column(Schema::getIndexes('bank_accounts'), 'name'));

        $fk = fn (string $table, string $column) => collect(Schema::getForeignKeys($table))->first(fn (array $f) => $f['columns'] === [$column]);
        $this->assertSame('restrict', $fk('invoices', 'job_order_id')['on_delete']);
        $this->assertSame('restrict', $fk('invoices', 'revises_invoice_id')['on_delete']);
        $this->assertSame('invoices', $fk('invoices', 'revises_invoice_id')['foreign_table']);
        $this->assertSame('restrict', $fk('invoices', 'bank_account_id')['on_delete']);
        $this->assertSame('set null', $fk('invoices', 'issued_by')['on_delete']);
        $this->assertSame('cascade', $fk('invoice_lines', 'invoice_id')['on_delete']);
        $this->assertSame('restrict', $fk('invoice_lines', 'job_order_item_id')['on_delete']);
        $this->assertSame('restrict', $fk('invoice_lines', 'category_id')['on_delete']);
    }

    public function test_partial_unique_index_allows_only_one_default_bank_account_per_currency(): void
    {
        DB::table('bank_accounts')->insert([
            'id' => (string) Str::uuid7(), 'currency' => 'USD', 'bank_name' => 'Bank A',
            'account_name' => 'PT AST', 'account_number' => '111', 'is_default' => true,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Rekening non-default pada mata uang yang sama tetap diperbolehkan
        DB::table('bank_accounts')->insert([
            'id' => (string) Str::uuid7(), 'currency' => 'USD', 'bank_name' => 'Bank B',
            'account_name' => 'PT AST', 'account_number' => '222', 'is_default' => false,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('bank_accounts')->insert([
            'id' => (string) Str::uuid7(), 'currency' => 'USD', 'bank_name' => 'Bank C',
            'account_name' => 'PT AST', 'account_number' => '333', 'is_default' => true,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_invoicing_migration_can_roll_back_and_reapply(): void
    {
        $migration = require database_path('migrations/2026_07_04_200007_create_invoicing_tables.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('bank_accounts'));
        $this->assertFalse(Schema::hasTable('invoices'));
        $this->assertFalse(Schema::hasTable('invoice_lines'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('bank_accounts'));
        $this->assertTrue(Schema::hasTable('invoices'));
        $this->assertTrue(Schema::hasTable('invoice_lines'));
    }
}
