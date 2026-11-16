<?php

namespace Tests\Integration;

use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCatalog;

/**
 * What only the production database can prove about the catalog: the overlap check is serialised by a row lock on
 * the item, the numeric ceilings fit the columns (PostgreSQL raises 22003 where SQLite stores anything), malformed
 * ids are answered rather than crashed on (22P02), and the period boundaries hold on real `date` columns.
 */
final class ServiceItemPricePostgresTest extends PostgresTestCase
{
    use BuildsCatalog;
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
        DB::table('service_item_prices')->delete();
        DB::table('service_items')->delete();
        DB::table('job_orders')->where('vessel_name', 'MV CATALOG')->delete();
        DB::table('clients')->where('name', 'like', 'Pg Catalog%')->delete();
    }

    /** @return array<string, mixed> */
    private function pricePayload(array $overrides = []): array
    {
        return array_merge(['currency' => 'USD', 'unitPrice' => 10, 'validFrom' => '2026-03-01', 'validTo' => '2026-03-31'], $overrides);
    }

    /**
     * Another instance holding the item's row: FOR UPDATE is what a concurrent price writer holds after its own
     * lockForUpdate(). FOR NO KEY UPDATE is the one that proves OUR lock is taken: it conflicts with the FOR UPDATE
     * this code asks for but not with the FOR KEY SHARE the foreign key check takes on the parent when a price is
     * inserted. Under FOR UPDATE alone the insert would wait on that foreign key check even with no explicit lock in
     * the code, and the test could not tell.
     *
     * @return array<string, array{0: string}>
     */
    public static function lockModesHeldByAnotherInstance(): array
    {
        return ['FOR UPDATE' => ['FOR UPDATE'], 'FOR NO KEY UPDATE' => ['FOR NO KEY UPDATE']];
    }

    #[DataProvider('lockModesHeldByAnotherInstance')]
    public function test_a_price_cannot_be_written_while_another_instance_holds_the_item(string $mode): void
    {
        $this->actAs('Finance');
        $item = $this->item();

        $other = DB::connection(self::OTHER);
        $other->beginTransaction();
        $other->select("SELECT id FROM service_items WHERE id = ? {$mode}", [$item->id]);

        $this->withoutExceptionHandling();

        try {
            DB::statement("SET lock_timeout = '750ms'");
            $this->postJson("/api/v1/service-items/{$item->id}/prices", $this->pricePayload());
            $this->fail('A price was written while another instance held the item: the overlap check is not serialised.');
        } catch (QueryException $e) {
            $this->assertSame('55P03', (string) $e->getCode());
        } finally {
            DB::statement('RESET lock_timeout');
            $other->rollBack();
        }

        $this->assertSame(0, ServiceItemPrice::count());

        // Released: the same request goes through.
        $this->postJson("/api/v1/service-items/{$item->id}/prices", $this->pricePayload())->assertCreated();
    }

    public function test_an_update_and_a_delete_of_the_item_wait_for_the_same_lock(): void
    {
        $this->actAs('Finance');
        $item = $this->item();
        $other = DB::connection(self::OTHER);
        $this->withoutExceptionHandling();

        foreach ([
            fn () => $this->putJson("/api/v1/service-items/{$item->id}", ['name' => 'Locked out']),
            fn () => $this->deleteJson("/api/v1/service-items/{$item->id}"),
        ] as $request) {
            $other->beginTransaction();
            $other->select('SELECT id FROM service_items WHERE id = ? FOR NO KEY UPDATE', [$item->id]);

            try {
                DB::statement("SET lock_timeout = '750ms'");
                $request();
                $this->fail('The item was changed while another instance held it.');
            } catch (QueryException $e) {
                $this->assertSame('55P03', (string) $e->getCode());
            } finally {
                DB::statement('RESET lock_timeout');
                $other->rollBack();
            }
        }

        $this->assertModelExists($item);
    }

    public function test_values_at_the_validation_ceiling_fit_the_columns_and_one_cent_over_is_refused(): void
    {
        $this->actAs('Finance');
        $fixed = $this->item();
        $costPlus = $this->costPlusItem();

        $this->postJson("/api/v1/service-items/{$fixed->id}/prices", $this->pricePayload(['unitPrice' => '9999999999999.99']))
            ->assertCreated()->assertJsonPath('data.unit_price', '9999999999999.99');
        $this->postJson("/api/v1/service-items/{$costPlus->id}/prices", ['currency' => 'USD', 'validFrom' => '2026-03-01', 'feePct' => '999.99'])
            ->assertCreated()->assertJsonPath('data.fee_pct', '999.99');
        $this->postJson('/api/v1/service-items', [
            'categoryId' => $fixed->category_id, 'code' => 'CEIL-1', 'name' => 'Ceiling', 'pricingType' => 'cost_plus_percent', 'defaultFeePct' => '999.99',
        ])->assertCreated()->assertJsonPath('data.default_fee_pct', '999.99');

        // Over the ceiling, with the rounding PostgreSQL would apply: all 422, none a 500 (22003).
        foreach (['10000000000000', '9999999999999.995', '99999999999999999999'] as $over) {
            $this->postJson("/api/v1/service-items/{$fixed->id}/prices", $this->pricePayload(['currency' => 'SGD', 'unitPrice' => $over]))
                ->assertUnprocessable()->assertJsonValidationErrors(['unitPrice']);
        }
        foreach (['1000', '999.995'] as $over) {
            $this->postJson("/api/v1/service-items/{$costPlus->id}/prices", ['currency' => 'SGD', 'validFrom' => '2026-03-01', 'feePct' => $over])
                ->assertUnprocessable()->assertJsonValidationErrors(['feePct']);
            $this->postJson('/api/v1/service-items', [
                'categoryId' => $fixed->category_id, 'code' => 'CEIL-2', 'name' => 'Over', 'pricingType' => 'cost_plus_percent', 'defaultFeePct' => $over,
            ])->assertUnprocessable()->assertJsonValidationErrors(['defaultFeePct']);
        }
    }

    public function test_malformed_ids_are_answered_not_crashed_on(): void
    {
        $this->actAs('Finance');
        $item = $this->item();

        $this->getJson('/api/v1/service-items?ids[]=abc')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/service-items?ids[]=abc&ids[]={$item->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/service-items?categoryId=abc')->assertUnprocessable()->assertJsonValidationErrors(['categoryId']);
        $this->postJson('/api/v1/service-items', ['categoryId' => 'abc', 'code' => 'X', 'name' => 'X', 'pricingType' => 'ad_hoc'])
            ->assertUnprocessable()->assertJsonValidationErrors(['categoryId']);
        $this->postJson("/api/v1/service-items/{$item->id}/prices", $this->pricePayload(['clientId' => 'abc']))
            ->assertUnprocessable()->assertJsonValidationErrors(['clientId']);
        $this->getJson("/api/v1/service-items/{$item->id}/price-quote?job_order_id=abc&service_date=2026-03-01")
            ->assertUnprocessable()->assertJsonValidationErrors(['job_order_id']);

        // A malformed id in the path is a 404, where an unconstrained uuid binding would be a 500 (22P02).
        $this->getJson('/api/v1/service-items/abc/prices')->assertNotFound();
        $this->putJson('/api/v1/service-item-prices/abc', ['notes' => 'x'])->assertNotFound();
        $this->deleteJson('/api/v1/service-items/abc')->assertNotFound();
        $this->putJson('/api/v1/invoice-line-categories/abc', ['name' => 'x'])->assertNotFound();
        $this->deleteJson('/api/v1/invoice-line-categories/abc')->assertNotFound();
    }

    public function test_the_price_list_is_ordered_general_first_then_client_name_currency_and_newest_start(): void
    {
        $this->actAs('Finance');
        $item = $this->item();
        $alpha = $this->client('Pg Catalog Alpha');
        $beta = $this->client('Pg Catalog Beta');

        // Created in an order that is not the expected one, so insertion order cannot pass for the sort.
        $betaUsd = $this->price($item, ['client_id' => $beta->id, 'currency' => 'USD']);
        $alphaUsdOld = $this->price($item, ['client_id' => $alpha->id, 'currency' => 'USD', 'valid_from' => '2026-01-01', 'valid_to' => '2026-06-30']);
        $generalUsd = $this->price($item, ['client_id' => null, 'currency' => 'USD']);
        $alphaSgd = $this->price($item, ['client_id' => $alpha->id, 'currency' => 'SGD']);
        $alphaUsdNew = $this->price($item, ['client_id' => $alpha->id, 'currency' => 'USD', 'valid_from' => '2026-07-01']);
        $generalSgd = $this->price($item, ['client_id' => null, 'currency' => 'SGD']);

        // A soft-deleted client still names its prices (the sort looks the name up with trashed rows included).
        $beta->delete();

        $this->assertSame(
            [$generalSgd->id, $generalUsd->id, $alphaSgd->id, $alphaUsdNew->id, $alphaUsdOld->id, $betaUsd->id],
            $this->getJson("/api/v1/service-items/{$item->id}/prices")->assertOk()->json('data.*.id'),
        );
    }

    public function test_merging_clients_waits_for_the_item_lock_like_every_other_price_writer(): void
    {
        $item = $this->item();
        $survivor = $this->client('Pg Catalog Survivor');
        $duplicate = $this->client('Pg Catalog Duplicate');
        $this->price($item, ['client_id' => $duplicate->id]);

        $other = DB::connection(self::OTHER);
        $other->beginTransaction();
        // FOR NO KEY UPDATE conflicts with the FOR UPDATE the merge asks for, but not with the foreign key check's lock.
        $other->select('SELECT id FROM service_items WHERE id = ? FOR NO KEY UPDATE', [$item->id]);

        try {
            DB::statement("SET lock_timeout = '750ms'");
            Artisan::call('agency:merge-clients', ['survivor' => $survivor->id, 'merged' => [$duplicate->id]]);
            $this->fail('The merge ran while another instance held the item: it does not take the price writers\' lock.');
        } catch (QueryException $e) {
            $this->assertSame('55P03', (string) $e->getCode());
        } finally {
            DB::statement('RESET lock_timeout');
            $other->rollBack();
        }

        // Nothing moved, and released, the same merge goes through.
        $this->assertSame($duplicate->id, ServiceItemPrice::firstOrFail()->client_id);
        $this->assertSame(0, Artisan::call('agency:merge-clients', ['survivor' => $survivor->id, 'merged' => [$duplicate->id]]));
        $this->assertSame($survivor->id, ServiceItemPrice::firstOrFail()->client_id);
    }

    public function test_the_quote_boundaries_hold_on_real_date_columns(): void
    {
        $this->actAs('Finance');
        $client = $this->client('Pg Catalog Principal');
        $item = $this->item();
        $jobOrder = $this->jobOrderFor($client);
        $this->postJson("/api/v1/service-items/{$item->id}/prices", $this->pricePayload(['clientId' => $client->id, 'unitPrice' => 77]))->assertCreated();

        $this->assertSame('date', DB::selectOne("SELECT data_type FROM information_schema.columns WHERE table_name = 'service_item_prices' AND column_name = 'valid_from'")->data_type);

        foreach (['2026-03-01' => 'client_price', '2026-03-31' => 'client_price', '2026-02-28' => 'manual', '2026-04-01' => 'manual'] as $date => $source) {
            $this->getJson("/api/v1/service-items/{$item->id}/price-quote?job_order_id={$jobOrder->id}&service_date={$date}")
                ->assertOk()->assertJsonPath('data.source', $source);
        }
    }

    public function test_overlap_is_judged_on_real_date_columns_too(): void
    {
        $this->actAs('Finance');
        $item = $this->item();
        $this->postJson("/api/v1/service-items/{$item->id}/prices", $this->pricePayload())->assertCreated();

        $this->postJson("/api/v1/service-items/{$item->id}/prices", $this->pricePayload(['validFrom' => '2026-03-31', 'validTo' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors(['validFrom']);
        $this->postJson("/api/v1/service-items/{$item->id}/prices", $this->pricePayload(['validFrom' => '2026-04-01', 'validTo' => null]))->assertCreated();
        $this->postJson("/api/v1/service-items/{$item->id}/prices", $this->pricePayload(['validFrom' => '2026-02-01', 'validTo' => '2026-02-28']))->assertCreated();

        $this->assertSame(3, ServiceItem::findOrFail($item->id)->prices()->count());
    }

    public function test_a_client_with_prices_and_a_category_in_use_cannot_be_deleted_not_crashed_on(): void
    {
        $this->actAs('Admin');
        $client = $this->client('Pg Catalog Pricey');
        $item = $this->item();
        $this->price($item, ['client_id' => $client->id]);

        $this->deleteJson("/api/v1/clients/{$client->id}")->assertUnprocessable();
        $this->deleteJson("/api/v1/invoice-line-categories/{$item->category_id}")->assertUnprocessable();
    }
}
