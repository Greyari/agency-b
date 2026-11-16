<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\JobOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsJobSheet;
use Tests\TestCase;

/** What a job sheet changes elsewhere: the currency lock, deleting a job order, the catalog and category guards, the old PR route. */
final class JobSheetGuardsTest extends TestCase
{
    use BuildsJobSheet;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Admin');
    }

    /* ── D10: the currency ─────────────────────────────────────────────────── */

    public function test_the_currency_of_a_job_order_with_items_cannot_change(): void
    {
        $jobOrder = $this->jobOrderFor(null, 'USD');
        $this->itemRow($jobOrder);

        $this->putJson("/api/v1/job-orders/{$jobOrder->id}", ['currency' => 'SGD'])
            ->assertUnprocessable()->assertJsonValidationErrors(['currency']);
        $this->assertSame('USD', $jobOrder->fresh()->currency);

        // Naming the same currency again is no change.
        $this->putJson("/api/v1/job-orders/{$jobOrder->id}", ['currency' => 'USD', 'location' => 'Batam'])->assertOk();
    }

    public function test_the_currency_of_a_job_order_without_items_or_invoices_still_changes(): void
    {
        $jobOrder = $this->jobOrderFor(null, 'USD');

        $this->putJson("/api/v1/job-orders/{$jobOrder->id}", ['currency' => 'SGD'])->assertOk()->assertJsonPath('data.currency', 'SGD');
    }

    public function test_the_currency_is_free_again_once_the_last_item_is_gone(): void
    {
        $jobOrder = $this->jobOrderFor(null, 'USD');
        $row = $this->itemRow($jobOrder);
        $this->deleteJson("/api/v1/job-order-items/{$row->id}")->assertNoContent();

        $this->putJson("/api/v1/job-orders/{$jobOrder->id}", ['currency' => 'IDR'])->assertOk();
    }

    /** @return array<string, array{0: string}> */
    public static function invoiceStatuses(): array
    {
        return ['draft' => ['draft'], 'sent' => ['sent'], 'paid' => ['paid'], 'void' => ['void']];
    }

    #[DataProvider('invoiceStatuses')]
    public function test_any_invoice_locks_the_currency_even_an_empty_draft_or_a_void_version(string $status): void
    {
        $jobOrder = $this->jobOrderFor(null, 'USD');
        $invoice = Invoice::create(['job_order_id' => $jobOrder->id, 'type' => 'pre_departure', 'status' => $status, 'currency' => 'USD']);

        $this->assertTrue($jobOrder->currencyLocked());
        $this->putJson("/api/v1/job-orders/{$jobOrder->id}", ['currency' => 'SGD'])->assertUnprocessable()->assertJsonValidationErrors(['currency']);

        $this->assertSame('USD', $jobOrder->fresh()->currency);
        $this->assertSame('USD', $invoice->fresh()->currency);
    }

    public function test_currency_locked_is_the_union_of_invoices_and_items(): void
    {
        $withItem = $this->jobOrderFor(null);
        $this->assertFalse($withItem->currencyLocked());
        $this->itemRow($withItem);
        $this->assertTrue($withItem->currencyLocked());

        $withInvoice = $this->jobOrderFor(null);
        Invoice::create(['job_order_id' => $withInvoice->id, 'type' => 'additional', 'status' => 'draft', 'currency' => 'USD']);
        $this->assertTrue($withInvoice->currencyLocked());
    }

    public function test_the_currency_is_free_again_once_the_only_draft_is_gone(): void
    {
        $jobOrder = $this->jobOrderFor(null, 'USD');
        $draft = Invoice::create(['job_order_id' => $jobOrder->id, 'type' => 'additional', 'status' => 'draft', 'currency' => 'USD']);
        $this->deleteJson("/api/v1/invoices/{$draft->id}")->assertNoContent();

        $this->putJson("/api/v1/job-orders/{$jobOrder->id}", ['currency' => 'SGD'])->assertOk();
    }

    /* ── D10 / D13: the board row and the detail ───────────────────────────── */

    public function test_a_board_row_counts_its_items(): void
    {
        $withItems = $this->jobOrderFor(null);
        $this->itemRow($withItems);
        $this->itemRow($withItems);
        $without = $this->jobOrderFor(null);

        $rows = collect($this->getJson('/api/v1/job-orders?status=ongoing')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(2, $rows[$withItems->id]['items_count']);
        $this->assertSame(0, $rows[$without->id]['items_count']);
    }

    public function test_the_detail_has_the_shape_of_a_board_row(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme Shipping'));
        $this->itemRow($jobOrder);
        $jobOrder->followUps()->create(['follow_up_date' => '2026-03-01', 'note' => 'Called']);

        $row = $this->getJson('/api/v1/job-orders?status=ongoing')->assertOk()->json('data.0');
        $detail = $this->getJson("/api/v1/job-orders/{$jobOrder->id}")->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(array_keys($row), array_keys($detail));
        $this->assertSame($jobOrder->id, $detail['id']);
        $this->assertSame($jobOrder->jo_number, $detail['jo_number']);
        $this->assertSame(1, $detail['items_count']);
        $this->assertSame('Called', $detail['follow_ups'][0]['note']);
        $this->assertArrayHasKey('vessel', $detail);
        $this->assertArrayHasKey('marketing_pic', $detail);
    }

    public function test_the_detail_of_a_deleted_job_order_is_a_404(): void
    {
        $jobOrder = $this->jobOrderFor(null);
        $jobOrder->delete();

        $this->getJson("/api/v1/job-orders/{$jobOrder->id}")->assertNotFound();
    }

    public function test_pic_options_is_not_read_as_a_job_order_id(): void
    {
        $this->getJson('/api/v1/job-orders/pic-options')->assertOk()->assertJsonStructure(['data']);
    }

    public function test_a_follow_up_answer_and_the_update_answer_carry_the_item_count_too(): void
    {
        $jobOrder = $this->jobOrderFor(null);
        $this->itemRow($jobOrder);

        $this->postJson("/api/v1/job-orders/{$jobOrder->id}/follow-ups", ['date' => '2026-03-01', 'note' => 'Called'])
            ->assertCreated()->assertJsonPath('data.items_count', 1);
        $this->putJson("/api/v1/job-orders/{$jobOrder->id}", ['location' => 'Batam'])
            ->assertOk()->assertJsonPath('data.items_count', 1);
    }

    /* ── D11: deleting a job order ─────────────────────────────────────────── */

    public function test_a_job_order_with_items_cannot_be_deleted(): void
    {
        $jobOrder = $this->jobOrderFor(null);
        $row = $this->itemRow($jobOrder);

        $this->deleteJson("/api/v1/job-orders/{$jobOrder->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This job order has job sheet items; it cannot be deleted.');
        $this->assertNotSoftDeleted($jobOrder);

        $this->deleteJson("/api/v1/job-order-items/{$row->id}")->assertNoContent();
        $this->deleteJson("/api/v1/job-orders/{$jobOrder->id}")->assertNoContent();
        $this->assertSoftDeleted($jobOrder);
    }

    /* ── E: the catalog and the categories ─────────────────────────────────── */

    public function test_a_catalog_item_used_on_a_job_sheet_cannot_be_deleted(): void
    {
        $item = $this->item();
        $this->itemRow($this->jobOrderFor(null), ['service_item_id' => $item->id]);

        $this->deleteJson("/api/v1/service-items/{$item->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This item is used on a job sheet; deactivate it instead.');
        $this->assertModelExists($item);

        // Deactivating is the way out, and an unused item still goes.
        $this->putJson("/api/v1/service-items/{$item->id}", ['isActive' => false])->assertOk();
        $unused = $this->item();
        $this->deleteJson("/api/v1/service-items/{$unused->id}")->assertNoContent();
    }

    public function test_the_pricing_type_of_a_catalog_item_used_on_a_job_sheet_cannot_change(): void
    {
        $item = $this->item(['pricing_type' => 'ad_hoc']);
        $this->itemRow($this->jobOrderFor(null), ['service_item_id' => $item->id]);

        $this->putJson("/api/v1/service-items/{$item->id}", ['pricingType' => 'fixed_unit'])
            ->assertUnprocessable()->assertJsonValidationErrors(['pricingType']);
        $this->assertSame('ad_hoc', $item->fresh()->pricing_type->value);

        // Everything else about it still changes, and the same type is no change.
        $this->putJson("/api/v1/service-items/{$item->id}", ['name' => 'Renamed', 'pricingType' => 'ad_hoc'])->assertOk()->assertJsonPath('data.name', 'Renamed');
    }

    public function test_the_pricing_type_of_an_unused_item_still_changes(): void
    {
        $item = $this->item(['pricing_type' => 'ad_hoc']);

        $this->putJson("/api/v1/service-items/{$item->id}", ['pricingType' => 'fixed_unit'])->assertOk();
    }

    public function test_a_category_used_by_a_job_sheet_item_cannot_be_deleted(): void
    {
        $category = $this->category('Hotel');
        $this->itemRow($this->jobOrderFor(null), ['category_id' => $category->id]);

        $this->deleteJson("/api/v1/invoice-line-categories/{$category->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This category is used by job sheet items; it cannot be deleted.');
        $this->assertModelExists($category);

        $unused = $this->category('Unused');
        $this->deleteJson("/api/v1/invoice-line-categories/{$unused->id}")->assertNoContent();
    }

    /* ── K-08: the master draft and the PR request are gone ────────────────── */

    public function test_the_pr_request_route_is_gone(): void
    {
        $jobOrder = $this->jobOrderFor(null);

        $this->postJson("/api/v1/job-orders/{$jobOrder->id}/requests", ['description' => 'Visa'])->assertNotFound();
    }

    public function test_a_new_job_order_has_no_invoice(): void
    {
        $id = $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV NO DRAFT'])->assertCreated()->json('data.id');

        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, JobOrder::findOrFail($id)->invoices()->count());
        $this->getJson('/api/v1/job-orders?status=enquiry')->assertOk()
            ->assertJsonPath('data.0.invoices_count', 0)
            ->assertJsonPath('data.0.billing_status', 'not_billed')
            ->assertJsonMissingPath('data.0.invoices');
    }

    public function test_the_removed_draft_helpers_are_gone(): void
    {
        $this->assertFalse(method_exists(JobOrder::class, 'openDraft'));
        $this->assertFalse(method_exists(JobOrder::class, 'requestDraft'));
    }
}
