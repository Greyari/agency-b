<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\JobOrder;
use App\Models\ServiceItem;
use App\Services\CatalogPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

/** GET service-items/{item}/price-quote: which price applies to a client's job order on a given day, and why. */
final class PriceQuoteTest extends TestCase
{
    use BuildsCatalog;
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Finance');
        $this->client = $this->client('Quote Principal');
    }

    /** @return array<string, mixed> */
    private function quote(ServiceItem $item, ?JobOrder $jobOrder = null, string $date = '2026-06-15'): array
    {
        $jobOrder ??= $this->jobOrderFor($this->client);

        return $this->getJson("/api/v1/service-items/{$item->id}/price-quote?job_order_id={$jobOrder->id}&service_date={$date}")
            ->assertOk()->json('data');
    }

    public function test_a_client_price_beats_the_general_price(): void
    {
        $item = $this->item(['unit' => 'per crew']);
        $this->price($item, ['unit_price' => '80.00']);
        $this->price($item, ['client_id' => $this->client->id, 'unit_price' => '65.50']);

        $this->assertSame([
            'pricing_type' => 'fixed_unit', 'unit' => 'per crew', 'currency' => 'USD', 'service_date' => '2026-06-15',
            'source' => 'client_price', 'unit_price' => '65.50', 'fee_pct' => null,
        ], $this->quote($item));
    }

    public function test_the_general_price_applies_when_the_client_has_none(): void
    {
        $item = $this->item();
        $other = $this->client('Someone Else');
        $this->price($item, ['unit_price' => '80.00']);
        $this->price($item, ['client_id' => $other->id, 'unit_price' => '10.00']);

        $quote = $this->quote($item);

        $this->assertSame('general_price', $quote['source']);
        $this->assertSame('80.00', $quote['unit_price']);
    }

    public function test_it_is_manual_when_nothing_applies(): void
    {
        $item = $this->item();

        $quote = $this->quote($item);

        $this->assertSame('manual', $quote['source']);
        $this->assertNull($quote['unit_price']);
        $this->assertNull($quote['fee_pct']);
        $this->assertSame('fixed_unit', $quote['pricing_type']);
    }

    public function test_the_first_and_last_day_of_the_period_count_and_the_neighbours_do_not(): void
    {
        $item = $this->item();
        $this->price($item, ['client_id' => $this->client->id, 'valid_from' => '2026-03-01', 'valid_to' => '2026-03-31']);
        $jobOrder = $this->jobOrderFor($this->client);

        foreach (['2026-03-01' => 'client_price', '2026-03-15' => 'client_price', '2026-03-31' => 'client_price', '2026-02-28' => 'manual', '2026-04-01' => 'manual'] as $date => $source) {
            $this->assertSame($source, $this->quote($item, $jobOrder, $date)['source'], "on {$date}");
        }
    }

    public function test_the_boundary_days_count_when_the_stored_dates_carry_a_time_part(): void
    {
        // See ServiceItemPriceTest: SQLite keeps 'Y-m-d H:i:s' text, and only whereDate() compares it as a date.
        $item = $this->item();
        DB::table('service_item_prices')->insert([
            'id' => '0199ffff-0000-7000-8000-0000000000b2', 'service_item_id' => $item->id, 'client_id' => $this->client->id, 'currency' => 'USD',
            'unit_price' => 10, 'valid_from' => '2026-03-01 00:00:00', 'valid_to' => '2026-03-31 00:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $jobOrder = $this->jobOrderFor($this->client);

        foreach (['2026-03-01' => 'client_price', '2026-03-31' => 'client_price', '2026-02-28' => 'manual', '2026-04-01' => 'manual'] as $date => $source) {
            $this->assertSame($source, $this->quote($item, $jobOrder, $date)['source'], "on {$date}");
        }
    }

    public function test_an_open_ended_price_applies_from_its_start_on(): void
    {
        $item = $this->item();
        $this->price($item, ['valid_from' => '2026-03-01', 'valid_to' => null]);
        $jobOrder = $this->jobOrderFor($this->client);

        $this->assertSame('manual', $this->quote($item, $jobOrder, '2026-02-28')['source']);
        $this->assertSame('general_price', $this->quote($item, $jobOrder, '2026-03-01')['source']);
        $this->assertSame('general_price', $this->quote($item, $jobOrder, '2031-01-01')['source']);
    }

    public function test_only_the_currency_of_the_job_order_counts(): void
    {
        $item = $this->item();
        $this->price($item, ['currency' => 'USD', 'unit_price' => '80.00']);
        $sgdJob = $this->jobOrderFor($this->client, 'SGD');

        $this->assertSame('manual', $this->quote($item, $sgdJob)['source']);

        $this->price($item, ['currency' => 'SGD', 'unit_price' => '110.00']);
        $quote = $this->quote($item, $sgdJob);
        $this->assertSame('SGD', $quote['currency']);
        $this->assertSame('110.00', $quote['unit_price']);
    }

    public function test_a_job_order_without_a_principal_uses_the_general_price(): void
    {
        $item = $this->item();
        $this->price($item, ['unit_price' => '80.00']);
        $this->price($item, ['client_id' => $this->client->id, 'unit_price' => '65.00']);

        $quote = $this->quote($item, $this->jobOrderFor(null));

        $this->assertSame('general_price', $quote['source']);
        $this->assertSame('80.00', $quote['unit_price']);
    }

    public function test_an_inactive_item_is_still_quoted(): void
    {
        $item = $this->item(['is_active' => false]);
        $this->price($item, ['unit_price' => '80.00']);

        $this->assertSame('general_price', $this->quote($item)['source']);
    }

    public function test_a_cost_plus_item_takes_the_first_fee_that_is_set(): void
    {
        $item = $this->costPlusItem(['default_fee_pct' => '12.50', 'unit' => null]);
        $jobOrder = $this->jobOrderFor($this->client);

        // No price at all: the item's own default, which counts as the catalogue value.
        $quote = $this->quote($item, $jobOrder);
        $this->assertSame(['cost_plus_percent', 'general_price', null, '12.50'], [$quote['pricing_type'], $quote['source'], $quote['unit_price'], $quote['fee_pct']]);

        // A general price with no fee of its own: still the default.
        $general = $this->price($item, ['fee_pct' => null]);
        $this->assertSame('12.50', $this->quote($item, $jobOrder)['fee_pct']);

        // A general fee wins over the default.
        $general->update(['fee_pct' => '10.00']);
        $quote = $this->quote($item, $jobOrder);
        $this->assertSame(['general_price', '10.00'], [$quote['source'], $quote['fee_pct']]);

        // A client row without a fee falls through to the general fee, and the source says so.
        $clientRow = $this->price($item, ['client_id' => $this->client->id, 'fee_pct' => null]);
        $quote = $this->quote($item, $jobOrder);
        $this->assertSame(['general_price', '10.00'], [$quote['source'], $quote['fee_pct']]);

        // A client fee wins over everything.
        $clientRow->update(['fee_pct' => '15.00']);
        $quote = $this->quote($item, $jobOrder);
        $this->assertSame(['client_price', '15.00'], [$quote['source'], $quote['fee_pct']]);
        $this->assertNull($quote['unit_price']);
    }

    public function test_a_client_row_without_a_fee_and_no_general_row_falls_to_the_item_default(): void
    {
        $item = $this->costPlusItem(['default_fee_pct' => '8.00', 'unit' => null]);
        $this->price($item, ['client_id' => $this->client->id, 'fee_pct' => null]);

        $quote = $this->quote($item);

        $this->assertSame(['general_price', '8.00'], [$quote['source'], $quote['fee_pct']]);
    }

    public function test_an_ad_hoc_item_is_always_manual(): void
    {
        $item = $this->item(['pricing_type' => 'ad_hoc', 'unit' => null]);

        $quote = $this->quote($item);

        $this->assertSame('manual', $quote['source']);
        $this->assertNull($quote['unit_price']);
        $this->assertNull($quote['fee_pct']);
        $this->assertSame('ad_hoc', $quote['pricing_type']);
    }

    public function test_the_service_answers_for_a_client_id_a_currency_and_a_date_without_http(): void
    {
        $item = $this->item();
        $this->price($item, ['client_id' => $this->client->id, 'unit_price' => '42.00', 'valid_from' => '2026-03-01', 'valid_to' => '2026-03-31']);
        $service = app(CatalogPricing::class);

        $this->assertSame(
            ['source' => 'client_price', 'unit_price' => '42.00', 'fee_pct' => null],
            $service->quote($item, $this->client->id, 'USD', Carbon::parse('2026-03-31 23:59:00')),
        );
        $this->assertSame('manual', $service->quote($item, $this->client->id, 'USD', '2026-04-01')['source']);
        $this->assertSame('manual', $service->quote($item, null, 'USD', '2026-03-15')['source']);
    }

    public function test_the_date_and_the_job_order_are_required_and_checked(): void
    {
        $item = $this->item();
        $jobOrder = $this->jobOrderFor($this->client);
        $url = "/api/v1/service-items/{$item->id}/price-quote";

        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors(['job_order_id', 'service_date']);
        $this->getJson("{$url}?job_order_id={$jobOrder->id}")->assertUnprocessable()->assertJsonValidationErrors(['service_date']);
        $this->getJson("{$url}?service_date=2026-06-15")->assertUnprocessable()->assertJsonValidationErrors(['job_order_id']);

        foreach (['2026-02-30', '15-06-2026', 'today', '0000-01-01', '2026-6-5'] as $bad) {
            $this->getJson("{$url}?job_order_id={$jobOrder->id}&service_date={$bad}")->assertUnprocessable()->assertJsonValidationErrors(['service_date']);
        }
        $this->getJson("{$url}?job_order_id={$jobOrder->id}&service_date[]=2026-06-15")->assertUnprocessable()->assertJsonValidationErrors(['service_date']);
        $this->getJson("{$url}?job_order_id[]={$jobOrder->id}&service_date=2026-06-15")->assertUnprocessable()->assertJsonValidationErrors(['job_order_id']);
        $this->getJson("{$url}?job_order_id=not-a-uuid&service_date=2026-06-15")->assertUnprocessable()->assertJsonValidationErrors(['job_order_id']);
        $this->getJson("{$url}?job_order_id=0199ffff-0000-7000-8000-000000000001&service_date=2026-06-15")->assertUnprocessable()->assertJsonValidationErrors(['job_order_id']);
    }

    public function test_a_deleted_job_order_is_unknown(): void
    {
        $item = $this->item();
        $jobOrder = $this->jobOrderFor($this->client);
        $jobOrder->delete();

        $this->getJson("/api/v1/service-items/{$item->id}/price-quote?job_order_id={$jobOrder->id}&service_date=2026-06-15")
            ->assertUnprocessable()->assertJsonValidationErrors(['job_order_id']);
    }
}
