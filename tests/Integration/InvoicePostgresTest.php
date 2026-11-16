<?php

namespace Tests\Integration;

use App\Models\BankAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\BuildsInvoices;

/**
 * What only the production database can prove about the invoice tables: the ceilings fit numeric(15,2), the foreign keys and
 * unique indexes refuse, a malformed value is answered rather than crashed on (22P02, 22003, 22008), and the destructive
 * migration really runs on PostgreSQL, whose uuid primary keys, constraint names and partial indexes differ from SQLite's.
 */
final class InvoicePostgresTest extends PostgresTestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

    private JobOrder $jo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Admin');
        $this->jo = $this->jobOrderFor(null);
    }

    /**
     * A statement that must fail, inside a savepoint so the failure does not abort the test's transaction (25P02).
     *
     * @param  string|list<string>  $codes
     */
    private function assertRefused(string|array $codes, callable $statement): void
    {
        try {
            DB::transaction($statement);
            $this->fail('The database accepted what SQLSTATE '.implode('/', (array) $codes).' should refuse.');
        } catch (QueryException $e) {
            $this->assertContains((string) $e->getCode(), (array) $codes, $e->getMessage());
        }
    }

    public function test_values_at_every_ceiling_store_and_read_back_exactly(): void
    {
        $item = $this->readyItem($this->jo, '9999999999999.99', ['qty' => '999999999.999', 'unit_price' => '9999999999999.99']);

        $id = $this->postDraft($this->jo, [
            $this->billLine($item),
            ['description' => 'The other way', 'amount' => '-9999999999999.99'],
        ])->assertCreated()
            ->assertJsonPath('data.lines.0.amount', '9999999999999.99')
            ->assertJsonPath('data.lines.1.amount', '-9999999999999.99')
            ->assertJsonPath('data.total', '0.00')
            ->json('data.id');

        $line = DB::table('invoice_lines')->where('invoice_id', $id)->where('sort_order', 0)->first();
        $this->assertSame('9999999999999.99', $line->amount);
        $this->assertSame('999999999.999', $line->qty);
        $this->assertSame('9999999999999.99', $line->unit_price);

        $this->assertSame('0.00', $this->getJson('/api/v1/invoices')->assertOk()->json('data.0.total'));
    }

    public function test_a_total_beyond_one_column_is_still_exact(): void
    {
        $a = $this->readyItem($this->jo, '9999999999999.99');
        $b = $this->readyItem($this->jo, '9999999999999.99');

        $this->postDraft($this->jo, [$this->billLine($a), $this->billLine($b)])->assertCreated()->assertJsonPath('data.total', '19999999999999.98');
        $this->assertSame('19999999999999.98', $this->getJson('/api/v1/invoices')->assertOk()->json('data.0.total'));
    }

    public function test_a_float_sent_as_json_number_is_read_exactly(): void
    {
        $item = $this->readyItem($this->jo, '1234567890123.45');

        // A JSON number decodes to a float, and (string) on it would print 1234567890123.4.
        $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'amount' => 1234567890123.45]])
            ->assertCreated()->assertJsonPath('data.lines.0.amount', '1234567890123.45');
    }

    public function test_amounts_are_real_numeric_columns_and_the_snapshot_is_json(): void
    {
        $column = fn (string $table, string $name) => DB::selectOne(
            'SELECT data_type, numeric_precision, numeric_scale FROM information_schema.columns WHERE table_name = ? AND column_name = ?',
            [$table, $name],
        );

        foreach ([['amount', 15, 2], ['qty', 12, 3], ['unit_price', 15, 2]] as [$name, $precision, $scale]) {
            $found = $column('invoice_lines', $name);
            $this->assertSame('numeric', $found->data_type, $name);
            $this->assertSame([$precision, $scale], [$found->numeric_precision, $found->numeric_scale], $name);
        }

        $this->assertSame('json', $column('invoices', 'issue_snapshot')->data_type);
        $this->assertSame('uuid', $column('invoices', 'revises_invoice_id')->data_type);
        $this->assertSame('bigint', $column('invoices', 'issued_by')->data_type);
        $this->assertSame('date', $column('invoices', 'invoice_date')->data_type);
    }

    /* ── what the database refuses by itself ───────────────────────────────── */

    public function test_the_foreign_keys_restrict(): void
    {
        // PostgreSQL 18 answers a RESTRICT foreign key with 23001; before it, and for NO ACTION, it is 23503.
        $restricted = ['23001', '23503'];
        $this->billingSetup();
        $item = $this->readyItem($this->jo, '100.00');
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item)]);

        $this->assertRefused($restricted, fn () => DB::table('job_order_items')->where('id', $item->id)->delete());
        $this->assertRefused($restricted, fn () => DB::table('bank_accounts')->where('id', $sent->bank_account_id)->delete());
        $this->assertRefused($restricted, fn () => DB::table('invoice_line_categories')->where('id', $item->category_id)->delete());
        $this->assertRefused($restricted, fn () => DB::table('job_orders')->where('id', $this->jo->id)->delete());

        $draft = $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'x'])->assertCreated()->json('data.id');
        $this->assertRefused($restricted, fn () => DB::table('invoices')->where('id', $sent->id)->delete());

        // A line goes with its invoice.
        DB::table('invoices')->where('id', $draft)->delete();
        $this->assertSame(0, DB::table('invoice_lines')->where('invoice_id', $draft)->count());
    }

    public function test_the_issued_number_is_unique_per_revision_and_null_numbers_coexist(): void
    {
        $row = ['job_order_id' => $this->jo->id, 'type' => 'additional', 'status' => 'draft', 'currency' => 'USD'];

        Invoice::create($row);
        Invoice::create($row);
        $this->assertSame(2, Invoice::whereNull('invoice_number')->count());

        Invoice::create([...$row, 'status' => 'sent', 'invoice_number' => '0001/AST.INV/I/2026']);
        Invoice::create([...$row, 'status' => 'void', 'invoice_number' => '0001/AST.INV/I/2026', 'revision' => 1]);

        $this->assertRefused('23505', fn () => Invoice::create([...$row, 'status' => 'sent', 'invoice_number' => '0001/AST.INV/I/2026']));
    }

    public function test_a_version_is_revised_once(): void
    {
        $row = ['job_order_id' => $this->jo->id, 'type' => 'additional', 'status' => 'void', 'currency' => 'USD', 'invoice_number' => '0002/AST.INV/I/2026'];
        $parent = Invoice::create($row);
        Invoice::create([...$row, 'status' => 'draft', 'revision' => 1, 'revises_invoice_id' => $parent->id]);

        $this->assertRefused('23505', fn () => Invoice::create([...$row, 'status' => 'draft', 'revision' => 2, 'revises_invoice_id' => $parent->id]));
    }

    public function test_one_line_per_item_per_invoice_but_any_number_of_discounts(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $invoice = Invoice::create(['job_order_id' => $this->jo->id, 'type' => 'additional', 'status' => 'draft', 'currency' => 'USD']);
        $line = ['invoice_id' => $invoice->id, 'description' => 'Line', 'amount' => '1.00'];

        InvoiceLine::create([...$line, 'job_order_item_id' => $item->id]);
        $this->assertRefused('23505', fn () => InvoiceLine::create([...$line, 'job_order_item_id' => $item->id]));

        InvoiceLine::create([...$line, 'amount' => '-1.00']);
        InvoiceLine::create([...$line, 'amount' => '-2.00']);
        $this->assertSame(2, InvoiceLine::whereNull('job_order_item_id')->count());
    }

    public function test_a_second_default_for_a_currency_is_refused(): void
    {
        $account = ['bank_name' => 'B', 'account_name' => 'A', 'account_number' => '1'];

        BankAccount::create([...$account, 'currency' => 'USD', 'is_default' => true]);
        BankAccount::create([...$account, 'currency' => 'USD', 'is_default' => false]);
        BankAccount::create([...$account, 'currency' => 'USD', 'is_default' => false]);
        BankAccount::create([...$account, 'currency' => 'SGD', 'is_default' => true]);

        $this->assertRefused('23505', fn () => BankAccount::create([...$account, 'currency' => 'USD', 'is_default' => true]));
        $this->assertTrue(BankAccount::where('currency', 'USD')->where('is_default', true)->exists(), 'a boolean is not 1 here');

        $definition = DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'bank_accounts_one_default_per_currency'");
        $this->assertStringContainsString('WHERE is_default', (string) $definition);
    }

    /* ── malformed input ───────────────────────────────────────────────────── */

    public function test_malformed_ids_are_answered_not_crashed_on(): void
    {
        foreach ([['GET', 'invoices/abc'], ['PUT', 'invoices/abc'], ['DELETE', 'invoices/abc'], ['GET', 'invoices/abc/activities'],
            ['POST', 'invoices/abc/issue'], ['POST', 'invoices/abc/mark-paid'], ['POST', 'invoices/abc/revise']] as [$method, $uri]) {
            $this->json($method, "/api/v1/{$uri}")->assertNotFound();
        }

        $this->postDraft($this->jo, [], ['jobOrderId' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors(['jobOrderId']);
        $this->getJson('/api/v1/invoices?jobOrderId=abc')->assertUnprocessable()->assertJsonValidationErrors(['jobOrderId']);
        $this->getJson('/api/v1/invoices?clientId=abc')->assertUnprocessable()->assertJsonValidationErrors(['clientId']);
        $this->postDraft($this->jo, [['jobOrderItemId' => 'abc']])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.jobOrderItemId']);
        // An uppercase uuid is a uuid: PostgreSQL finds the row, and the answer is still an answer.
        $item = $this->readyItem($this->jo, '10.00');
        $this->assertContains($this->postDraft($this->jo, [['jobOrderItemId' => Str::upper($item->id)]])->getStatusCode(), [201, 422]);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function badQueries(): array
    {
        return [
            'year zero' => ['from=0000-01-01', 'from'],
            'after the window' => ['to=3000-01-01', 'to'],
            'not a date' => ['from=2026-02-30', 'from'],
            'NUL in search' => ['search=a%00b', 'search'],
            'broken UTF-8 in search' => ['search=%FF', 'search'],
        ];
    }

    #[DataProvider('badQueries')]
    public function test_a_bad_query_is_a_422_not_a_500(string $query, string $key): void
    {
        $this->getJson("/api/v1/invoices?{$query}")->assertUnprocessable()->assertJsonValidationErrors([$key]);
    }

    public function test_a_nul_byte_in_text_is_a_422_not_a_500(): void
    {
        $this->billingSetup();
        $item = $this->readyItem($this->jo, '10.00');

        $this->postDraft($this->jo, [], ['notes' => "a\u{0}b"])->assertUnprocessable()->assertJsonValidationErrors(['notes']);
        $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'description' => "a\u{0}b"]])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.description']);

        $sent = $this->sentInvoice($this->jo, [$this->billLine($item)]);
        $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => "a\u{0}b"])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    }

    public function test_a_date_on_the_window_edge_fits_the_column(): void
    {
        foreach (['1900-01-01', '2999-12-31'] as $date) {
            $id = $this->postDraft($this->jo, [], ['invoiceDate' => $date])->assertCreated()->assertJsonPath('data.invoice_date', $date)->json('data.id');
            $this->assertSame($date, DB::table('invoices')->where('id', $id)->value('invoice_date'));
        }
    }

    /* ── the migration ─────────────────────────────────────────────────────── */

    public function test_the_migration_runs_on_postgres_with_the_guard_and_the_names(): void
    {
        $migration = require database_path('migrations/2026_11_03_120001_rebuild_invoice_tables.php');
        $migration->down();

        $invoiceId = (string) Str::uuid7();
        $lineId = (string) Str::uuid7();
        DB::table('invoices')->insert([
            'id' => $invoiceId, 'job_order_id' => $this->jo->id, 'invoice_number' => '0376/AST.INV/V/2026', 'type' => 'proforma', 'currency' => 'USD', 'status' => 'sent',
            'total' => 100, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('invoice_lines')->insert(['id' => $lineId, 'invoice_id' => $invoiceId, 'description' => 'Old', 'amount' => 100, 'cost' => 40, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('invoice_line_attachments')->insert(['id' => (string) Str::uuid7(), 'invoice_line_id' => $lineId, 'file_path' => 'attachments/x.pdf', 'file_name' => 'x.pdf', 'created_at' => now(), 'updated_at' => now()]);

        try {
            $migration->up();
            $this->fail('The migration ran without the acknowledgement.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('INVOICE_REBUILD_ACK', $e->getMessage());
        }

        $this->assertSame(1, DB::table('invoice_line_attachments')->count());
        $this->assertTrue(Schema::hasColumn('invoices', 'total'));

        config(['agency.invoice_rebuild_ack' => 'delete-old-invoices']);
        $migration->up();

        $this->assertSame(0, DB::table('invoices')->count());
        $this->assertFalse(Schema::hasTable('invoice_line_attachments'));
        $this->assertSame(376, $this->invoiceCounter(2026));

        $constraints = array_column(DB::select(
            "SELECT conname FROM pg_constraint c JOIN pg_class t ON t.oid = c.conrelid WHERE t.relname IN ('invoices', 'invoice_lines', 'bank_accounts')"
        ), 'conname');

        foreach (['invoices_job_order_id_foreign', 'invoices_revises_invoice_id_foreign', 'invoices_bank_account_id_foreign', 'invoices_issued_by_foreign',
            'invoices_invoice_number_revision_unique', 'invoices_revises_invoice_id_unique', 'invoice_lines_job_order_item_id_foreign',
            'invoice_lines_invoice_id_foreign', 'invoice_lines_category_id_foreign', 'invoice_lines_invoice_id_job_order_item_id_unique'] as $name) {
            $this->assertContains($name, $constraints);
        }

        $this->assertStringContainsString('WHERE is_default', (string) DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'bank_accounts_one_default_per_currency'"));
    }

    public function test_the_old_shape_is_what_b3_left_on_postgres_too(): void
    {
        $migration = require database_path('migrations/2026_11_03_120001_rebuild_invoice_tables.php');
        $migration->down();

        $this->assertStringContainsString('WHERE (deleted_at IS NULL)', (string) DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'invoices_number_type_unique'"));

        $fk = fn (string $table, string $column) => collect(Schema::getForeignKeys($table))->first(fn (array $f) => $f['columns'] === [$column]);
        $this->assertSame('set null', $fk('invoice_lines', 'category_id')['on_delete']);
        $this->assertSame('cascade', $fk('invoice_lines', 'invoice_id')['on_delete']);
        $this->assertSame('cascade', $fk('invoice_line_attachments', 'invoice_line_id')['on_delete']);
    }
}
