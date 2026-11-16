<?php

namespace Tests\Integration;

use App\Models\JobOrder;
use App\Models\JobOrderItem;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsJobSheet;

/**
 * What only the production database can prove about the job sheet: the numeric ceilings fit the columns (PostgreSQL
 * raises 22003 where SQLite stores anything), `date` columns refuse year 0, foreign keys restrict, and the item and
 * job order rows are locked by the writers that need it.
 */
final class JobSheetPostgresTest extends PostgresTestCase
{
    use BuildsJobSheet;
    use RefreshDatabase;

    /** Everything is committed, so a second connection sees it and can hold a lock against this one. */
    protected $connectionsToTransact = [];

    private const OTHER = 'agency_other_instance';

    private string $primary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->primary = (string) config('database.default');
        config(['database.connections.'.self::OTHER => config('database.connections.'.$this->primary)]);
        $this->clean();
    }

    protected function tearDown(): void
    {
        if (isset($this->primary)) {
            DB::setDefaultConnection($this->primary);

            while (DB::connection(self::OTHER)->transactionLevel() > 0) {
                DB::connection(self::OTHER)->rollBack();
            }

            DB::purge(self::OTHER);
            $this->clean();
        }

        parent::tearDown();
    }

    /** The database is committed to between tests here, so the rows this suite makes are removed explicitly. */
    private function clean(): void
    {
        DB::table('job_order_item_attachments')->delete();
        DB::table('job_order_items')->delete();
        DB::table('service_item_prices')->delete();
        DB::table('service_items')->delete();
        DB::table('job_orders')->where('vessel_name', 'MV CATALOG')->delete();
        DB::table('clients')->where('name', 'like', 'Pg Sheet%')->delete();
    }

    private function constraint(string $name): ?object
    {
        return DB::selectOne(
            'SELECT conname, confdeltype, convalidated FROM pg_constraint WHERE conname = ? AND conrelid IN (SELECT oid FROM pg_class WHERE relname LIKE ?)',
            [$name, 'job_order_item%'],
        );
    }

    public function test_the_columns_have_the_types_the_ceilings_assume(): void
    {
        $column = fn (string $table, string $name) => DB::selectOne(
            'SELECT data_type, numeric_precision, numeric_scale, is_nullable FROM information_schema.columns WHERE table_name = ? AND column_name = ?',
            [$table, $name],
        );

        $this->assertSame('date', $column('job_order_items', 'service_date')->data_type);
        foreach ([['qty', 12, 3], ['unit_price', 15, 2], ['cost', 15, 2], ['fee_pct', 5, 2], ['billing_amount', 15, 2]] as [$name, $precision, $scale]) {
            $found = $column('job_order_items', $name);
            $this->assertSame('numeric', $found->data_type);
            $this->assertSame([$precision, $scale], [$found->numeric_precision, $found->numeric_scale], $name);
        }
        $this->assertSame('uuid', $column('job_order_items', 'id')->data_type);
        $this->assertSame('bigint', $column('job_order_items', 'requested_by')->data_type);
        $this->assertSame('bigint', $column('job_order_item_attachments', 'size')->data_type);
    }

    public function test_values_at_every_ceiling_fit_the_columns_and_read_back_exactly(): void
    {
        $this->actAs('Admin');
        $costPlus = $this->costPlusItem();
        $jobOrder = $this->jobOrderFor(null);

        $id = $this->postItem($jobOrder, $this->fromCatalog($costPlus, [
            'qty' => '999999999.999', 'cost' => '9999999999999.99', 'feePct' => '0.00', 'billingAmount' => '9999999999999.99', 'priceOverrideReason' => 'Largest',
        ]))->assertCreated()->assertJsonPath('data.qty', '999999999.999')->json('data.id');

        $stored = DB::table('job_order_items')->where('id', $id)->first();
        $this->assertSame('999999999.999', $stored->qty);
        $this->assertSame('9999999999999.99', $stored->cost);
        $this->assertSame('9999999999999.99', $stored->billing_amount);

        $fixed = $this->item();
        $fee = $this->postItem($jobOrder, $this->fromCatalog($this->costPlusItem(['default_fee_pct' => '999.99']), ['cost' => 1000]))->assertCreated()->json('data.id');
        $this->assertSame('999.99', DB::table('job_order_items')->where('id', $fee)->value('fee_pct'));
        $this->assertSame('10999.90', DB::table('job_order_items')->where('id', $fee)->value('billing_amount'), '1000.00 x (1 + 999.99 / 100)');

        $max = $this->postItem($jobOrder, $this->fromCatalog($fixed, ['qty' => 1, 'unitPrice' => '9999999999999.99']))->assertCreated()->json('data.id');
        $this->assertSame('9999999999999.99', DB::table('job_order_items')->where('id', $max)->value('unit_price'));
        $this->assertSame('9999999999999.99', DB::table('job_order_items')->where('id', $max)->value('billing_amount'));
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function overTheCeiling(): array
    {
        return [
            'unit price' => ['unitPrice', '10000000000000'],
            'unit price that rounds over' => ['unitPrice', '9999999999999.995'],
            'cost' => ['cost', '10000000000000'],
            'bill amount' => ['billingAmount', '10000000000000'],
            'fee' => ['feePct', '1000'],
            'qty' => ['qty', '1000000000'],
            'a number far beyond' => ['unitPrice', '99999999999999999999'],
        ];
    }

    #[DataProvider('overTheCeiling')]
    public function test_a_value_over_the_ceiling_is_a_422_never_a_numeric_overflow(string $key, string $value): void
    {
        $this->actAs('Admin');
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, $this->freeForm([$key => $value]))->assertUnprocessable()->assertJsonValidationErrors([$key]);
        $this->assertSame(0, JobOrderItem::count());
    }

    public function test_a_computed_amount_over_the_ceiling_is_a_422_never_a_numeric_overflow(): void
    {
        $this->actAs('Admin');
        $item = $this->item();
        $this->price($item, ['unit_price' => '9999999999999.99']);
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, $this->fromCatalog($item, ['qty' => '999999999.999']))->assertUnprocessable()->assertJsonValidationErrors(['billingAmount']);

        $id = $this->postItem($jobOrder, $this->fromCatalog($item))->assertCreated()->json('data.id');
        $this->putItem($id, ['qty' => 2])->assertUnprocessable()->assertJsonValidationErrors(['billingAmount']);
        $this->assertSame('1.000', DB::table('job_order_items')->where('id', $id)->value('qty'));
    }

    public function test_service_date_boundaries_hold_on_a_real_date_column(): void
    {
        $this->actAs('Admin');
        $jobOrder = $this->jobOrderFor(null);

        foreach (['1900-01-01', '2999-12-31'] as $date) {
            $id = $this->postItem($jobOrder, $this->freeForm(['serviceDate' => $date]))->assertCreated()->assertJsonPath('data.service_date', $date)->json('data.id');
            $this->assertSame($date, DB::table('job_order_items')->where('id', $id)->value('service_date'));
        }

        // Year 0 would be a 22008 from the database: it is refused before.
        foreach (['0000-01-01', '1899-12-31', '3000-01-01', '2026-02-30'] as $date) {
            $this->postItem($jobOrder, $this->freeForm(['serviceDate' => $date]))->assertUnprocessable()->assertJsonValidationErrors(['serviceDate']);
        }
    }

    public function test_the_quote_boundaries_hold_for_the_service_date(): void
    {
        $this->actAs('Admin');
        $item = $this->item();
        $this->price($item, ['unit_price' => '10.00', 'valid_from' => '2026-03-01', 'valid_to' => '2026-03-31']);
        $jobOrder = $this->jobOrderFor(null);

        foreach (['2026-03-01' => 'general_price', '2026-03-31' => 'general_price', '2026-02-28' => 'manual', '2026-04-01' => 'manual'] as $date => $source) {
            $this->postItem($jobOrder, $this->fromCatalog($item, ['serviceDate' => $date]))->assertCreated()->assertJsonPath('data.price_source', $source);
        }
    }

    public function test_the_foreign_keys_have_their_names_and_their_delete_rules(): void
    {
        // r = restrict, c = cascade, n = set null
        $expected = [
            'job_order_items_job_order_id_foreign' => 'r',
            'job_order_items_service_item_id_foreign' => 'r',
            'job_order_items_category_id_foreign' => 'r',
            'job_order_items_requested_by_foreign' => 'n',
            'job_order_items_created_by_foreign' => 'n',
            'job_order_item_attachments_job_order_item_id_foreign' => 'c',
            'job_order_item_attachments_uploaded_by_foreign' => 'n',
        ];

        foreach ($expected as $name => $rule) {
            $found = $this->constraint($name);
            $this->assertNotNull($found, "$name is missing");
            $this->assertSame($rule, $found->confdeltype, "$name delete rule");
        }
    }

    public function test_the_database_itself_refuses_to_delete_what_an_item_points_at(): void
    {
        $this->actAs('Admin');
        $service = $this->item();
        $jobOrder = $this->jobOrderFor(null);
        $row = $this->itemRow($jobOrder, ['service_item_id' => $service->id]);

        foreach ([['job_orders', $jobOrder->id], ['service_items', $service->id], ['invoice_line_categories', $row->category_id]] as [$table, $id]) {
            try {
                DB::transaction(fn () => DB::table($table)->where('id', $id)->delete());
                $this->fail("$table row was deleted although an item points at it.");
            } catch (QueryException $e) {
                $this->assertContains((string) $e->getCode(), ['23001', '23503'], $table);
            }
        }

        // The cascade works the other way round: an item takes its receipts with it.
        $row->attachments()->create(['file_path' => 'attachments/x.pdf', 'file_name' => 'x.pdf']);
        DB::table('job_order_items')->where('id', $row->id)->delete();
        $this->assertSame(0, DB::table('job_order_item_attachments')->count());
    }

    public function test_the_guards_answer_before_the_database_has_to(): void
    {
        $this->actAs('Admin');
        $service = $this->item();
        $jobOrder = $this->jobOrderFor(null);
        $row = $this->itemRow($jobOrder, ['service_item_id' => $service->id]);

        $this->deleteJson("/api/v1/service-items/{$service->id}")->assertUnprocessable();
        $this->deleteJson("/api/v1/invoice-line-categories/{$row->category_id}")->assertUnprocessable();
        $this->deleteJson("/api/v1/job-orders/{$jobOrder->id}")->assertUnprocessable();
    }

    public function test_malformed_ids_are_answered_not_crashed_on(): void
    {
        $this->actAs('Admin');
        $jobOrder = $this->jobOrderFor(null);

        // Every route of the job sheet that takes an id in its path, the signed file route included.
        foreach ([['GET', 'job-orders/abc'], ['GET', 'job-orders/abc/items'], ['POST', 'job-orders/abc/items'],
            ['PUT', 'job-order-items/abc'], ['DELETE', 'job-order-items/abc'], ['POST', 'job-order-items/abc/attachments'],
            ['GET', 'job-order-item-attachments/abc/download'], ['GET', 'job-order-item-attachments/abc/file'],
            ['DELETE', 'job-order-item-attachments/abc']] as [$method, $uri]) {
            $this->json($method, "/api/v1/{$uri}")->assertNotFound();
        }

        $this->postItem($jobOrder, $this->freeForm(['serviceItemId' => 'abc']))->assertUnprocessable()->assertJsonValidationErrors(['serviceItemId']);
        $this->postItem($jobOrder, $this->freeForm(['categoryId' => 'abc']))->assertUnprocessable()->assertJsonValidationErrors(['categoryId']);
    }

    public function test_exact_arithmetic_survives_the_numeric_columns(): void
    {
        $this->actAs('Admin');
        $item = $this->item();
        $this->price($item, ['unit_price' => '1.00']);
        $plus = $this->costPlusItem(['default_fee_pct' => '12.50']);
        $jobOrder = $this->jobOrderFor(null);

        $half = $this->postItem($jobOrder, $this->fromCatalog($item, ['qty' => '1.005']))->assertCreated()->json('data.id');
        $this->assertSame('1.01', DB::table('job_order_items')->where('id', $half)->value('billing_amount'));

        $costed = $this->postItem($jobOrder, $this->fromCatalog($plus, ['cost' => '33.33']))->assertCreated()->json('data.id');
        $this->assertSame('37.50', DB::table('job_order_items')->where('id', $costed)->value('billing_amount'));
    }

    /* ── locks ─────────────────────────────────────────────────────────────── */

    /**
     * FOR KEY SHARE is the only lock another instance can hold that the plain write would not already wait on: an UPDATE
     * of a non-key column takes FOR NO KEY UPDATE, which does not conflict with it, so only the explicit FOR UPDATE of
     * the code under test does. Held under any stronger mode the write would wait on its own and this could not tell.
     */
    private function holdKeyShare(string $table, string $id): void
    {
        $other = DB::connection(self::OTHER);
        $other->beginTransaction();
        $other->select("SELECT id FROM {$table} WHERE id = ? FOR KEY SHARE", [$id]);
    }

    private function releaseKeyShare(): void
    {
        DB::connection(self::OTHER)->rollBack();
    }

    public function test_a_put_takes_the_row_lock_of_the_item(): void
    {
        $this->actAs('Admin');
        $row = $this->itemRow($this->jobOrderFor(null));
        $this->withoutExceptionHandling();
        $this->holdKeyShare('job_order_items', $row->id);

        try {
            DB::statement("SET lock_timeout = '750ms'");
            $this->putItem($row->id, ['description' => 'Locked out']);
            $this->fail('The item was changed while another instance held its row: the PUT does not lock it.');
        } catch (QueryException $e) {
            $this->assertSame('55P03', (string) $e->getCode());
        } finally {
            DB::statement('RESET lock_timeout');
            $this->releaseKeyShare();
        }

        $this->assertSame('Row item', JobOrderItem::findOrFail($row->id)->description);
        // Released: the same request goes through.
        $this->putItem($row->id, ['description' => 'Free now'])->assertOk()->assertJsonPath('data.description', 'Free now');
    }

    public function test_adding_an_item_takes_the_row_lock_of_the_job_order(): void
    {
        $this->actAs('Admin');
        $jobOrder = $this->jobOrderFor(null);
        $this->withoutExceptionHandling();
        $this->holdKeyShare('job_orders', $jobOrder->id);

        try {
            DB::statement("SET lock_timeout = '750ms'");
            $this->postItem($jobOrder, $this->freeForm());
            $this->fail('An item was added while another instance held the job order: the currency could change under it.');
        } catch (QueryException $e) {
            $this->assertSame('55P03', (string) $e->getCode());
        } finally {
            DB::statement('RESET lock_timeout');
            $this->releaseKeyShare();
        }

        $this->assertSame(0, JobOrderItem::count());
        $this->postItem($jobOrder, $this->freeForm())->assertCreated();
    }

    public function test_changing_the_currency_takes_the_row_lock_of_the_job_order(): void
    {
        $this->actAs('Admin');
        $jobOrder = $this->jobOrderFor(null, 'USD');
        $this->withoutExceptionHandling();
        $this->holdKeyShare('job_orders', $jobOrder->id);

        try {
            DB::statement("SET lock_timeout = '750ms'");
            $this->putJson("/api/v1/job-orders/{$jobOrder->id}", ['currency' => 'SGD']);
            $this->fail('The currency changed while another instance held the job order: an item could be added in the old one.');
        } catch (QueryException $e) {
            $this->assertSame('55P03', (string) $e->getCode());
        } finally {
            DB::statement('RESET lock_timeout');
            $this->releaseKeyShare();
        }

        $this->assertSame('USD', JobOrder::findOrFail($jobOrder->id)->currency);
    }

    public function test_deleting_a_job_order_takes_the_row_lock_so_an_item_cannot_slip_in(): void
    {
        $this->actAs('Admin');
        $jobOrder = $this->jobOrderFor(null);
        $this->withoutExceptionHandling();
        $this->holdKeyShare('job_orders', $jobOrder->id);

        try {
            DB::statement("SET lock_timeout = '750ms'");
            $this->deleteJson("/api/v1/job-orders/{$jobOrder->id}");
            $this->fail('The job order was deleted while another instance held it.');
        } catch (QueryException $e) {
            $this->assertSame('55P03', (string) $e->getCode());
        } finally {
            DB::statement('RESET lock_timeout');
            $this->releaseKeyShare();
        }

        $this->assertNotSoftDeleted($jobOrder);
    }
}
