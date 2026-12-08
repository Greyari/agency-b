<?php

namespace Tests\Feature;

use App\Models\JobOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsJobSheet;
use Tests\TestCase;

/** Adding items to a job sheet: the catalog quote, what is refused, and what the list returns. */
final class JobSheetItemTest extends TestCase
{
    use BuildsJobSheet;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->actAs('Admin');
    }

    /* ── add from the catalog, per pricing type ─────────────────────────────── */

    public function test_a_fixed_item_takes_the_client_price_and_bills_qty_times_price(): void
    {
        $client = $this->client('Acme Shipping');
        $item = $this->item();
        $this->price($item, ['unit_price' => '100.00']);
        $this->price($item, ['unit_price' => '80.00', 'client_id' => $client->id]);
        $jobOrder = $this->jobOrderFor($client);

        $this->postItem($jobOrder, $this->fromCatalog($item, ['qty' => 2.5]))
            ->assertCreated()
            ->assertJsonPath('data.price_source', 'client_price')
            ->assertJsonPath('data.unit_price', '80.00')
            ->assertJsonPath('data.qty', '2.500')
            ->assertJsonPath('data.billing_amount', '200.00')
            ->assertJsonPath('data.billing_overridden', false)
            ->assertJsonPath('data.pricing_status', 'ready')
            ->assertJsonPath('data.description', $item->name)
            ->assertJsonPath('data.category_id', $item->category_id)
            ->assertJsonPath('data.source', 'contract')
            ->assertJsonPath('data.service_date', '2026-03-10');
    }

    public function test_a_fixed_item_falls_back_to_the_general_price(): void
    {
        $item = $this->item();
        $this->price($item, ['unit_price' => '100.00']);
        $jobOrder = $this->jobOrderFor($this->client('Acme Shipping'));

        $this->postItem($jobOrder, $this->fromCatalog($item))
            ->assertCreated()
            ->assertJsonPath('data.price_source', 'general_price')
            ->assertJsonPath('data.unit_price', '100.00')
            ->assertJsonPath('data.qty', '1.000')
            ->assertJsonPath('data.billing_amount', '100.00');
    }

    public function test_a_fixed_item_without_a_price_is_manual_and_waits_for_one(): void
    {
        $item = $this->item();
        $jobOrder = $this->jobOrderFor($this->client('Acme Shipping'));

        $this->postItem($jobOrder, $this->fromCatalog($item))
            ->assertCreated()
            ->assertJsonPath('data.price_source', 'manual')
            ->assertJsonPath('data.unit_price', null)
            ->assertJsonPath('data.billing_amount', null)
            ->assertJsonPath('data.pricing_status', 'awaiting_price');
    }

    public function test_a_cost_plus_item_waits_for_its_cost_and_takes_the_fee_from_the_quote(): void
    {
        $client = $this->client('Acme Shipping');
        $item = $this->costPlusItem();
        $this->price($item, ['fee_pct' => '15.00', 'client_id' => $client->id]);
        $jobOrder = $this->jobOrderFor($client);

        $this->postItem($jobOrder, $this->fromCatalog($item))
            ->assertCreated()
            ->assertJsonPath('data.price_source', 'client_price')
            ->assertJsonPath('data.fee_pct', '15.00')
            ->assertJsonPath('data.cost', null)
            ->assertJsonPath('data.unit_price', null)
            ->assertJsonPath('data.billing_amount', null)
            ->assertJsonPath('data.pricing_status', 'awaiting_cost');
    }

    public function test_a_cost_plus_item_without_any_price_row_takes_the_item_default_fee(): void
    {
        $item = $this->costPlusItem(['default_fee_pct' => '12.50']);
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, $this->fromCatalog($item))
            ->assertCreated()
            ->assertJsonPath('data.price_source', 'general_price')
            ->assertJsonPath('data.fee_pct', '12.50')
            ->assertJsonPath('data.pricing_status', 'awaiting_cost');
    }

    public function test_an_ad_hoc_item_and_a_free_form_item_are_manual(): void
    {
        $adHoc = $this->item(['pricing_type' => 'ad_hoc']);
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, $this->fromCatalog($adHoc))
            ->assertCreated()
            ->assertJsonPath('data.price_source', 'manual')
            ->assertJsonPath('data.billing_amount', null)
            ->assertJsonPath('data.pricing_status', 'awaiting_price');

        $this->postItem($jobOrder, $this->freeForm())
            ->assertCreated()
            ->assertJsonPath('data.service_item_id', null)
            ->assertJsonPath('data.service_item', null)
            ->assertJsonPath('data.price_source', 'manual')
            ->assertJsonPath('data.pricing_status', 'awaiting_price');
    }

    public function test_the_quote_uses_the_currency_and_client_of_the_job_order(): void
    {
        $acme = $this->client('Acme Shipping');
        $other = $this->client('Other Shipping');
        $item = $this->item();
        $this->price($item, ['unit_price' => '10.00', 'currency' => 'USD', 'client_id' => $acme->id]);
        $this->price($item, ['unit_price' => '20.00', 'currency' => 'SGD', 'client_id' => $acme->id]);
        $this->price($item, ['unit_price' => '30.00', 'currency' => 'SGD', 'client_id' => $other->id]);
        $this->price($item, ['unit_price' => '40.00', 'currency' => 'SGD']);

        $this->postItem($this->jobOrderFor($acme, 'SGD'), $this->fromCatalog($item))
            ->assertCreated()->assertJsonPath('data.unit_price', '20.00')->assertJsonPath('data.price_source', 'client_price');
        $this->postItem($this->jobOrderFor($acme, 'USD'), $this->fromCatalog($item))
            ->assertCreated()->assertJsonPath('data.unit_price', '10.00');
        $this->postItem($this->jobOrderFor($acme, 'IDR'), $this->fromCatalog($item))
            ->assertCreated()->assertJsonPath('data.price_source', 'manual');
        // Another client's price never applies; the general one does.
        $this->postItem($this->jobOrderFor($this->client('Third Shipping'), 'SGD'), $this->fromCatalog($item))
            ->assertCreated()->assertJsonPath('data.unit_price', '40.00')->assertJsonPath('data.price_source', 'general_price');
    }

    public function test_the_quote_is_taken_on_the_service_date(): void
    {
        $item = $this->item();
        $this->price($item, ['unit_price' => '10.00', 'valid_from' => '2026-01-01', 'valid_to' => '2026-03-31']);
        $this->price($item, ['unit_price' => '20.00', 'valid_from' => '2026-04-01']);
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, $this->fromCatalog($item, ['serviceDate' => '2026-03-31']))->assertCreated()->assertJsonPath('data.unit_price', '10.00');
        $this->postItem($jobOrder, $this->fromCatalog($item, ['serviceDate' => '2026-04-01']))->assertCreated()->assertJsonPath('data.unit_price', '20.00');
        $this->postItem($jobOrder, $this->fromCatalog($item, ['serviceDate' => '2025-12-31']))->assertCreated()->assertJsonPath('data.price_source', 'manual');
    }

    public function test_the_price_is_a_snapshot_that_neither_a_catalog_change_nor_a_new_service_date_moves(): void
    {
        $item = $this->item();
        $price = $this->price($item, ['unit_price' => '100.00', 'valid_from' => '2026-01-01', 'valid_to' => '2026-03-31']);
        $jobOrder = $this->jobOrderFor(null);
        $id = $this->postItem($jobOrder, $this->fromCatalog($item, ['qty' => 2]))->assertCreated()->json('data.id');

        $price->update(['unit_price' => '999.00']);
        $this->price($item, ['unit_price' => '555.00', 'valid_from' => '2026-04-01']);

        // A date outside the price period would quote something else (or nothing): the stored price stays.
        $this->putItem($id, ['serviceDate' => '2026-05-15'])
            ->assertOk()
            ->assertJsonPath('data.service_date', '2026-05-15')
            ->assertJsonPath('data.unit_price', '100.00')
            ->assertJsonPath('data.price_source', 'general_price')
            ->assertJsonPath('data.billing_amount', '200.00');
    }

    /* ── what is refused on add ────────────────────────────────────────────── */

    public function test_a_free_form_item_needs_a_description_and_a_category(): void
    {
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, ['source' => 'by_request', 'serviceDate' => '2026-03-10'])
            ->assertUnprocessable()->assertJsonValidationErrors(['description', 'categoryId']);
        $this->postItem($jobOrder, $this->freeForm(['description' => '   ']))
            ->assertUnprocessable()->assertJsonValidationErrors(['description']);
        $this->assertSame(0, JobOrderItem::count());
    }

    public function test_a_catalog_item_may_override_its_description_and_category(): void
    {
        $item = $this->item(['name' => 'Hotel night']);
        $visa = $this->category('Visa');
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, $this->fromCatalog($item, ['description' => 'Hotel night, 4 star, 3 crew', 'categoryId' => $visa->id]))
            ->assertCreated()
            ->assertJsonPath('data.description', 'Hotel night, 4 star, 3 crew')
            ->assertJsonPath('data.category_id', $visa->id)
            ->assertJsonPath('data.category.name', 'Visa');
    }

    public function test_the_source_and_the_service_date_are_required(): void
    {
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, ['description' => 'X', 'categoryId' => $this->category()->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['source', 'serviceDate']);
        $this->postItem($jobOrder, $this->freeForm(['source' => 'walk_in']))
            ->assertUnprocessable()->assertJsonValidationErrors(['source']);
    }

    public function test_an_inactive_unknown_or_malformed_catalog_item_is_refused_on_service_item_id(): void
    {
        $inactive = $this->item(['is_active' => false]);
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, $this->fromCatalog($inactive))->assertUnprocessable()->assertJsonValidationErrors(['serviceItemId']);
        $this->postItem($jobOrder, $this->freeForm(['serviceItemId' => '0199ffff-0000-7000-8000-00000000dead']))
            ->assertUnprocessable()->assertJsonValidationErrors(['serviceItemId']);
        $this->postItem($jobOrder, $this->freeForm(['serviceItemId' => 'not-a-uuid']))
            ->assertUnprocessable()->assertJsonValidationErrors(['serviceItemId']);
        $this->assertSame(0, JobOrderItem::count());
    }

    public function test_an_unknown_or_malformed_category_is_refused(): void
    {
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, $this->freeForm(['categoryId' => '0199ffff-0000-7000-8000-00000000dead']))
            ->assertUnprocessable()->assertJsonValidationErrors(['categoryId']);
        $this->postItem($jobOrder, $this->freeForm(['categoryId' => 'abc']))
            ->assertUnprocessable()->assertJsonValidationErrors(['categoryId']);
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function invalidValues(): array
    {
        return [
            'service date before the window' => ['serviceDate', '1899-12-31'],
            'service date after the window' => ['serviceDate', '3000-01-01'],
            'service date year zero' => ['serviceDate', '0000-01-01'],
            'service date not a date' => ['serviceDate', '2026-02-30'],
            'service date wrong format' => ['serviceDate', '10/03/2026'],
            'qty zero' => ['qty', 0],
            'qty below one thousandth' => ['qty', '0.0005'],
            'qty negative' => ['qty', -1],
            'qty four decimals' => ['qty', '1.2345'],
            'qty over the ceiling' => ['qty', '1000000000'],
            'qty not a number' => ['qty', 'many'],
            'unit price negative' => ['unitPrice', -1],
            'unit price over the ceiling' => ['unitPrice', '10000000000000'],
            'unit price rounds over the ceiling' => ['unitPrice', '9999999999999.995'],
            'unit price three decimals' => ['unitPrice', '1.234'],
            'cost negative' => ['cost', '-0.01'],
            'cost over the ceiling' => ['cost', '10000000000000'],
            'cost three decimals' => ['cost', '1.234'],
            'fee over the ceiling' => ['feePct', '1000'],
            'fee negative' => ['feePct', '-1'],
            'fee three decimals' => ['feePct', '1.234'],
            'billing amount negative' => ['billingAmount', '-1'],
            'billing amount over the ceiling' => ['billingAmount', '10000000000000'],
            'billing amount three decimals' => ['billingAmount', '1.234'],
            'reason too long' => ['priceOverrideReason', str_repeat('x', 501)],
            'reason not a string' => ['priceOverrideReason', ['x']],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_every_ceiling_and_format_is_a_422_on_its_own_key(string $key, mixed $value): void
    {
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, $this->freeForm([$key => $value]))->assertUnprocessable()->assertJsonValidationErrors([$key]);
        $this->assertSame(0, JobOrderItem::count());
    }

    public function test_values_at_the_ceilings_are_accepted(): void
    {
        $jobOrder = $this->jobOrderFor(null);

        $this->postItem($jobOrder, $this->freeForm([
            'serviceDate' => '2999-12-31', 'qty' => '999999999.999', 'billingAmount' => '9999999999999.99',
        ]))->assertCreated()->assertJsonPath('data.qty', '999999999.999')->assertJsonPath('data.service_date', '2999-12-31');
        $this->postItem($jobOrder, $this->freeForm(['serviceDate' => '1900-01-01', 'qty' => '0.001']))
            ->assertCreated()->assertJsonPath('data.service_date', '1900-01-01')->assertJsonPath('data.qty', '0.001');
    }

    public function test_a_json_number_for_qty_is_exact(): void
    {
        $item = $this->item();
        $this->price($item, ['unit_price' => '2.35']);

        $this->postItem($this->jobOrderFor(null), $this->fromCatalog($item, ['qty' => 1.5]))
            ->assertCreated()->assertJsonPath('data.qty', '1.500')->assertJsonPath('data.billing_amount', '3.53');
    }

    public function test_an_item_is_stamped_with_who_added_it(): void
    {
        $jobOrder = $this->jobOrderFor(null);

        $response = $this->postItem($jobOrder, $this->freeForm())->assertCreated();

        $this->assertDatabaseHas('job_order_items', [
            'id' => $response->json('data.id'), 'requested_by' => $this->user->id, 'created_by' => $this->user->id,
        ]);
        $response->assertJsonPath('data.requested_by_name', $this->user->name)->assertJsonPath('data.requested_by', $this->user->id);
    }

    public function test_requested_by_and_created_by_cannot_be_chosen_by_the_caller(): void
    {
        $other = User::factory()->create(['role' => 'Ops', 'is_active' => true]);
        $jobOrder = $this->jobOrderFor(null);

        $id = $this->postItem($jobOrder, $this->freeForm(['requestedBy' => $other->id, 'requested_by' => $other->id, 'createdBy' => $other->id]))
            ->assertCreated()->json('data.id');

        $this->assertSame($this->user->id, JobOrderItem::findOrFail($id)->requested_by);
        $this->assertSame($this->user->id, JobOrderItem::findOrFail($id)->created_by);
    }

    public function test_a_deleted_job_order_takes_no_items(): void
    {
        $jobOrder = $this->jobOrderFor(null);
        $jobOrder->delete();

        $this->postItem($jobOrder, $this->freeForm())->assertNotFound();
        $this->getJson("/api/v1/job-orders/{$jobOrder->id}/items")->assertNotFound();
    }

    /* ── list ───────────────────────────────────────────────────────────────── */

    public function test_the_list_is_ordered_by_service_date_then_creation_and_carries_totals(): void
    {
        $jobOrder = $this->jobOrderFor(null);
        $late = $this->itemRow($jobOrder, ['description' => 'late', 'service_date' => '2026-03-12', 'billing_amount' => '10.00']);
        $this->travel(1)->minutes();
        $first = $this->itemRow($jobOrder, ['description' => 'first', 'service_date' => '2026-03-10', 'billing_amount' => '20.50']);
        $this->travel(1)->minutes();
        $second = $this->itemRow($jobOrder, ['description' => 'second', 'service_date' => '2026-03-10', 'billing_amount' => null]);

        $response = $this->getJson("/api/v1/job-orders/{$jobOrder->id}/items")->assertOk();

        $this->assertSame([$first->id, $second->id, $late->id], $response->json('data.*.id'));
        $response->assertJsonPath('meta.billing_total', '30.50')->assertJsonPath('meta.awaiting_count', 1);
    }

    public function test_an_empty_list_has_zero_totals(): void
    {
        $jobOrder = $this->jobOrderFor(null);

        $this->getJson("/api/v1/job-orders/{$jobOrder->id}/items")
            ->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.billing_total', '0.00')->assertJsonPath('meta.cost_total', '0.00')->assertJsonPath('meta.awaiting_count', 0);
    }

    public function test_the_totals_are_exact_decimal_sums(): void
    {
        $jobOrder = $this->jobOrderFor(null);
        foreach (['0.10', '0.20', '0.30'] as $amount) {
            $this->itemRow($jobOrder, ['billing_amount' => $amount, 'cost' => '0.05']);
        }

        $this->getJson("/api/v1/job-orders/{$jobOrder->id}/items")
            ->assertOk()->assertJsonPath('meta.billing_total', '0.60')->assertJsonPath('meta.cost_total', '0.15');
    }

    public function test_the_list_only_names_the_items_of_its_own_job_order(): void
    {
        $mine = $this->jobOrderFor(null);
        $theirs = $this->jobOrderFor(null);
        $this->itemRow($theirs, ['description' => 'theirs']);
        $row = $this->itemRow($mine, ['description' => 'mine']);

        $this->getJson("/api/v1/job-orders/{$mine->id}/items")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $row->id);
    }

    public function test_a_row_carries_its_category_catalog_item_requester_and_attachments(): void
    {
        $item = $this->item(['name' => 'Hotel night', 'unit' => 'per night']);
        $jobOrder = $this->jobOrderFor(null);
        $row = $this->itemRow($jobOrder, ['service_item_id' => $item->id, 'requested_by' => $this->user->id]);
        $row->attachments()->create(['file_path' => 'attachments/a.pdf', 'file_name' => 'a.pdf', 'mime_type' => 'application/pdf', 'size' => 1234, 'uploaded_by' => $this->user->id]);

        $data = $this->getJson("/api/v1/job-orders/{$jobOrder->id}/items")->assertOk()->json('data.0');

        $this->assertSame(['id', 'name'], array_keys($data['category']));
        $this->assertSame(['id', 'code', 'name', 'pricing_type', 'unit', 'formula_config'], array_keys($data['service_item']));
        $this->assertSame('per night', $data['service_item']['unit']);
        $this->assertSame($this->user->name, $data['requested_by_name']);
        $this->assertSame(['id', 'file_name', 'size', 'created_at', 'can_download'], array_keys($data['attachments'][0]));
        $this->assertSame('a.pdf', $data['attachments'][0]['file_name']);
        $this->assertArrayNotHasKey('file_path', $data['attachments'][0]);
        $this->assertSame($this->user->id, $data['requested_by']);
    }

    /* ── ids ────────────────────────────────────────────────────────────────── */

    public function test_a_malformed_id_in_the_path_is_a_404_and_an_unknown_one_too(): void
    {
        $unknown = '0199ffff-0000-7000-8000-00000000dead';

        foreach ([
            ['GET', 'job-orders/abc'], ['GET', 'job-orders/abc/items'], ['POST', 'job-orders/abc/items'],
            ['PUT', 'job-order-items/abc'], ['DELETE', 'job-order-items/abc'], ['POST', 'job-order-items/abc/attachments'],
            ['GET', 'job-order-item-attachments/abc/download'], ['DELETE', 'job-order-item-attachments/abc'], ['GET', 'job-order-item-attachments/abc/file'],
            ['GET', "job-orders/{$unknown}"], ['GET', "job-orders/{$unknown}/items"], ['PUT', "job-order-items/{$unknown}"], ['DELETE', "job-order-items/{$unknown}"],
        ] as [$method, $uri]) {
            $this->json($method, "/api/v1/{$uri}")->assertNotFound();
        }
    }

    /* ── change and remove ──────────────────────────────────────────────────── */

    public function test_the_work_fields_are_edited_partially(): void
    {
        $item = $this->item();
        $this->price($item, ['unit_price' => '10.00']);
        $visa = $this->category('Visa');
        $id = $this->postItem($this->jobOrderFor(null), $this->fromCatalog($item, ['qty' => 2]))->assertCreated()->json('data.id');

        $this->putItem($id, ['description' => '  New words  '])
            ->assertOk()->assertJsonPath('data.description', 'New words')->assertJsonPath('data.qty', '2.000')->assertJsonPath('data.source', 'contract');
        $this->putItem($id, ['categoryId' => $visa->id, 'source' => 'by_request'])
            ->assertOk()->assertJsonPath('data.category.name', 'Visa')->assertJsonPath('data.source', 'by_request')->assertJsonPath('data.description', 'New words');
        $this->putItem($id, ['qty' => '3.5'])
            ->assertOk()->assertJsonPath('data.qty', '3.500')->assertJsonPath('data.billing_amount', '35.00');
        $this->putItem($id, [])->assertOk()->assertJsonPath('data.qty', '3.500');
    }

    public function test_a_work_field_cannot_be_cleared_with_null(): void
    {
        $id = $this->postItem($this->jobOrderFor(null), $this->freeForm())->assertCreated()->json('data.id');

        foreach (['description', 'categoryId', 'source', 'serviceDate', 'qty'] as $key) {
            $this->putItem($id, [$key => null])->assertUnprocessable()->assertJsonValidationErrors([$key]);
        }

        $this->assertSame('Launch boat transfer', JobOrderItem::findOrFail($id)->description);
    }

    public function test_the_catalog_item_of_an_item_cannot_change(): void
    {
        $item = $this->item();
        $other = $this->item();
        $id = $this->postItem($this->jobOrderFor(null), $this->fromCatalog($item))->assertCreated()->json('data.id');

        $this->putItem($id, ['serviceItemId' => $other->id])->assertUnprocessable()->assertJsonValidationErrors(['serviceItemId']);
        $this->putItem($id, ['serviceItemId' => $item->id, 'qty' => 2])->assertOk()->assertJsonPath('data.service_item_id', $item->id);
        $this->assertSame($item->id, JobOrderItem::findOrFail($id)->service_item_id);
    }

    public function test_deleting_an_item_removes_it(): void
    {
        $jobOrder = $this->jobOrderFor(null);
        $id = $this->postItem($jobOrder, $this->freeForm())->assertCreated()->json('data.id');

        $this->deleteJson("/api/v1/job-order-items/{$id}")->assertNoContent();

        $this->assertDatabaseMissing('job_order_items', ['id' => $id]);
        $this->getJson("/api/v1/job-orders/{$jobOrder->id}/items")->assertJsonCount(0, 'data');
    }

    /* ── audit ──────────────────────────────────────────────────────────────── */

    public function test_adding_changing_and_removing_an_item_leave_audit_rows(): void
    {
        $id = $this->postItem($this->jobOrderFor(null), $this->freeForm())->assertCreated()->json('data.id');
        $this->putItem($id, ['description' => 'Changed words'])->assertOk();
        $this->deleteJson("/api/v1/job-order-items/{$id}")->assertNoContent();

        $rows = Activity::where('subject_type', JobOrderItem::class)->where('subject_id', $id)->orderBy('id')->get();

        $this->assertSame(['created', 'updated', 'deleted'], $rows->pluck('event')->all());
        $this->assertSame(['Job sheet item created', 'Job sheet item updated', 'Job sheet item deleted'], $rows->pluck('description')->all());
        $this->assertSame('data', $rows[0]->log_name);
        $this->assertSame($this->user->id, $rows[1]->causer_id);
        $this->assertSame('Changed words', $rows[1]->attribute_changes['attributes']['description']);
        $this->assertSame('Launch boat transfer', $rows[1]->attribute_changes['old']['description']);
    }
}
