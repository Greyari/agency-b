<?php

namespace Tests\Feature;

use App\Models\JobOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * The migration that deletes the old invoices (K-32). It refuses while a sent or paid invoice lives without the owner's
 * acknowledgement; the numbers that may have reached clients survive in the counters; down() gives back the old shape, empty.
 */
final class InvoiceRebuildMigrationTest extends TestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

    private const ACK = 'delete-old-invoices';

    private object $migration;

    private JobOrder $jo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = require database_path('migrations/2026_11_03_120001_rebuild_invoice_tables.php');
        $this->jo = $this->jobOrderFor(null);
        $this->migration->down();
    }

    /** @param array<string, mixed> $extra */
    private function oldInvoice(string $number, string $status, array $extra = []): string
    {
        $id = (string) Str::uuid7();

        DB::table('invoices')->insert(array_merge([
            'id' => $id, 'job_order_id' => $this->jo->id, 'invoice_number' => $number, 'type' => 'proforma', 'currency' => 'USD',
            'status' => $status, 'total' => 10, 'billed_to' => 'Old client', 'created_at' => now(), 'updated_at' => now(),
        ], $extra));

        return $id;
    }

    private function oldLine(string $invoiceId): string
    {
        $id = (string) Str::uuid7();

        DB::table('invoice_lines')->insert([
            'id' => $id, 'invoice_id' => $invoiceId, 'description' => 'Old line', 'amount' => 10, 'cost' => 4, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function oldAttachment(string $lineId): void
    {
        DB::table('invoice_line_attachments')->insert([
            'id' => (string) Str::uuid7(), 'invoice_line_id' => $lineId, 'file_path' => 'attachments/old.pdf', 'file_name' => 'old.pdf', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function assertOldShape(): void
    {
        $this->assertTrue(Schema::hasColumn('invoices', 'billed_to'));
        $this->assertTrue(Schema::hasColumn('invoices', 'total'));
        $this->assertTrue(Schema::hasColumn('invoices', 'deleted_at'));
        $this->assertTrue(Schema::hasColumn('invoice_lines', 'cost'));
        $this->assertTrue(Schema::hasTable('invoice_line_attachments'));
        $this->assertFalse(Schema::hasTable('bank_accounts'));
        $this->assertFalse(Schema::hasColumn('invoices', 'issue_snapshot'));
    }

    private function assertNewShape(): void
    {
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
        $this->assertFalse(Schema::hasTable('invoice_line_attachments'));
        $this->assertTrue(Schema::hasTable('bank_accounts'));
    }

    /* ── the guard ─────────────────────────────────────────────────────────── */

    public function test_a_sent_invoice_without_the_acknowledgement_stops_everything(): void
    {
        $id = $this->oldInvoice('0376/AST.INV/V/2026', 'sent');
        $this->oldInvoice('0377/AST.INV/V/2026', 'paid');

        try {
            $this->migration->up();
            $this->fail('The migration deleted sent and paid invoices without the acknowledgement.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('2 of them are sent or paid', $e->getMessage());
            $this->assertStringContainsString('INVOICE_REBUILD_ACK', $e->getMessage());
            $this->assertStringContainsString(self::ACK, $e->getMessage());
        }

        $this->assertOldShape();
        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'sent']);
        $this->assertNull($this->invoiceCounter(2026), 'nothing was written, the counter included');
        $this->assertSame(0, Activity::where('event', 'invoices.rebuilt')->count());
    }

    public function test_a_wrong_acknowledgement_is_no_acknowledgement(): void
    {
        $this->oldInvoice('0376/AST.INV/V/2026', 'sent');
        config(['agency.invoice_rebuild_ack' => 'yes']);

        $this->expectException(RuntimeException::class);

        $this->migration->up();
    }

    public function test_the_acknowledgement_lets_it_run_and_the_counts_survive_on_the_trail(): void
    {
        config(['agency.invoice_rebuild_ack' => self::ACK]);
        $sent = $this->oldInvoice('0376/AST.INV/V/2026', 'sent');
        $this->oldInvoice('0377/AST.INV/V/2026', 'paid');
        $this->oldInvoice('DRAFT-old', 'draft');
        $this->oldInvoice('0378/AST.INV/V/2026', 'sent', ['deleted_at' => now()]);
        $line = $this->oldLine($sent);
        $this->oldLine($sent);
        $this->oldAttachment($line);

        $this->migration->up();

        $this->assertNewShape();
        $this->assertSame(0, DB::table('invoices')->count());
        $this->assertSame(0, DB::table('invoice_lines')->count());

        $row = Activity::where('event', 'invoices.rebuilt')->sole();
        $this->assertSame('admin', $row->log_name);
        $this->assertSame(4, $row->properties['invoices']);
        $this->assertSame(2, $row->properties['issued']);
        $this->assertSame(2, $row->properties['lines']);
        $this->assertSame(1, $row->properties['attachments']);
    }

    public function test_drafts_alone_need_no_acknowledgement(): void
    {
        $this->oldInvoice('DRAFT-a', 'draft');
        $this->oldInvoice('DRAFT-b', 'draft');

        $this->migration->up();

        $this->assertNewShape();
        $this->assertSame(0, DB::table('invoices')->count());
        $this->assertSame(2, Activity::where('event', 'invoices.rebuilt')->sole()->properties['invoices']);
    }

    public function test_an_empty_database_needs_nothing_and_leaves_no_trail(): void
    {
        $this->migration->up();

        $this->assertNewShape();
        $this->assertSame(0, Activity::where('event', 'invoices.rebuilt')->count());
    }

    public function test_a_deleted_sent_invoice_does_not_trip_the_guard_but_its_number_still_counts(): void
    {
        $this->oldInvoice('0400/AST.INV/V/2026', 'sent', ['deleted_at' => now()]);

        $this->migration->up();

        $this->assertNewShape();
        $this->assertSame(400, $this->invoiceCounter(2026));
    }

    /* ── the counters ──────────────────────────────────────────────────────── */

    public function test_new_numbers_continue_after_the_highest_old_one_of_each_year(): void
    {
        config(['agency.invoice_rebuild_ack' => self::ACK]);
        $this->oldInvoice('0376/AST.INV/V/2026', 'sent');
        $this->oldInvoice('0035/AST.INV/VIII/2026', 'sent');
        $this->oldInvoice('0012/AST.INV/I/2025', 'paid');
        // None of these are real numbers.
        $this->oldInvoice('DRAFT-x', 'draft');
        $this->oldInvoice('INV/2024/99', 'draft');
        $this->oldInvoice('9999/AST.INV/V', 'draft');
        $this->oldInvoice('12345678901/AST.INV/V/2023', 'draft');

        $this->migration->up();

        $this->assertSame(376, $this->invoiceCounter(2026));
        $this->assertSame(12, $this->invoiceCounter(2025));
        $this->assertNull($this->invoiceCounter(2024));
        $this->assertNull($this->invoiceCounter(2023));

        // The next one really is 0377.
        $this->actAs('Finance');
        $this->billingSetup();
        $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '10.00'))], ['invoiceDate' => '2026-06-01']);
        $this->assertDatabaseHas('invoices', ['invoice_number' => '0377/AST.INV/VI/2026']);
    }

    public function test_an_old_number_with_stray_spaces_still_counts(): void
    {
        $this->oldInvoice(' 0050/AST.INV/V/2026 ', 'draft');

        $this->migration->up();

        $this->assertSame(50, $this->invoiceCounter(2026));
    }

    /* ── down ──────────────────────────────────────────────────────────────── */

    public function test_down_gives_back_the_old_shape_and_keeps_the_counters(): void
    {
        $this->oldInvoice('0050/AST.INV/V/2026', 'draft');
        $this->migration->up();
        $this->assertNewShape();

        $this->migration->down();

        $this->assertOldShape();
        $this->assertSame(0, DB::table('invoices')->count(), 'the old data does not come back');
        $this->assertSame(50, $this->invoiceCounter(2026));
    }

    public function test_the_old_shape_is_the_one_b3_left(): void
    {
        $indexes = array_column(Schema::getIndexes('invoices'), 'name');

        foreach (['invoices_job_order_id_index', 'invoices_client_id_index', 'invoices_invoice_number_index', 'invoices_status_index', 'invoices_number_type_unique'] as $name) {
            $this->assertContains($name, $indexes);
        }

        $this->assertContains('invoice_lines_invoice_id_index', array_column(Schema::getIndexes('invoice_lines'), 'name'));
        $this->assertContains('invoice_line_attachments_invoice_line_id_index', array_column(Schema::getIndexes('invoice_line_attachments'), 'name'));

        // Partial: a soft-deleted row frees its number.
        $this->oldInvoice('0001/AST.INV/V/2026', 'draft', ['deleted_at' => now()]);
        $this->oldInvoice('0001/AST.INV/V/2026', 'draft');
        $this->assertSame(2, DB::table('invoices')->count());
    }

    public function test_the_new_shape_keeps_the_names_b3_reads(): void
    {
        $this->migration->up();

        $indexes = array_column(Schema::getIndexes('invoices'), 'name');
        $this->assertContains('invoices_job_order_id_index', $indexes);
        $this->assertContains('invoices_invoice_number_revision_unique', $indexes);
        $this->assertContains('invoices_revises_invoice_id_unique', $indexes);
        $this->assertContains('invoice_lines_invoice_id_job_order_item_id_unique', array_column(Schema::getIndexes('invoice_lines'), 'name'));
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

    public function test_up_and_down_can_repeat(): void
    {
        $this->migration->up();
        $this->migration->down();
        $this->migration->up();

        $this->assertNewShape();
    }
}
