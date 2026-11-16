<?php

namespace Tests\Feature;

use App\Enums\ServicePricingType;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Services\JobSheetPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsJobSheet;
use Tests\TestCase;

/**
 * The arithmetic of a job-sheet item and the rules that govern changing it: exact decimal sums, the override reason,
 * the typed bill amount that stops recomputing, and the ceilings. Written as the Admin, who holds both capability
 * groups; who may send which key is JobSheetAccessTest.
 */
final class JobSheetPricingTest extends TestCase
{
    use BuildsJobSheet;
    use RefreshDatabase;

    private JobOrder $jobOrder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Admin');
        $this->jobOrder = $this->jobOrderFor($this->client('Acme Shipping'));
    }

    /* ── the arithmetic, on its own ─────────────────────────────────────────── */

    /** @return array<string, array{0: ?ServicePricingType, 1: ?string, 2: ?string, 3: ?string, 4: ?string, 5: ?string}> */
    public static function computations(): array
    {
        $fixed = ServicePricingType::FixedUnit;
        $plus = ServicePricingType::CostPlusPercent;

        return [
            'fixed: 1.5 x 2.35' => [$fixed, '1.5', '2.35', null, null, '3.53'],
            'fixed: half a cent rounds up where a float rounds down' => [$fixed, '1.005', '1.00', null, null, '1.01'],
            'fixed: 3 x 0.10 is exactly 0.30' => [$fixed, '3', '0.10', null, null, '0.30'],
            'fixed: a thousandth of 500' => [$fixed, '0.001', '500.00', null, null, '0.50'],
            'fixed: below half a cent rounds down' => [$fixed, '1.004', '1.00', null, null, '1.00'],
            'fixed: beyond float precision stays exact' => [$fixed, '123456789.123', '1234567890123.45', null, null, '152415787668997801087.23'],
            'fixed: no unit price yet' => [$fixed, '2', null, null, null, null],
            'fixed: cost and fee do not take part' => [$fixed, '2', '5.00', '99.00', '50.00', '10.00'],
            'cost plus: 100.00 at 12.50 percent' => [$plus, '1', null, '100.00', '12.50', '112.50'],
            'cost plus: 37.49625 rounds to 37.50' => [$plus, '1', null, '33.33', '12.50', '37.50'],
            'cost plus: 0.015 rounds up to 0.02' => [$plus, '1', null, '0.01', '50.00', '0.02'],
            'cost plus: 0.011 rounds down to 0.01' => [$plus, '1', null, '0.01', '10.00', '0.01'],
            'cost plus: half a percent' => [$plus, '1', null, '10.00', '0.50', '10.05'],
            'cost plus: a zero fee bills the cost' => [$plus, '1', null, '80.00', '0.00', '80.00'],
            'cost plus: qty does not take part' => [$plus, '7', null, '100.00', '10.00', '110.00'],
            'cost plus: no cost yet' => [$plus, '1', null, null, '12.50', null],
            'cost plus: no fee' => [$plus, '1', null, '100.00', null, null],
            'ad hoc is never computed' => [ServicePricingType::AdHoc, '1', '10.00', '5.00', '10.00', null],
            'no catalog item is never computed' => [null, '1', '10.00', '5.00', '10.00', null],
        ];
    }

    #[DataProvider('computations')]
    public function test_the_billing_amount_is_computed_exactly(?ServicePricingType $type, ?string $qty, ?string $unitPrice, ?string $cost, ?string $feePct, ?string $expected): void
    {
        $this->assertSame($expected, (new JobSheetPricing)->computedBilling($type, $qty, $unitPrice, $cost, $feePct));
    }

    /* ── helpers ───────────────────────────────────────────────────────────── */

    /** A fixed-unit item priced 100.00 for the client, added with qty 2: billing 200.00, source client_price. */
    private function fixedItemId(array $overrides = []): string
    {
        $item = $this->item();
        $this->price($item, ['unit_price' => '100.00', 'client_id' => $this->jobOrder->owner_id]);

        return $this->postItem($this->jobOrder, $this->fromCatalog($item, $overrides + ['qty' => 2]))->assertCreated()->json('data.id');
    }

    /** A cost-plus item with the client's fee of 10.00 percent, no cost yet. */
    private function costPlusItemId(array $overrides = []): string
    {
        $item = $this->costPlusItem();
        $this->price($item, ['fee_pct' => '10.00', 'client_id' => $this->jobOrder->owner_id]);

        return $this->postItem($this->jobOrder, $this->fromCatalog($item, $overrides))->assertCreated()->json('data.id');
    }

    private function adHocItemId(): string
    {
        return $this->postItem($this->jobOrder, $this->fromCatalog($this->item(['pricing_type' => 'ad_hoc'])))->assertCreated()->json('data.id');
    }

    private function freeFormItemId(): string
    {
        return $this->postItem($this->jobOrder, $this->freeForm())->assertCreated()->json('data.id');
    }

    /* ── cost-plus ─────────────────────────────────────────────────────────── */

    public function test_entering_the_cost_computes_the_billing_amount(): void
    {
        $id = $this->costPlusItemId();

        $this->putItem($id, ['cost' => '250.00'])
            ->assertOk()
            ->assertJsonPath('data.cost', '250.00')
            ->assertJsonPath('data.billing_amount', '275.00')
            ->assertJsonPath('data.billing_overridden', false)
            ->assertJsonPath('data.price_source', 'client_price')
            ->assertJsonPath('data.pricing_status', 'ready');
        $this->putItem($id, ['cost' => '33.33', 'feePct' => '10.00'])->assertOk()->assertJsonPath('data.billing_amount', '36.66');
    }

    public function test_clearing_the_cost_takes_the_item_back_to_waiting(): void
    {
        $id = $this->costPlusItemId();
        $this->putItem($id, ['cost' => '250.00'])->assertOk();

        $this->putItem($id, ['cost' => null])
            ->assertOk()->assertJsonPath('data.cost', null)->assertJsonPath('data.billing_amount', null)->assertJsonPath('data.pricing_status', 'awaiting_cost');
    }

    /**
     * D7 in reverse: a typed amount needs the cost, so it cannot outlive the cost. Without this the item answered
     * `awaiting_cost` and a billable amount at once, and the sheet total counted it.
     */
    public function test_clearing_the_cost_of_an_overridden_item_ends_the_override_and_the_amount(): void
    {
        $id = $this->costPlusItemId();
        $this->putItem($id, ['cost' => '100.00'])->assertOk()->assertJsonPath('data.billing_amount', '110.00');
        $this->putItem($id, ['billingAmount' => '105.00', 'priceOverrideReason' => 'Round figure'])
            ->assertOk()->assertJsonPath('data.billing_overridden', true)->assertJsonPath('data.billing_amount', '105.00');
        $this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk()->assertJsonPath('meta.billing_total', '105.00')->assertJsonPath('meta.awaiting_count', 0);

        $this->putItem($id, ['cost' => null])
            ->assertOk()
            ->assertJsonPath('data.cost', null)
            ->assertJsonPath('data.billing_overridden', false)
            ->assertJsonPath('data.billing_amount', null)
            ->assertJsonPath('data.pricing_status', 'awaiting_cost')
            ->assertJsonPath('data.price_override_reason', 'Round figure');
        $this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk()->assertJsonPath('meta.billing_total', '0.00')->assertJsonPath('meta.awaiting_count', 1);

        // The next cost is computed afresh; the old typed amount is gone for good.
        $this->putItem($id, ['cost' => '200.00'])->assertOk()->assertJsonPath('data.billing_amount', '220.00')->assertJsonPath('data.billing_overridden', false);
    }

    public function test_clearing_the_unit_price_of_an_overridden_item_ends_the_override_and_the_amount(): void
    {
        $id = $this->fixedItemId();
        $this->putItem($id, ['billingAmount' => '150.00', 'priceOverrideReason' => 'Package discount'])
            ->assertOk()->assertJsonPath('data.billing_overridden', true)->assertJsonPath('data.billing_amount', '150.00');
        $this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk()->assertJsonPath('meta.billing_total', '150.00');

        // Withdrawing the catalog's unit price is a change of price, so it wants its reason as it always did.
        $this->putItem($id, ['unitPrice' => null, 'priceOverrideReason' => 'Price withdrawn'])
            ->assertOk()
            ->assertJsonPath('data.unit_price', null)
            ->assertJsonPath('data.billing_overridden', false)
            ->assertJsonPath('data.billing_amount', null)
            ->assertJsonPath('data.pricing_status', 'awaiting_price')
            ->assertJsonPath('data.price_override_reason', 'Price withdrawn');
        $this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk()->assertJsonPath('meta.billing_total', '0.00')->assertJsonPath('meta.awaiting_count', 1);

        $this->putItem($id, ['unitPrice' => '30.00'])->assertOk()->assertJsonPath('data.billing_amount', '60.00')->assertJsonPath('data.billing_overridden', false);
    }

    public function test_clearing_the_unit_price_of_an_overridden_manual_item_needs_no_reason(): void
    {
        $item = $this->item();
        $id = $this->postItem($this->jobOrder, $this->fromCatalog($item, ['qty' => 4]))->assertCreated()->json('data.id');
        $this->putItem($id, ['unitPrice' => '25.00'])->assertOk()->assertJsonPath('data.billing_amount', '100.00');
        $this->putItem($id, ['billingAmount' => '90.00', 'priceOverrideReason' => 'Round figure'])->assertOk()->assertJsonPath('data.billing_overridden', true);

        $this->putItem($id, ['unitPrice' => null])
            ->assertOk()
            ->assertJsonPath('data.billing_overridden', false)
            ->assertJsonPath('data.billing_amount', null)
            ->assertJsonPath('data.pricing_status', 'awaiting_price')
            ->assertJsonPath('data.price_override_reason', 'Round figure');
    }

    public function test_a_cost_plus_item_cannot_be_billed_before_its_cost_is_known(): void
    {
        $id = $this->costPlusItemId();

        $this->putItem($id, ['billingAmount' => '100.00', 'priceOverrideReason' => 'client agreed'])
            ->assertUnprocessable()->assertJsonValidationErrors(['billingAmount'])
            ->assertJsonPath('errors.billingAmount.0', 'Enter the cost first.');
        $this->assertNull(JobOrderItem::findOrFail($id)->billing_amount);
    }

    public function test_a_cost_plus_item_needs_a_fee_percentage(): void
    {
        $id = $this->costPlusItemId();

        $this->putItem($id, ['feePct' => null])->assertUnprocessable()->assertJsonValidationErrors(['feePct']);
    }

    public function test_changing_the_fee_needs_a_reason_and_makes_it_manual(): void
    {
        $id = $this->costPlusItemId();
        $this->putItem($id, ['cost' => '100.00'])->assertOk()->assertJsonPath('data.billing_amount', '110.00');

        $this->putItem($id, ['feePct' => '20.00'])
            ->assertUnprocessable()->assertJsonValidationErrors(['priceOverrideReason']);
        $this->assertSame('10.00', JobOrderItem::findOrFail($id)->fee_pct);

        $this->putItem($id, ['feePct' => '20.00', 'priceOverrideReason' => 'Rush job'])
            ->assertOk()
            ->assertJsonPath('data.fee_pct', '20.00')
            ->assertJsonPath('data.price_source', 'manual')
            ->assertJsonPath('data.price_override_reason', 'Rush job')
            ->assertJsonPath('data.billing_amount', '120.00');
        // Manual from here on: another change needs no new reason.
        $this->putItem($id, ['feePct' => '25.00'])->assertOk()->assertJsonPath('data.billing_amount', '125.00')->assertJsonPath('data.price_override_reason', 'Rush job');
    }

    public function test_a_fee_equal_to_the_quoted_one_is_no_change(): void
    {
        $id = $this->costPlusItemId();

        $this->putItem($id, ['feePct' => 10, 'cost' => '100.00'])
            ->assertOk()->assertJsonPath('data.price_source', 'client_price')->assertJsonPath('data.price_override_reason', null);
        $this->putItem($id, ['feePct' => '10.0'])->assertOk()->assertJsonPath('data.price_source', 'client_price');
    }

    /* ── fixed unit ────────────────────────────────────────────────────────── */

    public function test_changing_the_qty_recomputes_the_billing_amount(): void
    {
        $id = $this->fixedItemId();

        $this->putItem($id, ['qty' => '3.5'])->assertOk()->assertJsonPath('data.billing_amount', '350.00');
        $this->putItem($id, ['qty' => '0.001'])->assertOk()->assertJsonPath('data.billing_amount', '0.10');
    }

    public function test_changing_a_catalog_priced_unit_price_needs_a_reason_and_makes_it_manual(): void
    {
        $id = $this->fixedItemId();

        $this->putItem($id, ['unitPrice' => '90.00'])->assertUnprocessable()->assertJsonValidationErrors(['priceOverrideReason']);
        $this->assertSame('100.00', JobOrderItem::findOrFail($id)->unit_price);

        $this->putItem($id, ['unitPrice' => '90.00', 'priceOverrideReason' => 'Negotiated by phone'])
            ->assertOk()
            ->assertJsonPath('data.unit_price', '90.00')
            ->assertJsonPath('data.price_source', 'manual')
            ->assertJsonPath('data.price_override_reason', 'Negotiated by phone')
            ->assertJsonPath('data.billing_amount', '180.00');
        $this->putItem($id, ['unitPrice' => '95.00'])->assertOk()->assertJsonPath('data.billing_amount', '190.00');
    }

    public function test_a_unit_price_equal_to_the_quoted_one_is_no_change_whatever_its_spelling(): void
    {
        $id = $this->fixedItemId();

        foreach ([100, '100', '100.00', 100.0, '100.0'] as $same) {
            $this->putItem($id, ['unitPrice' => $same])
                ->assertOk()->assertJsonPath('data.price_source', 'client_price')->assertJsonPath('data.price_override_reason', null);
        }
    }

    public function test_the_first_price_on_a_manual_item_needs_no_reason(): void
    {
        $item = $this->item();
        $id = $this->postItem($this->jobOrder, $this->fromCatalog($item, ['qty' => 4]))->assertCreated()->json('data.id');

        $this->putItem($id, ['unitPrice' => '25.00'])
            ->assertOk()
            ->assertJsonPath('data.price_source', 'manual')
            ->assertJsonPath('data.price_override_reason', null)
            ->assertJsonPath('data.billing_amount', '100.00')
            ->assertJsonPath('data.pricing_status', 'ready');
    }

    public function test_a_unit_price_can_be_entered_with_the_item_at_creation(): void
    {
        $item = $this->item();

        $this->postItem($this->jobOrder, $this->fromCatalog($item, ['qty' => 4, 'unitPrice' => '25.00']))
            ->assertCreated()->assertJsonPath('data.billing_amount', '100.00')->assertJsonPath('data.price_source', 'manual');
    }

    public function test_overriding_the_quoted_price_at_creation_needs_a_reason_too(): void
    {
        $item = $this->item();
        $this->price($item, ['unit_price' => '100.00']);

        $this->postItem($this->jobOrder, $this->fromCatalog($item, ['unitPrice' => '80.00']))
            ->assertUnprocessable()->assertJsonValidationErrors(['priceOverrideReason']);
        $this->assertSame(0, JobOrderItem::count());

        $this->postItem($this->jobOrder, $this->fromCatalog($item, ['unitPrice' => '80.00', 'priceOverrideReason' => 'Loyalty']))
            ->assertCreated()->assertJsonPath('data.unit_price', '80.00')->assertJsonPath('data.price_source', 'manual')->assertJsonPath('data.billing_amount', '80.00');
        $this->postItem($this->jobOrder, $this->fromCatalog($item, ['unitPrice' => '100']))
            ->assertCreated()->assertJsonPath('data.price_source', 'general_price');
    }

    /* ── the reason ────────────────────────────────────────────────────────── */

    /** @return array<string, array{0: mixed}> */
    public static function unusableReasons(): array
    {
        return ['missing' => [null], 'empty' => [''], 'blank' => ['   '], 'too long' => [str_repeat('x', 501)], 'not a string' => [['x']], 'a number' => [12]];
    }

    #[DataProvider('unusableReasons')]
    public function test_an_override_without_a_usable_reason_is_refused(mixed $reason): void
    {
        $id = $this->fixedItemId();

        $this->putItem($id, ['unitPrice' => '90.00', 'priceOverrideReason' => $reason])
            ->assertUnprocessable()->assertJsonValidationErrors(['priceOverrideReason']);
        $this->assertSame('100.00', JobOrderItem::findOrFail($id)->unit_price);
    }

    public function test_the_reason_is_trimmed_and_may_be_500_characters(): void
    {
        $id = $this->fixedItemId();

        $this->putItem($id, ['unitPrice' => '90.00', 'priceOverrideReason' => '  '.str_repeat('é', 500).'  '])
            ->assertOk()->assertJsonPath('data.price_override_reason', str_repeat('é', 500));
    }

    public function test_the_reason_stays_until_replaced(): void
    {
        $id = $this->fixedItemId();
        $this->putItem($id, ['unitPrice' => '90.00', 'priceOverrideReason' => 'First reason'])->assertOk();

        $this->putItem($id, ['qty' => 5])->assertOk()->assertJsonPath('data.price_override_reason', 'First reason');
        $this->putItem($id, ['priceOverrideReason' => null])->assertOk()->assertJsonPath('data.price_override_reason', 'First reason');
        $this->putItem($id, ['unitPrice' => '80.00', 'priceOverrideReason' => 'Second reason'])->assertOk()->assertJsonPath('data.price_override_reason', 'Second reason');
    }

    public function test_the_override_is_in_the_audit_trail_with_its_reason(): void
    {
        $id = $this->fixedItemId();
        $this->putItem($id, ['unitPrice' => '90.00', 'priceOverrideReason' => 'Negotiated'])->assertOk();

        $row = Activity::where('subject_id', $id)->where('event', 'updated')->latest('id')->firstOrFail();

        $this->assertSame('90.00', $row->attribute_changes['attributes']['unit_price']);
        $this->assertSame('100.00', $row->attribute_changes['old']['unit_price']);
        $this->assertSame('manual', $row->attribute_changes['attributes']['price_source']);
        $this->assertSame('Negotiated', $row->attribute_changes['attributes']['price_override_reason']);
    }

    /* ── the typed bill amount ─────────────────────────────────────────────── */

    public function test_a_bill_amount_different_from_the_computed_one_needs_a_reason_and_stops_recomputing(): void
    {
        $id = $this->fixedItemId();

        $this->putItem($id, ['billingAmount' => '150.00'])->assertUnprocessable()->assertJsonValidationErrors(['priceOverrideReason']);
        $this->assertSame('200.00', JobOrderItem::findOrFail($id)->billing_amount);

        $this->putItem($id, ['billingAmount' => '150.00', 'priceOverrideReason' => 'Package discount'])
            ->assertOk()
            ->assertJsonPath('data.billing_amount', '150.00')
            ->assertJsonPath('data.billing_overridden', true)
            ->assertJsonPath('data.price_source', 'client_price')
            ->assertJsonPath('data.unit_price', '100.00')
            ->assertJsonPath('data.price_override_reason', 'Package discount');
    }

    public function test_a_bill_amount_equal_to_the_computed_one_is_no_override(): void
    {
        $id = $this->fixedItemId();

        $this->putItem($id, ['billingAmount' => 200])
            ->assertOk()->assertJsonPath('data.billing_overridden', false)->assertJsonPath('data.price_override_reason', null);
    }

    public function test_a_typed_bill_amount_survives_changes_to_qty_cost_unit_price_and_fee(): void
    {
        $id = $this->fixedItemId();
        $this->putItem($id, ['billingAmount' => '150.00', 'priceOverrideReason' => 'Package discount'])->assertOk();

        $this->putItem($id, ['qty' => 10])->assertOk()->assertJsonPath('data.billing_amount', '150.00')->assertJsonPath('data.billing_overridden', true);
        $this->putItem($id, ['cost' => '40.00'])->assertOk()->assertJsonPath('data.billing_amount', '150.00');
        $this->putItem($id, ['unitPrice' => '120.00', 'priceOverrideReason' => 'Also repriced'])->assertOk()->assertJsonPath('data.billing_amount', '150.00');

        $plus = $this->costPlusItemId();
        $this->putItem($plus, ['cost' => '100.00'])->assertOk();
        $this->putItem($plus, ['billingAmount' => '105.00', 'priceOverrideReason' => 'Round figure'])->assertOk();
        $this->putItem($plus, ['cost' => '200.00'])->assertOk()->assertJsonPath('data.billing_amount', '105.00');
        $this->putItem($plus, ['feePct' => '50.00', 'priceOverrideReason' => 'Fee too'])->assertOk()->assertJsonPath('data.billing_amount', '105.00')->assertJsonPath('data.price_source', 'manual');
    }

    public function test_sending_the_typed_amount_again_is_no_new_override(): void
    {
        $id = $this->fixedItemId();
        $this->putItem($id, ['billingAmount' => '150.00', 'priceOverrideReason' => 'Package discount'])->assertOk();

        $this->putItem($id, ['billingAmount' => '150.00', 'qty' => 3])->assertOk()->assertJsonPath('data.billing_amount', '150.00')->assertJsonPath('data.billing_overridden', true);
        // A different typed amount is a new override and wants its own reason.
        $this->putItem($id, ['billingAmount' => '140.00'])->assertUnprocessable()->assertJsonValidationErrors(['priceOverrideReason']);
        $this->putItem($id, ['billingAmount' => '140.00', 'priceOverrideReason' => 'More discount'])->assertOk()->assertJsonPath('data.billing_amount', '140.00');
    }

    public function test_typing_the_computed_amount_again_ends_the_override(): void
    {
        $id = $this->fixedItemId();
        $this->putItem($id, ['billingAmount' => '150.00', 'priceOverrideReason' => 'Package discount'])->assertOk();

        $this->putItem($id, ['billingAmount' => '200.00'])
            ->assertOk()->assertJsonPath('data.billing_overridden', false)->assertJsonPath('data.billing_amount', '200.00');
        $this->putItem($id, ['qty' => 3])->assertOk()->assertJsonPath('data.billing_amount', '300.00');
    }

    public function test_a_null_bill_amount_clears_the_override_and_recomputes(): void
    {
        $id = $this->fixedItemId();
        $this->putItem($id, ['billingAmount' => '150.00', 'priceOverrideReason' => 'Package discount'])->assertOk();
        $this->putItem($id, ['qty' => 4])->assertOk()->assertJsonPath('data.billing_amount', '150.00');

        $this->putItem($id, ['billingAmount' => null])
            ->assertOk()->assertJsonPath('data.billing_overridden', false)->assertJsonPath('data.billing_amount', '400.00')
            ->assertJsonPath('data.price_override_reason', 'Package discount');
        $this->putItem($id, ['qty' => 1])->assertOk()->assertJsonPath('data.billing_amount', '100.00');
    }

    public function test_a_null_bill_amount_on_a_computed_item_changes_nothing(): void
    {
        $id = $this->fixedItemId();

        $this->putItem($id, ['billingAmount' => null])->assertOk()->assertJsonPath('data.billing_amount', '200.00');
    }

    public function test_a_bill_amount_needs_the_unit_price_first(): void
    {
        $id = $this->postItem($this->jobOrder, $this->fromCatalog($this->item()))->assertCreated()->json('data.id');

        $this->putItem($id, ['billingAmount' => '10.00', 'priceOverrideReason' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['billingAmount'])
            ->assertJsonPath('errors.billingAmount.0', 'Enter the unit price first.');
        // The unit price sent in the same request counts.
        $this->putItem($id, ['unitPrice' => '10.00', 'billingAmount' => '8.00', 'priceOverrideReason' => 'x'])
            ->assertOk()->assertJsonPath('data.billing_amount', '8.00')->assertJsonPath('data.billing_overridden', true);
    }

    /* ── ad hoc and free-form ──────────────────────────────────────────────── */

    public function test_an_ad_hoc_item_takes_the_typed_amount_without_a_reason(): void
    {
        foreach ([$this->adHocItemId(), $this->freeFormItemId()] as $id) {
            $this->putItem($id, ['billingAmount' => '75.50'])
                ->assertOk()
                ->assertJsonPath('data.billing_amount', '75.50')
                ->assertJsonPath('data.billing_overridden', false)
                ->assertJsonPath('data.price_override_reason', null)
                ->assertJsonPath('data.pricing_status', 'ready');
            $this->putItem($id, ['qty' => 9])->assertOk()->assertJsonPath('data.billing_amount', '75.50');
        }
    }

    public function test_a_null_bill_amount_empties_an_ad_hoc_amount(): void
    {
        $id = $this->adHocItemId();
        $this->putItem($id, ['billingAmount' => '75.50'])->assertOk();

        $this->putItem($id, ['billingAmount' => null])
            ->assertOk()->assertJsonPath('data.billing_amount', null)->assertJsonPath('data.pricing_status', 'awaiting_price');
    }

    public function test_a_cost_can_be_recorded_on_any_item_and_never_computes_a_fixed_or_ad_hoc_amount(): void
    {
        $fixed = $this->fixedItemId();
        $adHoc = $this->adHocItemId();

        $this->putItem($fixed, ['cost' => '60.00'])->assertOk()->assertJsonPath('data.cost', '60.00')->assertJsonPath('data.billing_amount', '200.00');
        $this->putItem($adHoc, ['cost' => '60.00'])->assertOk()->assertJsonPath('data.cost', '60.00')->assertJsonPath('data.billing_amount', null);
    }

    /* ── what the type refuses ─────────────────────────────────────────────── */

    public function test_a_fee_belongs_to_cost_plus_items_only(): void
    {
        foreach ([$this->fixedItemId(), $this->adHocItemId(), $this->freeFormItemId()] as $id) {
            $this->putItem($id, ['feePct' => '10.00'])->assertUnprocessable()->assertJsonValidationErrors(['feePct']);
            // Nothing to refuse in "no fee".
            $this->putItem($id, ['feePct' => null])->assertOk();
        }
    }

    public function test_a_unit_price_is_not_for_cost_plus_items(): void
    {
        $id = $this->costPlusItemId();

        $this->putItem($id, ['unitPrice' => '10.00'])->assertUnprocessable()->assertJsonValidationErrors(['unitPrice']);
        $this->putItem($id, ['unitPrice' => null])->assertOk();
    }

    public function test_a_unit_price_on_an_ad_hoc_or_free_form_item_is_information_only(): void
    {
        foreach ([$this->adHocItemId(), $this->freeFormItemId()] as $id) {
            $this->putItem($id, ['unitPrice' => '12.00', 'qty' => 3])
                ->assertOk()->assertJsonPath('data.unit_price', '12.00')->assertJsonPath('data.billing_amount', null)->assertJsonPath('data.price_source', 'manual');
        }
    }

    /* ── ceilings ──────────────────────────────────────────────────────────── */

    public function test_a_computed_amount_above_the_ceiling_is_refused_and_nothing_is_saved(): void
    {
        $id = $this->fixedItemId();

        $this->putItem($id, ['unitPrice' => '9999999999999.99', 'priceOverrideReason' => 'Huge'])
            ->assertUnprocessable()->assertJsonValidationErrors(['billingAmount']);

        $row = JobOrderItem::findOrFail($id);
        $this->assertSame('100.00', $row->unit_price);
        $this->assertSame('200.00', $row->billing_amount);
        $this->assertSame('client_price', $row->price_source->value);
    }

    public function test_a_computed_amount_exactly_at_the_ceiling_is_accepted(): void
    {
        $id = $this->fixedItemId();

        $this->putItem($id, ['qty' => 1, 'unitPrice' => '9999999999999.99', 'priceOverrideReason' => 'Largest'])
            ->assertOk()->assertJsonPath('data.billing_amount', '9999999999999.99');
    }

    public function test_a_cost_plus_amount_above_the_ceiling_is_refused(): void
    {
        $id = $this->costPlusItemId();

        $this->putItem($id, ['cost' => '9999999999999.99'])->assertUnprocessable()->assertJsonValidationErrors(['billingAmount']);
        $this->assertNull(JobOrderItem::findOrFail($id)->cost);
    }

    public function test_an_item_added_with_a_computed_amount_above_the_ceiling_is_refused(): void
    {
        $item = $this->item();
        $this->price($item, ['unit_price' => '9999999999999.99']);

        $this->postItem($this->jobOrder, $this->fromCatalog($item, ['qty' => 2]))->assertUnprocessable()->assertJsonValidationErrors(['billingAmount']);
        $this->assertSame(0, JobOrderItem::count());
    }

    public function test_a_typed_amount_may_replace_an_over_ceiling_computation(): void
    {
        $id = $this->fixedItemId();
        $this->putItem($id, ['billingAmount' => '150.00', 'priceOverrideReason' => 'Package discount'])->assertOk();

        // Overridden: the computed value is not stored, so its size is not a problem.
        $this->putItem($id, ['unitPrice' => '9999999999999.99', 'qty' => 5, 'priceOverrideReason' => 'Typo'])
            ->assertOk()->assertJsonPath('data.billing_amount', '150.00');
    }
}
