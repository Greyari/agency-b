<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\ServiceItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/** What being on an invoice does to a job sheet item: the amount cannot sink below what is billed, the category and the row stay. */
final class JobSheetBillingGuardsTest extends TestCase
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

    /** An item billed in full on a draft, created through the API so the pricing rules really apply to it. */
    private function billedItem(string $kind): JobOrderItem
    {
        $id = match ($kind) {
            // billing 100.00 (typed)
            'ad_hoc' => $this->postItem($this->jo, $this->freeForm(['billingAmount' => '100.00']))->assertCreated()->json('data.id'),
            // 10 x 10.00
            'fixed' => $this->postItem($this->jo, $this->fromCatalog($this->pricedFixed(), ['qty' => 10]))->assertCreated()->json('data.id'),
            // 100.00 + 12.50%
            'cost_plus' => $this->postItem($this->jo, $this->fromCatalog($this->costPlusItem(), ['cost' => '100.00']))->assertCreated()->json('data.id'),
        };
        $item = JobOrderItem::findOrFail($id);

        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated();

        return $item;
    }

    private function pricedFixed(): ServiceItem
    {
        $service = $this->item();
        $this->price($service, ['unit_price' => '10.00']);

        return $service;
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function lowerings(): array
    {
        return [
            'an ad-hoc amount' => ['ad_hoc', ['billingAmount' => '50.00']],
            'an ad-hoc amount one cent under' => ['ad_hoc', ['billingAmount' => '99.99']],
            'an ad-hoc amount emptied' => ['ad_hoc', ['billingAmount' => null]],
            'a fixed quantity' => ['fixed', ['qty' => 5]],
            'a fixed unit price' => ['fixed', ['unitPrice' => '5.00', 'priceOverrideReason' => 'Agreed discount']],
            'a fixed unit price emptied' => ['fixed', ['unitPrice' => null, 'priceOverrideReason' => 'Withdrawn']],
            'a cost-plus cost' => ['cost_plus', ['cost' => '50.00']],
            'a cost-plus fee' => ['cost_plus', ['feePct' => '5.00', 'priceOverrideReason' => 'Agreed discount']],
            'a cost-plus cost emptied' => ['cost_plus', ['cost' => null]],
        ];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('lowerings')]
    public function test_lowering_below_what_is_billed_is_a_422_on_the_amount_whichever_field_caused_it(string $kind, array $change): void
    {
        $item = $this->billedItem($kind);
        $before = JobOrderItem::findOrFail($item->id)->getAttributes();

        $this->putItem($item->id, $change)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['billingAmount'])
            ->assertJsonMissingValidationErrors(array_keys(array_diff_key($change, ['billingAmount' => 1])));

        $this->assertEquals($before, JobOrderItem::findOrFail($item->id)->getAttributes(), 'the row is unchanged');
    }

    public function test_the_message_names_what_is_billed(): void
    {
        $item = $this->billedItem('ad_hoc');

        $this->putItem($item->id, ['billingAmount' => '50.00'])
            ->assertJsonPath('errors', fn (array $errors) => str_contains($errors['billingAmount'][0], 'billed for 100.00'));
    }

    public function test_down_to_exactly_what_is_billed_passes(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $this->postDraft($this->jo, [$this->billLine($item, '60.00')])->assertCreated();

        $this->putItem($item->id, ['billingAmount' => '60.00'])->assertOk()->assertJsonPath('data.billing_amount', '60.00');
    }

    public function test_raising_passes_the_line_stays_and_the_rest_is_unbilled(): void
    {
        $item = $this->billedItem('ad_hoc');
        $line = InvoiceLine::where('job_order_item_id', $item->id)->sole();

        $this->putItem($item->id, ['billingAmount' => '130.00'])->assertOk()->assertJsonPath('data.billing_amount', '130.00');

        $this->assertSame('100.00', $line->fresh()->amount);
        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated()->assertJsonPath('data.lines.0.amount', '30.00');
    }

    public function test_raising_by_quantity_passes_too(): void
    {
        $item = $this->billedItem('fixed');

        $this->putItem($item->id, ['qty' => 12])->assertOk()->assertJsonPath('data.billing_amount', '120.00');
    }

    public function test_the_category_of_a_billed_item_cannot_change_but_its_description_can(): void
    {
        $item = $this->billedItem('ad_hoc');
        $other = $this->category('Another category');

        $this->putItem($item->id, ['categoryId' => $other->id])->assertUnprocessable()->assertJsonValidationErrors(['categoryId']);
        $this->assertNotSame($other->id, $item->fresh()->category_id);

        // Naming the same category again is no change.
        $this->putItem($item->id, ['categoryId' => $item->category_id, 'description' => 'New words'])->assertOk()->assertJsonPath('data.description', 'New words');
    }

    public function test_a_description_or_date_edit_of_a_billed_item_passes_untouched(): void
    {
        $item = $this->billedItem('cost_plus');

        $this->putItem($item->id, ['description' => 'Reworded', 'serviceDate' => '2026-04-01'])
            ->assertOk()
            ->assertJsonPath('data.description', 'Reworded')
            ->assertJsonPath('data.service_date', '2026-04-01')
            ->assertJsonPath('data.billing_amount', '112.50');
    }

    public function test_a_billed_item_cannot_be_deleted_while_a_draft_line_points_at_it(): void
    {
        $item = $this->billedItem('ad_hoc');

        $this->deleteJson("/api/v1/job-order-items/{$item->id}")->assertUnprocessable()->assertJsonValidationErrors(['jobOrderItem']);
        $this->assertModelExists($item);
    }

    public function test_a_sent_or_void_line_blocks_the_delete_too(): void
    {
        $this->billingSetup();
        $item = $this->readyItem($this->jo, '100.00');
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item)]);

        $this->deleteJson("/api/v1/job-order-items/{$item->id}")->assertUnprocessable()->assertJsonValidationErrors(['jobOrderItem']);

        // Void and emptied: nothing is billed now, yet the void version is history and still names the item.
        $draft = $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Cancelled'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/invoices/{$draft}", ['lines' => []])->assertOk();

        $this->assertSame('void', $sent->fresh()->status);
        $this->deleteJson("/api/v1/job-order-items/{$item->id}")->assertUnprocessable()->assertJsonValidationErrors(['jobOrderItem']);
    }

    public function test_an_item_that_was_never_on_an_invoice_is_deleted_and_so_is_one_taken_off_a_draft(): void
    {
        $never = $this->readyItem($this->jo, '100.00');
        $this->deleteJson("/api/v1/job-order-items/{$never->id}")->assertNoContent();

        $taken = $this->readyItem($this->jo, '100.00');
        $id = $this->postDraft($this->jo, [$this->billLine($taken)])->json('data.id');
        $this->putJson("/api/v1/invoices/{$id}", ['lines' => []])->assertOk();
        $this->deleteJson("/api/v1/job-order-items/{$taken->id}")->assertNoContent();

        $this->assertSame(0, JobOrderItem::count());
    }

    public function test_an_item_on_no_invoice_changes_as_b5_defined(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $other = $this->category('Another category');

        $this->putItem($item->id, ['billingAmount' => '10.00', 'categoryId' => $other->id])->assertOk()->assertJsonPath('data.billing_amount', '10.00')->assertJsonPath('data.category_id', $other->id);
        $this->putItem($item->id, ['billingAmount' => null])->assertOk()->assertJsonPath('data.billing_amount', null);
        $this->assertSame(0, Invoice::count());
    }

    public function test_an_item_only_on_a_void_version_changes_freely(): void
    {
        $this->billingSetup();
        $item = $this->readyItem($this->jo, '100.00');
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item)]);
        $draft = $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Cancelled'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/invoices/{$draft}", ['lines' => []])->assertOk();

        $this->putItem($item->id, ['billingAmount' => '10.00'])->assertOk()->assertJsonPath('data.billing_amount', '10.00');
    }
}
