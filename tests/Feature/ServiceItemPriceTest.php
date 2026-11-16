<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

/** The dated price list of a catalog item: shape per pricing type, ranges, and the no-overlap rule. */
final class ServiceItemPriceTest extends TestCase
{
    use BuildsCatalog;
    use RefreshDatabase;

    private User $user;

    private ServiceItem $fixed;

    private Client $alpha;

    private Client $beta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->actAs('Finance');
        $this->fixed = $this->item(['code' => 'FIXED-1']);
        $this->alpha = $this->client('Alpha Marine');
        $this->beta = $this->client('Beta Offshore');
    }

    /** @param  array<string, mixed>  $overrides */
    private function pricePayload(array $overrides = []): array
    {
        return array_merge(['currency' => 'USD', 'unitPrice' => 125.5, 'validFrom' => '2026-03-01'], $overrides);
    }

    private function postPrice(ServiceItem $item, array $payload): TestResponse
    {
        return $this->postJson("/api/v1/service-items/{$item->id}/prices", $payload);
    }

    public function test_a_fixed_unit_price_is_stored_and_returned_with_its_client(): void
    {
        $general = $this->postPrice($this->fixed, $this->pricePayload(['notes' => 'Standard rate']))
            ->assertCreated()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.unit_price', '125.50')
            ->assertJsonPath('data.fee_pct', null)
            ->assertJsonPath('data.valid_from', '2026-03-01')
            ->assertJsonPath('data.valid_to', null)
            ->assertJsonPath('data.client_id', null)
            ->assertJsonPath('data.client', null)
            ->assertJsonPath('data.notes', 'Standard rate');
        $this->assertDatabaseHas('service_item_prices', ['id' => $general->json('data.id'), 'service_item_id' => $this->fixed->id]);

        $this->postPrice($this->fixed, $this->pricePayload(['clientId' => $this->alpha->id, 'unitPrice' => 99, 'validTo' => '2026-12-31']))
            ->assertCreated()
            ->assertJsonPath('data.client', ['id' => $this->alpha->id, 'name' => 'Alpha Marine'])
            ->assertJsonPath('data.valid_to', '2026-12-31');

        $this->assertDatabaseHas('service_item_prices', ['id' => $general->json('data.id'), 'created_by' => $this->user->name]);
    }

    public function test_a_fixed_unit_price_needs_a_unit_price_and_refuses_a_fee(): void
    {
        $this->postPrice($this->fixed, ['currency' => 'USD', 'validFrom' => '2026-03-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['unitPrice']);
        $this->postPrice($this->fixed, $this->pricePayload(['unitPrice' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors(['unitPrice']);
        $this->postPrice($this->fixed, $this->pricePayload(['feePct' => 10]))
            ->assertUnprocessable()->assertJsonValidationErrors(['feePct']);

        // A null or '' fee is the same as none.
        $this->postPrice($this->fixed, $this->pricePayload(['feePct' => null]))->assertCreated();
    }

    public function test_a_cost_plus_price_takes_an_optional_fee_and_refuses_a_unit_price(): void
    {
        $cp = $this->costPlusItem();

        $this->postPrice($cp, ['currency' => 'USD', 'validFrom' => '2026-03-01', 'unitPrice' => 5])
            ->assertUnprocessable()->assertJsonValidationErrors(['unitPrice']);

        // An empty fee means "use the item default".
        $this->postPrice($cp, ['currency' => 'USD', 'validFrom' => '2026-03-01'])
            ->assertCreated()->assertJsonPath('data.fee_pct', null)->assertJsonPath('data.unit_price', null);
        $this->postPrice($cp, ['currency' => 'SGD', 'validFrom' => '2026-03-01', 'feePct' => null, 'unitPrice' => null])->assertCreated();
        $this->postPrice($cp, ['currency' => 'IDR', 'validFrom' => '2026-03-01', 'feePct' => 15.25])
            ->assertCreated()->assertJsonPath('data.fee_pct', '15.25');
    }

    public function test_an_ad_hoc_item_has_no_price_list(): void
    {
        $adHoc = $this->item(['pricing_type' => 'ad_hoc', 'unit' => null]);

        $this->postPrice($adHoc, $this->pricePayload())
            ->assertUnprocessable()->assertJsonValidationErrors(['item']);
        $this->assertSame(0, ServiceItemPrice::count());
    }

    public function test_the_period_dates_and_currency_are_validated(): void
    {
        $this->postPrice($this->fixed, $this->pricePayload(['validFrom' => null]))->assertUnprocessable()->assertJsonValidationErrors(['validFrom']);
        $this->postPrice($this->fixed, ['currency' => 'USD', 'unitPrice' => 1])->assertUnprocessable()->assertJsonValidationErrors(['validFrom']);
        $this->postPrice($this->fixed, $this->pricePayload(['currency' => 'EUR']))->assertUnprocessable()->assertJsonValidationErrors(['currency']);
        $this->postPrice($this->fixed, $this->pricePayload(['currency' => null]))->assertUnprocessable()->assertJsonValidationErrors(['currency']);

        foreach (['2026-02-30', '01-03-2026', '2026-3-1', 'tomorrow', ['2026-03-01'], '0000-01-01', '12026-03-01'] as $bad) {
            $this->postPrice($this->fixed, $this->pricePayload(['validFrom' => $bad]))->assertUnprocessable()->assertJsonValidationErrors(['validFrom']);
            $this->postPrice($this->fixed, $this->pricePayload(['validTo' => $bad]))->assertUnprocessable()->assertJsonValidationErrors(['validTo']);
        }
        $this->assertSame(0, ServiceItemPrice::count());
    }

    public function test_the_end_may_not_be_before_the_start_but_may_equal_it(): void
    {
        $this->postPrice($this->fixed, $this->pricePayload(['validFrom' => '2026-03-10', 'validTo' => '2026-03-09']))
            ->assertUnprocessable()->assertJsonValidationErrors(['validTo']);

        $this->postPrice($this->fixed, $this->pricePayload(['validFrom' => '2026-03-10', 'validTo' => '2026-03-10']))->assertCreated();
    }

    public function test_the_client_must_exist_and_not_be_deleted(): void
    {
        $gone = $this->client('Gone Ltd');
        $gone->delete();

        $this->postPrice($this->fixed, $this->pricePayload(['clientId' => $gone->id]))->assertUnprocessable()->assertJsonValidationErrors(['clientId']);
        $this->postPrice($this->fixed, $this->pricePayload(['clientId' => '0199ffff-0000-7000-8000-000000000001']))->assertUnprocessable()->assertJsonValidationErrors(['clientId']);
        $this->postPrice($this->fixed, $this->pricePayload(['clientId' => 'not-a-uuid']))->assertUnprocessable()->assertJsonValidationErrors(['clientId']);
        $this->postPrice($this->fixed, $this->pricePayload(['clientId' => ['x']]))->assertUnprocessable()->assertJsonValidationErrors(['clientId']);
    }

    public function test_amounts_beyond_the_column_are_refused_not_stored_or_crashed(): void
    {
        // Past 9,999,999,999,999.99 the decimal(15,2) column overflows; PostgreSQL answers 22003.
        foreach ([10000000000000, '9999999999999.995', -1, 'abc', [1], '1e30'] as $bad) {
            $this->postPrice($this->fixed, $this->pricePayload(['unitPrice' => $bad]))->assertUnprocessable()->assertJsonValidationErrors(['unitPrice']);
        }

        $cp = $this->costPlusItem();
        foreach ([1000, '999.995', -0.5, 'abc', '1e30'] as $bad) {
            $this->postPrice($cp, ['currency' => 'USD', 'validFrom' => '2026-03-01', 'feePct' => $bad])->assertUnprocessable()->assertJsonValidationErrors(['feePct']);
        }

        // Only "accepted": SQLite keeps a REAL and PHP prints it with 14 digits, so the exact readback of a 15-digit
        // amount is asserted on PostgreSQL (tests/Integration/ServiceItemPricePostgresTest).
        $this->postPrice($this->fixed, $this->pricePayload(['unitPrice' => '9999999999999.99']))->assertCreated();
        $this->postPrice($cp, ['currency' => 'USD', 'validFrom' => '2026-03-01', 'feePct' => '999.99'])->assertCreated()->assertJsonPath('data.fee_pct', '999.99');
        $this->postPrice($this->fixed, $this->pricePayload(['currency' => 'SGD', 'unitPrice' => 0]))->assertCreated();
    }

    public function test_amounts_and_fees_take_at_most_two_decimals(): void
    {
        // Within the ceiling, so only the precision rule can refuse them (PostgreSQL rounds 12.345 on write, SQLite keeps it).
        foreach ([12.345, '12.345', '0.001'] as $bad) {
            $this->postPrice($this->fixed, $this->pricePayload(['unitPrice' => $bad]))->assertUnprocessable()->assertJsonValidationErrors(['unitPrice']);
        }

        $cp = $this->costPlusItem();
        foreach ([12.345, '12.345', '0.001'] as $bad) {
            $this->postPrice($cp, ['currency' => 'USD', 'validFrom' => '2026-03-01', 'feePct' => $bad])->assertUnprocessable()->assertJsonValidationErrors(['feePct']);
        }

        $unit = $this->price($this->fixed, ['unit_price' => '50.00']);
        $fee = $this->price($cp, ['fee_pct' => '10.00']);
        $this->putJson("/api/v1/service-item-prices/{$unit->id}", ['unitPrice' => 12.345])->assertUnprocessable()->assertJsonValidationErrors(['unitPrice']);
        $this->putJson("/api/v1/service-item-prices/{$fee->id}", ['feePct' => 12.345])->assertUnprocessable()->assertJsonValidationErrors(['feePct']);
        $this->assertSame('50.00', $unit->fresh()->unit_price);
        $this->assertSame('10.00', $fee->fresh()->fee_pct);

        // One or two decimals, or none, are fine; so is a partial update that leaves the stored amount alone.
        $this->putJson("/api/v1/service-item-prices/{$unit->id}", ['unitPrice' => '12.34'])->assertOk()->assertJsonPath('data.unit_price', '12.34');
        $this->putJson("/api/v1/service-item-prices/{$unit->id}", ['unitPrice' => 7])->assertOk()->assertJsonPath('data.unit_price', '7.00');
        $this->putJson("/api/v1/service-item-prices/{$unit->id}", ['notes' => 'kept'])->assertOk()->assertJsonPath('data.unit_price', '7.00');
        $this->putJson("/api/v1/service-item-prices/{$fee->id}", ['notes' => 'kept'])->assertOk()->assertJsonPath('data.fee_pct', '10.00');
    }

    public function test_notes_are_capped(): void
    {
        $this->postPrice($this->fixed, $this->pricePayload(['notes' => str_repeat('n', 1001)]))->assertUnprocessable()->assertJsonValidationErrors(['notes']);
        $this->postPrice($this->fixed, $this->pricePayload(['notes' => str_repeat('n', 1000)]))->assertCreated();
    }

    /**
     * Existing price: Alpha, USD, 2026-03-01..2026-03-31. The new one is described by [client, currency, from, to].
     *
     * @return array<string, array{0: ?string, 1: string, 2: string, 3: ?string, 4: int}>
     */
    public static function overlapAgainstAClosedMarch(): array
    {
        return [
            'same period' => ['alpha', 'USD', '2026-03-01', '2026-03-31', 422],
            'starts inside, ends after' => ['alpha', 'USD', '2026-03-15', '2026-04-15', 422],
            'inside' => ['alpha', 'USD', '2026-03-10', '2026-03-20', 422],
            'wraps it' => ['alpha', 'USD', '2026-02-01', '2026-04-30', 422],
            'shares the last day' => ['alpha', 'USD', '2026-03-31', '2026-04-30', 422],
            'shares the first day' => ['alpha', 'USD', '2026-02-01', '2026-03-01', 422],
            'open-ended from inside' => ['alpha', 'USD', '2026-03-31', null, 422],
            'open-ended from before' => ['alpha', 'USD', '2026-01-01', null, 422],
            'the day after' => ['alpha', 'USD', '2026-04-01', '2026-04-30', 201],
            'the day after, open-ended' => ['alpha', 'USD', '2026-04-01', null, 201],
            'the day before' => ['alpha', 'USD', '2026-02-01', '2026-02-28', 201],
            'another currency' => ['alpha', 'SGD', '2026-03-15', '2026-03-20', 201],
            'another client' => ['beta', 'USD', '2026-03-15', '2026-03-20', 201],
            'the general price' => [null, 'USD', '2026-03-15', '2026-03-20', 201],
        ];
    }

    #[DataProvider('overlapAgainstAClosedMarch')]
    public function test_overlapping_periods_for_the_same_item_client_and_currency_are_refused(?string $client, string $currency, string $from, ?string $to, int $status): void
    {
        $this->price($this->fixed, ['client_id' => $this->alpha->id, 'currency' => 'USD', 'valid_from' => '2026-03-01', 'valid_to' => '2026-03-31']);

        $response = $this->postPrice($this->fixed, $this->pricePayload([
            'clientId' => match ($client) {
                'alpha' => $this->alpha->id,
                'beta' => $this->beta->id,
                default => null,
            },
            'currency' => $currency, 'validFrom' => $from, 'validTo' => $to,
        ]));

        $response->assertStatus($status);

        if ($status === 422) {
            $response->assertJsonValidationErrors(['validFrom']);
            $this->assertStringContainsString('already covers part of this period', $response->json('errors.validFrom.0'));
            $this->assertSame(1, ServiceItemPrice::count());
        } else {
            $this->assertSame(2, ServiceItemPrice::count());
        }
    }

    /** @return array<string, array{0: string, 1: ?string, 2: int}> */
    public static function overlapAgainstAnOpenEndedPrice(): array
    {
        return [
            'a later closed period' => ['2026-05-01', '2026-05-31', 422],
            'a later open-ended period' => ['2027-01-01', null, 422],
            'the same start' => ['2026-03-01', '2026-03-02', 422],
            'ending on its first day' => ['2026-02-01', '2026-03-01', 422],
            'ending the day before' => ['2026-02-01', '2026-02-28', 201],
        ];
    }

    #[DataProvider('overlapAgainstAnOpenEndedPrice')]
    public function test_an_open_ended_price_covers_everything_after_its_start(string $from, ?string $to, int $status): void
    {
        $this->price($this->fixed, ['client_id' => $this->alpha->id, 'currency' => 'USD', 'valid_from' => '2026-03-01', 'valid_to' => null]);

        $this->postPrice($this->fixed, $this->pricePayload(['clientId' => $this->alpha->id, 'validFrom' => $from, 'validTo' => $to]))
            ->assertStatus($status);
    }

    public function test_overlap_ignores_a_time_part_in_the_stored_dates(): void
    {
        // A `date` value written with a time part ('Y-m-d H:i:s') is stored as that text on SQLite; a raw `<=` against
        // a bare date then misses the boundary day. PostgreSQL strips the time part on write, so this holds there too.
        DB::table('service_item_prices')->insert([
            'id' => '0199ffff-0000-7000-8000-0000000000b1', 'service_item_id' => $this->fixed->id, 'client_id' => null, 'currency' => 'USD',
            'unit_price' => 10, 'valid_from' => '2026-03-01 00:00:00', 'valid_to' => '2026-03-31 00:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([['2026-02-01', '2026-03-01', 422], ['2026-03-31', '2026-04-30', 422], ['2026-04-01', null, 201]] as [$from, $to, $status]) {
            $this->postPrice($this->fixed, $this->pricePayload(['validFrom' => $from, 'validTo' => $to]))->assertStatus($status);
        }
    }

    public function test_a_general_price_only_collides_with_another_general_price(): void
    {
        $this->price($this->fixed, ['client_id' => null, 'valid_from' => '2026-03-01', 'valid_to' => '2026-03-31']);

        // NULL client matches only NULL: a client price in the same window is a different row.
        $this->postPrice($this->fixed, $this->pricePayload(['clientId' => $this->alpha->id, 'validFrom' => '2026-03-10', 'validTo' => '2026-03-20']))->assertCreated();
        $this->postPrice($this->fixed, $this->pricePayload(['clientId' => null, 'validFrom' => '2026-03-10', 'validTo' => '2026-03-20']))
            ->assertUnprocessable()->assertJsonValidationErrors(['validFrom']);
    }

    public function test_other_items_do_not_collide(): void
    {
        $other = $this->item();
        $this->price($this->fixed, ['valid_from' => '2026-03-01', 'valid_to' => '2026-03-31']);

        $this->postPrice($other, $this->pricePayload(['validFrom' => '2026-03-10', 'validTo' => '2026-03-20']))->assertCreated();
    }

    public function test_an_update_into_an_overlap_is_refused_and_an_update_of_itself_is_not(): void
    {
        $march = $this->price($this->fixed, ['valid_from' => '2026-03-01', 'valid_to' => '2026-03-31']);
        $april = $this->price($this->fixed, ['valid_from' => '2026-04-01', 'valid_to' => '2026-04-30']);

        $this->putJson("/api/v1/service-item-prices/{$april->id}", ['validFrom' => '2026-03-31'])
            ->assertUnprocessable()->assertJsonValidationErrors(['validFrom']);
        $this->putJson("/api/v1/service-item-prices/{$april->id}", ['validTo' => null, 'validFrom' => '2026-03-15'])
            ->assertUnprocessable()->assertJsonValidationErrors(['validFrom']);
        $this->assertSame('2026-04-01', $april->fresh()->valid_from->format('Y-m-d'));

        // Its own period, same dates, a new amount: not a collision with itself.
        $this->putJson("/api/v1/service-item-prices/{$march->id}", ['validFrom' => '2026-03-01', 'validTo' => '2026-03-31', 'unitPrice' => 150])
            ->assertOk()->assertJsonPath('data.unit_price', '150.00');

        // Stretching into the gap-free neighbour is a collision; stretching into free time is not.
        $this->putJson("/api/v1/service-item-prices/{$march->id}", ['validTo' => '2026-04-01'])->assertUnprocessable()->assertJsonValidationErrors(['validFrom']);
        $this->putJson("/api/v1/service-item-prices/{$april->id}", ['validTo' => null])->assertOk()->assertJsonPath('data.valid_to', null);
    }

    public function test_an_update_is_partial(): void
    {
        $price = $this->price($this->fixed, [
            'client_id' => $this->alpha->id, 'currency' => 'SGD', 'unit_price' => '80.00',
            'valid_from' => '2026-03-01', 'valid_to' => '2026-03-31', 'notes' => 'Original note',
        ]);

        $this->putJson("/api/v1/service-item-prices/{$price->id}", ['notes' => 'Edited'])->assertOk();
        $fresh = $price->fresh();
        $this->assertSame('Edited', $fresh->notes);
        $this->assertSame($this->alpha->id, $fresh->client_id);
        $this->assertSame('SGD', $fresh->currency);
        $this->assertSame('80.00', $fresh->unit_price);
        $this->assertSame('2026-03-01', $fresh->valid_from->format('Y-m-d'));
        $this->assertSame('2026-03-31', $fresh->valid_to->format('Y-m-d'));

        // An explicit null clears what may be cleared: the end (open-ended), the note, the client (general price).
        $this->putJson("/api/v1/service-item-prices/{$price->id}", ['validTo' => null, 'notes' => null, 'clientId' => null])
            ->assertOk()->assertJsonPath('data.valid_to', null)->assertJsonPath('data.notes', null)->assertJsonPath('data.client', null);
        $this->assertNull($price->fresh()->client_id);
        $this->assertSame('80.00', $price->fresh()->unit_price);

        // ...but not what the item's type requires.
        $this->putJson("/api/v1/service-item-prices/{$price->id}", ['unitPrice' => null])->assertUnprocessable()->assertJsonValidationErrors(['unitPrice']);
        $this->putJson("/api/v1/service-item-prices/{$price->id}", ['currency' => null])->assertUnprocessable()->assertJsonValidationErrors(['currency']);
        $this->putJson("/api/v1/service-item-prices/{$price->id}", ['feePct' => 5])->assertUnprocessable()->assertJsonValidationErrors(['feePct']);
        $this->putJson("/api/v1/service-item-prices/{$price->id}", ['validTo' => '2025-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['validTo']);
    }

    public function test_a_cost_plus_fee_can_be_cleared_back_to_the_item_default(): void
    {
        $cp = $this->costPlusItem();
        $price = $this->price($cp, ['fee_pct' => '20.00']);

        $this->putJson("/api/v1/service-item-prices/{$price->id}", ['feePct' => null])->assertOk()->assertJsonPath('data.fee_pct', null);
        $this->putJson("/api/v1/service-item-prices/{$price->id}", ['unitPrice' => 3])->assertUnprocessable()->assertJsonValidationErrors(['unitPrice']);
    }

    public function test_the_list_puts_the_general_price_first_then_by_client_currency_and_newest_start(): void
    {
        $zeta = $this->client('Zeta Shipping');
        $zetaUsd = $this->price($this->fixed, ['client_id' => $zeta->id, 'currency' => 'USD', 'valid_from' => '2026-01-01']);
        $alphaOld = $this->price($this->fixed, ['client_id' => $this->alpha->id, 'currency' => 'USD', 'valid_from' => '2026-01-01', 'valid_to' => '2026-05-31']);
        $alphaNew = $this->price($this->fixed, ['client_id' => $this->alpha->id, 'currency' => 'USD', 'valid_from' => '2026-06-01']);
        $alphaSgd = $this->price($this->fixed, ['client_id' => $this->alpha->id, 'currency' => 'SGD', 'valid_from' => '2026-01-01']);
        $generalUsd = $this->price($this->fixed, ['client_id' => null, 'currency' => 'USD', 'valid_from' => '2026-01-01']);
        $generalSgd = $this->price($this->fixed, ['client_id' => null, 'currency' => 'SGD', 'valid_from' => '2026-01-01']);
        $this->price($this->item(), ['currency' => 'USD']); // another item's price never appears

        $rows = $this->getJson("/api/v1/service-items/{$this->fixed->id}/prices")->assertOk()->json('data');

        $this->assertSame(
            [$generalSgd->id, $generalUsd->id, $alphaSgd->id, $alphaNew->id, $alphaOld->id, $zetaUsd->id],
            array_column($rows, 'id'),
        );
        $this->assertNull($rows[0]['client']);
        $this->assertSame(['id' => $this->alpha->id, 'name' => 'Alpha Marine'], $rows[2]['client']);
        $this->assertSame('Zeta Shipping', $rows[5]['client']['name']);
    }

    public function test_a_client_deleted_since_still_shows_its_name(): void
    {
        $this->price($this->fixed, ['client_id' => $this->alpha->id]);
        $this->alpha->delete();

        $this->getJson("/api/v1/service-items/{$this->fixed->id}/prices")
            ->assertOk()->assertJsonPath('data.0.client.name', 'Alpha Marine');
    }

    public function test_deleting_a_price_removes_it_and_leaves_an_audit_row(): void
    {
        $price = $this->price($this->fixed);

        $this->deleteJson("/api/v1/service-item-prices/{$price->id}")->assertNoContent();

        $this->assertModelMissing($price);
        $this->assertSame(1, Activity::where('event', 'deleted')->where('subject_type', $price->getMorphClass())->where('subject_id', $price->id)->count());
    }

    public function test_creating_and_changing_a_price_are_audited(): void
    {
        $id = $this->postPrice($this->fixed, $this->pricePayload())->assertCreated()->json('data.id');
        $this->putJson("/api/v1/service-item-prices/{$id}", ['unitPrice' => 200])->assertOk();

        $this->assertSame(1, Activity::where('subject_id', $id)->where('event', 'created')->count());
        $this->assertSame(1, Activity::where('subject_id', $id)->where('event', 'updated')->count());
    }

    public function test_the_prices_of_an_unknown_item_are_a_404(): void
    {
        $this->getJson('/api/v1/service-items/0199ffff-0000-7000-8000-000000000001/prices')->assertNotFound();
        $this->putJson('/api/v1/service-item-prices/0199ffff-0000-7000-8000-000000000001', ['notes' => 'x'])->assertNotFound();
    }

    public function test_the_item_price_count_follows_the_list(): void
    {
        $this->price($this->fixed);
        $this->price($this->fixed, ['currency' => 'SGD']);

        $this->getJson('/api/v1/service-items')->assertOk()->assertJsonPath('data.0.prices_count', 2);
    }
}
