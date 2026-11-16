<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\JobOrder;
use App\Services\InvoiceBilling;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/** Spec §5.2: every portion of an item is billed once. Draft, sent and paid lines count; a void one does not. */
final class InvoiceOverBillingTest extends TestCase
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

    public function test_a_whole_item_on_one_invoice_cannot_go_on_another(): void
    {
        $item = $this->readyItem($this->jo, '100.00');

        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated();

        $this->postDraft($this->jo, [$this->billLine($item)])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.amount']);
        $this->postDraft($this->jo, [$this->billLine($item, '0.01')])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.amount']);
        $this->assertSame(1, Invoice::count());
    }

    public function test_terms_split_an_item_until_nothing_is_left(): void
    {
        $item = $this->readyItem($this->jo, '100.00');

        foreach (['30.00', '30.00', '40.00'] as $term) {
            $this->postDraft($this->jo, [$this->billLine($item, $term)])->assertCreated()->assertJsonPath('data.lines.0.amount', $term);
        }

        $this->postDraft($this->jo, [$this->billLine($item, '0.01')])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.amount']);
        $this->assertSame('100.00', Money::format(app(InvoiceBilling::class)->billedByItem([$item->id])[$item->id]));
    }

    /** D11: 50% + 50% of 100.01 must bill 50.01 + 50.00, not fail on the second term by one cent. */
    public function test_half_and_half_of_an_odd_amount_bills_all_of_it_exactly(): void
    {
        $item = $this->readyItem($this->jo, '100.01');
        $half = ['jobOrderItemId' => $item->id, 'percent' => '50'];

        $this->postDraft($this->jo, [$half])->assertCreated()->assertJsonPath('data.lines.0.amount', '50.01');
        $this->postDraft($this->jo, [$half])->assertCreated()->assertJsonPath('data.lines.0.amount', '50.00');

        $this->assertSame('100.01', Money::format(app(InvoiceBilling::class)->billedByItem([$item->id])[$item->id]));
    }

    public function test_rounding_is_half_up_on_the_nominal(): void
    {
        $item = $this->readyItem($this->jo, '10.05');

        $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '50']])
            ->assertCreated()->assertJsonPath('data.lines.0.amount', '5.03');
    }

    public function test_a_third_three_times_leaves_a_cent_to_bill(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $third = ['jobOrderItemId' => $item->id, 'percent' => '33.33'];

        for ($i = 0; $i < 3; $i++) {
            $this->postDraft($this->jo, [$third])->assertCreated()->assertJsonPath('data.lines.0.amount', '33.33');
        }

        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated()->assertJsonPath('data.lines.0.amount', '0.01');
        $this->postDraft($this->jo, [$this->billLine($item)])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.amount']);
    }

    public function test_a_typed_amount_has_no_tolerance(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $this->postDraft($this->jo, [$this->billLine($item, '60.00')])->assertCreated();

        $this->postDraft($this->jo, [$this->billLine($item, '40.01')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.amount'])
            ->assertJsonPath('errors', fn (array $errors) => $errors['lines.0.amount'][0] === 'Only 40.00 is left to bill on this item.');
    }

    public function test_a_percent_more_than_a_cent_over_is_refused(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $this->postDraft($this->jo, [$this->billLine($item, '60.00')])->assertCreated();

        // Two cents over, then many: neither is the term's own rounding.
        $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '40.02']])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.percent']);
        $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '41']])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.percent']);

        // Exactly one cent over takes what is left.
        $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '40.01']])->assertCreated()->assertJsonPath('data.lines.0.amount', '40.00');
    }

    public function test_a_percent_on_a_fully_billed_item_is_refused_even_within_a_cent(): void
    {
        $item = $this->readyItem($this->jo, '0.50');
        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated();

        // 2% of 0.50 is 0.01, one cent over what is left (zero): "something remains" is what the tolerance asks for.
        $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '2']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.percent'])
            ->assertJsonPath('errors', fn (array $errors) => $errors['lines.0.percent'][0] === 'Only 0.00 is left to bill on this item.');
    }

    public function test_a_percent_that_rounds_to_nothing_is_refused(): void
    {
        $item = $this->readyItem($this->jo, '0.10');

        $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '1']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.percent']);
    }

    public function test_a_draft_counts_and_a_void_version_does_not(): void
    {
        $this->billingSetup();
        $item = $this->readyItem($this->jo, '100.00');
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item)]);

        // Sent: billed.
        $this->postDraft($this->jo, [$this->billLine($item)])->assertUnprocessable();

        // Revised: the old version is void, but the new draft bills the same portion.
        $draftId = $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Client asked'])->assertCreated()->json('data.id');
        $this->postDraft($this->jo, [$this->billLine($item)])->assertUnprocessable();

        // Emptied: only the void version still holds a line, and it does not count.
        $this->putJson("/api/v1/invoices/{$draftId}", ['lines' => []])->assertOk();
        $this->assertSame('0.00', Money::format(app(InvoiceBilling::class)->billedByItem([$item->id])[$item->id]));

        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated()->assertJsonPath('data.lines.0.amount', '100.00');
    }

    public function test_a_paid_invoice_counts(): void
    {
        $this->billingSetup();
        $item = $this->readyItem($this->jo, '100.00');
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item)]);
        $this->postJson("/api/v1/invoices/{$sent->id}/mark-paid")->assertOk();

        $this->postDraft($this->jo, [$this->billLine($item)])->assertUnprocessable();
    }

    public function test_an_edit_does_not_count_its_own_line(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $id = $this->postDraft($this->jo, [$this->billLine($item, '60.00')])->json('data.id');
        $this->postDraft($this->jo, [$this->billLine($item, '30.00')])->assertCreated();

        // 70.00 is what is left without its own 60.00 line.
        $this->putJson("/api/v1/invoices/{$id}", ['lines' => [$this->billLine($item)]])->assertOk()->assertJsonPath('data.lines.0.amount', '70.00');
        $this->putJson("/api/v1/invoices/{$id}", ['lines' => [$this->billLine($item, '70.01')]])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.amount']);
    }

    public function test_a_discount_line_changes_nothing_in_billed(): void
    {
        $item = $this->readyItem($this->jo, '100.00');

        $this->postDraft($this->jo, [$this->billLine($item, '60.00'), ['description' => 'Goodwill', 'amount' => '-10.00']])
            ->assertCreated()->assertJsonPath('data.total', '50.00');

        $this->assertSame('60.00', Money::format(app(InvoiceBilling::class)->billedByItem([$item->id])[$item->id]));
        $this->postDraft($this->jo, [$this->billLine($item, '40.01')])->assertUnprocessable();
        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated()->assertJsonPath('data.lines.0.amount', '40.00');
    }

    public function test_a_raised_billing_amount_leaves_lines_alone_and_the_difference_is_unbilled(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $id = $this->postDraft($this->jo, [$this->billLine($item)])->json('data.id');

        $this->putItem($item->id, ['billingAmount' => '150.00'])->assertOk();

        $this->getJson("/api/v1/invoices/{$id}")->assertOk()->assertJsonPath('data.lines.0.amount', '100.00');
        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated()->assertJsonPath('data.lines.0.amount', '50.00');
    }

    /* ── the job order's billing status ────────────────────────────────────── */

    public function test_the_billing_status_of_a_job_order(): void
    {
        $this->billingSetup();
        $billing = app(InvoiceBilling::class);
        $status = fn () => $billing->statusesFor([$this->jo->id])[$this->jo->id];

        $this->assertSame('not_billed', $status(), 'no items');

        $a = $this->readyItem($this->jo, '100.00');
        $this->assertSame('not_billed', $status(), 'nothing billed');

        $first = $this->postDraft($this->jo, [$this->billLine($a, '40.00')])->json('data.id');
        $this->assertSame('partial', $status(), 'a portion, on a draft');

        $this->putJson("/api/v1/invoices/{$first}", ['lines' => [$this->billLine($a)]])->assertOk();
        $this->assertSame('full', $status(), 'all of it, though only on a draft (spec §5.2)');

        $awaiting = $this->itemRow($this->jo);
        $this->assertSame('partial', $status(), 'an item with no amount yet is not billed');
        $this->deleteJson("/api/v1/job-order-items/{$awaiting->id}")->assertNoContent();

        $this->postJson("/api/v1/invoices/{$first}/issue")->assertOk();
        $this->assertSame('full', $status(), 'sent, not paid');

        $this->postJson("/api/v1/invoices/{$first}/mark-paid")->assertOk();
        $this->assertSame('paid', $status(), 'every active invoice is paid');

        $empty = $this->postDraft($this->jo, [])->json('data.id');
        $this->assertSame('full', $status(), 'an open draft keeps it from reading paid');
        $this->deleteJson("/api/v1/invoices/{$empty}")->assertNoContent();
        $this->assertSame('paid', $status());
    }

    public function test_only_items_worth_nothing_stay_not_billed_and_a_discount_is_not_billing(): void
    {
        $billing = app(InvoiceBilling::class);
        $this->readyItem($this->jo, '0.00');
        $this->assertSame('not_billed', $billing->statusesFor([$this->jo->id])[$this->jo->id]);

        $this->postDraft($this->jo, [['description' => 'Goodwill', 'amount' => '-1.00']])->assertCreated();
        $this->assertSame('not_billed', $billing->statusesFor([$this->jo->id])[$this->jo->id]);
    }

    public function test_statuses_cover_every_id_asked_for(): void
    {
        $other = $this->jobOrderFor(null);
        $item = $this->readyItem($other, '10.00');
        $this->postDraft($other, [$this->billLine($item)])->assertCreated();

        $this->assertSame(
            [$this->jo->id => 'not_billed', $other->id => 'full'],
            app(InvoiceBilling::class)->statusesFor([$this->jo->id, $other->id]),
        );
    }

    /* ── on the job order's answers ────────────────────────────────────────── */

    public function test_the_board_and_the_answers_carry_the_billing_status_and_counts(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $this->postDraft($this->jo, [$this->billLine($item, '40.00')])->assertCreated();

        $row = $this->getJson('/api/v1/job-orders?status=ongoing')->assertOk()->json('data.0');
        $this->assertSame('partial', $row['billing_status']);
        $this->assertSame(1, $row['invoices_count']);
        $this->assertSame(1, $row['items_count']);
        $this->assertArrayNotHasKey('invoices', $row);

        $this->getJson("/api/v1/job-orders/{$this->jo->id}")->assertOk()->assertJsonPath('data.billing_status', 'partial')->assertJsonPath('data.invoices_count', 1);
        $this->putJson("/api/v1/job-orders/{$this->jo->id}", ['location' => 'Batam'])->assertOk()->assertJsonPath('data.billing_status', 'partial')->assertJsonPath('data.invoices_count', 1);
        $this->postJson("/api/v1/job-orders/{$this->jo->id}/follow-ups", ['date' => '2026-03-01', 'note' => 'Called'])->assertCreated()->assertJsonPath('data.billing_status', 'partial');

        $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV NEW'])->assertCreated()
            ->assertJsonPath('data.billing_status', 'not_billed')->assertJsonPath('data.invoices_count', 0)->assertJsonPath('data.items_count', 0);
    }

    public function test_compact_rows_carry_none_of_the_three(): void
    {
        $row = $this->getJson('/api/v1/job-orders?compact=1')->assertOk()->json('data.0');

        foreach (['billing_status', 'invoices_count', 'items_count'] as $key) {
            $this->assertArrayNotHasKey($key, $row);
        }
    }
}
