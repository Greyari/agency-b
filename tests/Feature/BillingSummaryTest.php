<?php

namespace Tests\Feature;

use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsReportData;
use Tests\TestCase;

/**
 * GET job-orders/{id}/billing-summary: one answer for the job order card and the invoice builder. Per item, "billed" follows
 * the over-billing rule (draft, sent, paid); per category, "revenue" follows the report rule (sent, paid). They differ on purpose.
 */
final class BillingSummaryTest extends TestCase
{
    use BuildsReportData;
    use RefreshDatabase;

    private JobOrder $jo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Admin');
        $this->billingSetup();
        $this->jo = $this->jobOrderFor($this->client('Acme'));
    }

    /** @return array<string, mixed> */
    private function summary(?JobOrder $jobOrder = null): array
    {
        return $this->getJson('/api/v1/job-orders/'.($jobOrder ?? $this->jo)->id.'/billing-summary')->assertOk()->json('data');
    }

    private function billingStatus(?JobOrder $jobOrder = null): string
    {
        return $this->summary($jobOrder)['billing_status'];
    }

    private function ready(string $amount = '100.00'): JobOrderItem
    {
        return $this->readyItem($this->jo, $amount);
    }

    private function markPaid(string $invoiceId): void
    {
        $this->postJson("/api/v1/invoices/{$invoiceId}/mark-paid")->assertOk();
    }

    /* ── the exact shape ───────────────────────────────────────────────────── */

    /** The fixture of the shape tests: 600 of a 1000 item billed on a sent invoice with a 10 discount, one item waiting for a price. */
    private function shapeFixture(): array
    {
        $fee = $this->costedItem($this->jo, '1000.00', '300.00', 'Agency Fee', ['description' => 'Agency fee', 'service_date' => '2026-03-10', 'unit_price' => '1000.00']);
        $pending = $this->itemRow($this->jo, ['category_id' => $this->category('Agency Fee')->id, 'description' => 'Pending price', 'service_date' => '2026-03-11']);
        $invoice = $this->sentInvoice($this->jo, [$this->billLine($fee, '600.00'), ['description' => 'Goodwill', 'amount' => '-10.00']], ['invoiceDate' => '2026-11-03']);

        return [$fee, $pending, $invoice];
    }

    public function test_the_answer_has_exactly_this_shape_for_a_role_that_sees_costs(): void
    {
        [$fee, $pending, $invoice] = $this->shapeFixture();
        $category = $this->category('Agency Fee');

        $this->assertSame([
            'job_order_id' => $this->jo->id,
            'currency' => 'USD',
            'billing_status' => 'partial',
            'awaiting_count' => 1,
            'totals' => [
                'billing' => '1000.00', 'billed' => '600.00', 'unbilled' => '400.00', 'discounts' => '-10.00',
                'revenue' => '590.00', 'paid' => '0.00', 'cost' => '300.00', 'profit' => '290.00',
            ],
            'categories' => [
                ['category_id' => $category->id, 'name' => 'Agency Fee', 'is_discount' => false, 'billing' => '1000.00', 'revenue' => '600.00', 'unbilled' => '400.00', 'cost' => '300.00', 'profit' => '300.00'],
                ['category_id' => null, 'name' => 'Discount', 'is_discount' => true, 'billing' => '0.00', 'revenue' => '-10.00', 'unbilled' => '0.00', 'cost' => '0.00', 'profit' => '-10.00'],
            ],
            'items' => [
                [
                    'id' => $fee->id, 'description' => 'Agency fee', 'category' => ['id' => $category->id, 'name' => 'Agency Fee'],
                    'qty' => '1.000', 'unit_price' => '1000.00', 'billing_amount' => '1000.00', 'billed' => '600.00', 'unbilled' => '400.00', 'pricing_status' => 'ready',
                ],
                [
                    'id' => $pending->id, 'description' => 'Pending price', 'category' => ['id' => $category->id, 'name' => 'Agency Fee'],
                    'qty' => '1.000', 'unit_price' => null, 'billing_amount' => null, 'billed' => '0.00', 'unbilled' => '0.00', 'pricing_status' => 'awaiting_price',
                ],
            ],
            'invoices' => [
                ['id' => $invoice->id, 'display_number' => '0001/AST.INV/XI/2026', 'type' => 'pre_departure', 'status' => 'sent', 'revision' => 0, 'invoice_date' => '2026-11-03', 'total' => '590.00'],
            ],
        ], $this->summary());
    }

    public function test_every_figure_is_a_two_decimal_string_even_when_nothing_is_billed(): void
    {
        $answer = $this->summary();

        $this->assertSame(['billing' => '0.00', 'billed' => '0.00', 'unbilled' => '0.00', 'discounts' => '0.00', 'revenue' => '0.00', 'paid' => '0.00', 'cost' => '0.00', 'profit' => '0.00'], $answer['totals']);
        $this->assertSame([], $answer['categories']);
        $this->assertSame([], $answer['items']);
        $this->assertSame([], $answer['invoices']);
        $this->assertSame(0, $answer['awaiting_count']);
    }

    public function test_the_paid_total_counts_only_paid_invoices(): void
    {
        $item = $this->ready('300.00');
        $other = $this->ready('50.00');
        $this->markPaid($this->sentInvoice($this->jo, [$this->billLine($item)])->id);
        $this->sentInvoice($this->jo, [$this->billLine($other)]);

        $totals = $this->summary()['totals'];

        $this->assertSame(['350.00', '300.00'], [$totals['revenue'], $totals['paid']]);
    }

    public function test_categories_are_by_name_and_the_discount_group_comes_last(): void
    {
        $zeta = $this->costedItem($this->jo, '10.00', null, 'Zeta Dues');
        $alpha = $this->costedItem($this->jo, '20.00', null, 'Alpha Dues');
        $this->sentInvoice($this->jo, [$this->billLine($zeta), $this->billLine($alpha), ['description' => 'Goodwill', 'amount' => '-1.00']]);

        $this->assertSame(['Alpha Dues', 'Zeta Dues', 'Discount'], array_column($this->summary()['categories'], 'name'));
    }

    public function test_items_are_by_service_date_then_creation(): void
    {
        $late = $this->costedItem($this->jo, '1.00', null, 'Agency Fee', ['description' => 'Late', 'service_date' => '2026-05-01']);
        $early = $this->costedItem($this->jo, '1.00', null, 'Agency Fee', ['description' => 'Early', 'service_date' => '2026-03-01']);

        $this->assertSame([$early->id, $late->id], array_column($this->summary()['items'], 'id'));
    }

    public function test_the_invoices_list_every_version_including_a_void_one_oldest_first(): void
    {
        $item = $this->ready('100.00');
        $first = $this->sentInvoice($this->jo, [$this->billLine($item)], ['invoiceDate' => '2026-11-03']);
        $this->travel(5)->seconds();
        $draft = $this->postJson("/api/v1/invoices/{$first->id}/revise", ['reason' => 'Typo'])->assertCreated()->json('data.id');

        $invoices = $this->summary()['invoices'];

        $this->assertSame([$first->id, $draft], array_column($invoices, 'id'));
        $this->assertSame(['void', 'draft'], array_column($invoices, 'status'));
        $this->assertSame(['0001/AST.INV/XI/2026', '0001/AST.INV/XI/2026-R1'], array_column($invoices, 'display_number'));
        $this->assertSame([0, 1], array_column($invoices, 'revision'));
        $this->assertSame(['100.00', '100.00'], array_column($invoices, 'total'));
    }

    public function test_an_invoice_without_lines_totals_zero(): void
    {
        $this->postDraft($this->jo, [])->assertCreated();

        $this->assertSame('0.00', $this->summary()['invoices'][0]['total']);
    }

    /* ── the billing status ────────────────────────────────────────────────── */

    public function test_no_items_is_not_billed(): void
    {
        $this->assertSame('not_billed', $this->billingStatus());
    }

    public function test_an_item_with_no_invoice_is_not_billed(): void
    {
        $this->ready();

        $this->assertSame('not_billed', $this->billingStatus());
    }

    public function test_part_of_an_item_billed_is_partial(): void
    {
        $item = $this->ready('100.00');
        $this->sentInvoice($this->jo, [$this->billLine($item, '40.00')]);

        $this->assertSame('partial', $this->billingStatus());
    }

    public function test_everything_on_a_draft_is_full(): void
    {
        $this->postDraft($this->jo, [$this->billLine($this->ready())])->assertCreated();

        $this->assertSame('full', $this->billingStatus());
    }

    public function test_everything_on_a_sent_invoice_is_full(): void
    {
        $this->sentInvoice($this->jo, [$this->billLine($this->ready())]);

        $this->assertSame('full', $this->billingStatus());
    }

    public function test_everything_on_a_paid_invoice_is_paid(): void
    {
        $this->markPaid($this->sentInvoice($this->jo, [$this->billLine($this->ready())])->id);

        $this->assertSame('paid', $this->billingStatus());
    }

    public function test_one_paid_and_one_sent_invoice_is_full(): void
    {
        $this->markPaid($this->sentInvoice($this->jo, [$this->billLine($this->ready())])->id);
        $this->sentInvoice($this->jo, [$this->billLine($this->ready())]);

        $this->assertSame('full', $this->billingStatus());
    }

    public function test_a_revision_with_a_lowered_portion_is_partial(): void
    {
        $item = $this->ready('100.00');
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item)]);
        $this->assertSame('full', $this->billingStatus());

        $draft = $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Lower'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/invoices/{$draft}", ['lines' => [$this->billLine($item, '60.00')]])->assertOk();

        $answer = $this->summary();
        $this->assertSame('partial', $answer['billing_status']);
        $this->assertSame(['60.00', '40.00'], [$answer['items'][0]['billed'], $answer['items'][0]['unbilled']]);
    }

    public function test_a_job_order_whose_only_invoice_is_void_is_not_billed(): void
    {
        $item = $this->ready('100.00');
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item)]);
        $draft = $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Cancel'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/invoices/{$draft}", ['lines' => []])->assertOk();

        $answer = $this->summary();

        $this->assertSame('not_billed', $answer['billing_status']);
        $this->assertSame(['0.00', '100.00'], [$answer['items'][0]['billed'], $answer['items'][0]['unbilled']]);
        $this->assertSame('0.00', $answer['totals']['revenue'], 'a void version is no revenue');
    }

    public function test_an_item_awaiting_a_price_has_no_amount_and_leaves_the_job_order_partial(): void
    {
        $this->sentInvoice($this->jo, [$this->billLine($this->ready('100.00'))]);
        $waiting = $this->itemRow($this->jo, ['description' => 'Waiting']);

        $answer = $this->summary();
        $row = collect($answer['items'])->firstWhere('id', $waiting->id);

        $this->assertSame('partial', $answer['billing_status']);
        $this->assertSame(1, $answer['awaiting_count']);
        $this->assertNull($row['billing_amount']);
        $this->assertSame('0.00', $row['unbilled']);
        $this->assertSame('100.00', $answer['totals']['billing']);
        $this->assertSame('0.00', $answer['totals']['unbilled']);
    }

    public function test_status_is_scoped_to_its_own_job_order(): void
    {
        $this->sentInvoice($this->jo, [$this->billLine($this->ready())]);
        $other = $this->jobOrderFor(null);
        $this->readyItem($other, '100.00');

        $this->assertSame('full', $this->billingStatus());
        $this->assertSame('not_billed', $this->billingStatus($other));
        $this->assertSame([], $this->summary($other)['invoices']);
    }

    /* ── billed against revenue ────────────────────────────────────────────── */

    public function test_item_billed_counts_a_draft_but_category_revenue_counts_only_what_went_out(): void
    {
        $item = $this->ready('100.00');
        $draft = $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated()->json('data.id');

        $answer = $this->summary();
        $this->assertSame('100.00', $answer['items'][0]['billed']);
        $this->assertSame('100.00', $answer['totals']['billed']);
        $this->assertSame('0.00', $answer['categories'][0]['revenue']);
        $this->assertSame('0.00', $answer['totals']['revenue']);

        $this->postJson("/api/v1/invoices/{$draft}/issue")->assertOk();

        $answer = $this->summary();
        $this->assertSame('100.00', $answer['categories'][0]['revenue']);
        $this->assertSame('100.00', $answer['totals']['revenue']);
    }

    public function test_the_discount_group_appears_only_when_a_discount_is_on_a_sent_or_paid_invoice(): void
    {
        $item = $this->ready('100.00');
        $draft = $this->postDraft($this->jo, [$this->billLine($item), ['description' => 'Goodwill', 'amount' => '-10.00']])->assertCreated()->json('data.id');

        $answer = $this->summary();
        $this->assertSame(['Agency Services'], array_column($answer['categories'], 'name'));
        $this->assertSame('0.00', $answer['totals']['discounts']);

        $this->postJson("/api/v1/invoices/{$draft}/issue")->assertOk();

        $answer = $this->summary();
        $this->assertSame(['Agency Services', 'Discount'], array_column($answer['categories'], 'name'));
        $this->assertSame('-10.00', $answer['totals']['discounts']);
        $this->assertSame('90.00', $answer['totals']['revenue']);
    }

    /* ── cost visibility ───────────────────────────────────────────────────── */

    /** @return array<string, array{0: string}> */
    public static function costBlindRoles(): array
    {
        return ['Ops' => ['Ops'], 'PR' => ['PR']];
    }

    public function test_finance_and_admin_see_cost_and_profit(): void
    {
        $this->shapeFixture();

        foreach (['Finance', 'Admin'] as $role) {
            Passport::actingAs(User::factory()->create(['role' => $role]));
            $answer = $this->summary();

            $this->assertSame(['300.00', '290.00'], [$answer['totals']['cost'], $answer['totals']['profit']], $role);
            $this->assertSame(['300.00', '300.00'], [$answer['categories'][0]['cost'], $answer['categories'][0]['profit']], $role);
        }
    }

    #[DataProvider('costBlindRoles')]
    public function test_ops_and_pr_get_no_cost_and_no_profit_anywhere(string $role): void
    {
        $this->shapeFixture();
        Passport::actingAs(User::factory()->create(['role' => $role]));

        $response = $this->getJson("/api/v1/job-orders/{$this->jo->id}/billing-summary")->assertOk();

        foreach (['data.totals.cost', 'data.totals.profit', 'data.categories.0.cost', 'data.categories.0.profit', 'data.categories.1.cost', 'data.categories.1.profit'] as $path) {
            $response->assertJsonMissingPath($path);
        }

        $response->assertJsonPath('data.totals.revenue', '590.00');
        $response->assertJsonPath('data.categories.0.revenue', '600.00');
        $this->assertStringNotContainsString('"cost"', $response->getContent());
        $this->assertStringNotContainsString('"profit"', $response->getContent());
    }

    public function test_no_role_gets_an_item_cost_or_a_fee_percentage(): void
    {
        $this->shapeFixture();

        foreach (['Admin', 'Finance', 'Ops', 'PR'] as $role) {
            Passport::actingAs(User::factory()->create(['role' => $role]));
            $item = $this->getJson("/api/v1/job-orders/{$this->jo->id}/billing-summary")->assertOk()->json('data.items.0');

            $this->assertArrayNotHasKey('cost', $item, $role);
            $this->assertArrayNotHasKey('fee_pct', $item, $role);
        }
    }

    public function test_a_regrant_of_costs_view_shows_ops_the_cost(): void
    {
        $this->shapeFixture();
        Passport::actingAs(User::factory()->create(['role' => 'Ops']));
        $this->getJson("/api/v1/job-orders/{$this->jo->id}/billing-summary")->assertJsonMissingPath('data.totals.cost');

        $this->grant('Ops', 'costs.view');

        $this->getJson("/api/v1/job-orders/{$this->jo->id}/billing-summary")->assertOk()
            ->assertJsonPath('data.totals.cost', '300.00')
            ->assertJsonPath('data.totals.profit', '290.00');
    }

    /* ── access ────────────────────────────────────────────────────────────── */

    public function test_every_signed_in_role_may_read_it(): void
    {
        foreach (['Admin', 'Ops', 'Finance', 'PR'] as $role) {
            Passport::actingAs(User::factory()->create(['role' => $role]));

            $this->getJson("/api/v1/job-orders/{$this->jo->id}/billing-summary")->assertOk();
        }
    }

    public function test_a_malformed_or_unknown_id_is_a_404(): void
    {
        $this->getJson('/api/v1/job-orders/abc/billing-summary')->assertNotFound();
        $this->getJson('/api/v1/job-orders/'.(string) Str::uuid7().'/billing-summary')->assertNotFound();
    }

    public function test_a_deleted_job_order_is_a_404(): void
    {
        $this->jo->delete();

        $this->getJson("/api/v1/job-orders/{$this->jo->id}/billing-summary")->assertNotFound();
    }
}
