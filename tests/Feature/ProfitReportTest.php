<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsReportData;
use Tests\TestCase;

/**
 * GET reports/profit (spec §5.4): revenue from the lines of sent and paid invoices, cost from the job sheet items, per category
 * and currency. Discounts are a group of their own. A role that may read reports but not costs gets no cost and no profit.
 */
final class ProfitReportTest extends TestCase
{
    use BuildsReportData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Finance');
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $query = ''): array
    {
        return $this->getJson('/api/v1/reports/profit'.$query)->assertOk()->json('data');
    }

    private function row(string $category, string $currency = 'USD', string $query = ''): array
    {
        return collect($this->rows($query))->first(fn (array $row) => $row['category'] === $category && $row['currency'] === $currency) ?? [];
    }

    public function test_a_category_row_has_revenue_from_the_lines_cost_from_the_items_and_the_exact_profit(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $item = $this->costedItem($jobOrder, '1000.00', '300.00');
        $this->invoiceRow($jobOrder, 'sent', [['amount' => '600.00', 'item' => $item]]);

        $this->assertSame([[
            'category' => 'Agency Fee', 'is_discount' => false, 'currency' => 'USD',
            'total_amount' => '600.00', 'total_cost' => '300.00', 'profit' => '300.00',
        ]], $this->rows());
    }

    public function test_only_sent_and_paid_invoices_bring_revenue(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $this->invoiceRow($jobOrder, 'sent', [['amount' => '100.00', 'item' => $this->costedItem($jobOrder, '100.00', null)]]);
        $this->invoiceRow($jobOrder, 'paid', [['amount' => '200.00', 'item' => $this->costedItem($jobOrder, '200.00', null)]]);
        $this->invoiceRow($jobOrder, 'draft', [['amount' => '999.00', 'item' => $this->costedItem($jobOrder, '999.00', null)]]);
        $this->invoiceRow($jobOrder, 'void', [['amount' => '888.00', 'item' => $this->costedItem($jobOrder, '888.00', null)]]);

        $this->assertSame('300.00', $this->row('Agency Fee')['total_amount']);
    }

    public function test_discounts_are_their_own_row_negative_with_no_cost_and_last(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $fee = $this->costedItem($jobOrder, '1000.00', '300.00', 'Agency Fee');
        $dues = $this->costedItem($jobOrder, '500.00', '400.00', 'Zebra Dues');
        $this->invoiceRow($jobOrder, 'sent', [
            ['amount' => '1000.00', 'item' => $fee],
            ['amount' => '500.00', 'item' => $dues],
            ['amount' => '-10.00', 'description' => 'Goodwill'],
            ['amount' => '-5.50', 'description' => 'Rounding'],
        ]);

        $rows = $this->rows();

        $this->assertSame(['Agency Fee', 'Zebra Dues', 'Discount'], array_column($rows, 'category'), 'the discount row is last, after Z');
        $this->assertSame([false, false, true], array_column($rows, 'is_discount'));
        $this->assertSame([
            'category' => 'Discount', 'is_discount' => true, 'currency' => 'USD',
            'total_amount' => '-15.50', 'total_cost' => '0.00', 'profit' => '-15.50',
        ], $rows[2]);
    }

    public function test_a_real_category_named_discount_is_not_the_discount_row(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $named = $this->costedItem($jobOrder, '100.00', null, 'Discount');
        $this->invoiceRow($jobOrder, 'sent', [['amount' => '100.00', 'item' => $named], ['amount' => '-10.00']]);

        $rows = $this->rows();

        $this->assertCount(2, $rows, 'the flag, not the name, tells them apart');
        $this->assertSame([false, true], array_column($rows, 'is_discount'));
        $this->assertSame(['100.00', '-10.00'], array_column($rows, 'total_amount'));
    }

    public function test_cost_with_no_revenue_is_a_row_with_zero_amount(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $this->costedItem($jobOrder, '90.00', '50.00', 'Port Dues');

        $this->assertSame([[
            'category' => 'Port Dues', 'is_discount' => false, 'currency' => 'USD',
            'total_amount' => '0.00', 'total_cost' => '50.00', 'profit' => '-50.00',
        ]], $this->rows());
    }

    public function test_an_item_without_a_cost_adds_nothing(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $this->invoiceRow($jobOrder, 'sent', [['amount' => '100.00', 'item' => $this->costedItem($jobOrder, '100.00', null)]]);
        $this->costedItem($jobOrder, '10.00', null);

        $this->assertSame([[
            'category' => 'Agency Fee', 'is_discount' => false, 'currency' => 'USD',
            'total_amount' => '100.00', 'total_cost' => '0.00', 'profit' => '100.00',
        ]], $this->rows());
    }

    public function test_a_zero_cost_is_a_cost_and_a_null_one_is_not(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $this->costedItem($jobOrder, '10.00', '0.00', 'Free Dues');
        $this->costedItem($jobOrder, '10.00', null, 'Unknown Dues');

        $this->assertSame(['Free Dues'], array_column($this->rows(), 'category'));
    }

    public function test_revenue_follows_the_invoice_date_and_cost_follows_the_service_date_so_the_months_add_up(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        // Performed in March, invoiced in April.
        $item = $this->costedItem($jobOrder, '1000.00', '700.00', 'Agency Fee', ['service_date' => '2026-03-10']);
        $this->invoiceRow($jobOrder, 'sent', [['amount' => '400.00', 'item' => $item]], '2026-03-20');
        $this->invoiceRow($jobOrder, 'paid', [['amount' => '600.00', 'item' => $item]], '2026-04-02');

        $march = $this->row('Agency Fee', 'USD', '?from=2026-03-01&to=2026-03-31');
        $april = $this->row('Agency Fee', 'USD', '?from=2026-04-01&to=2026-04-30');
        $whole = $this->row('Agency Fee');

        $this->assertSame(['400.00', '700.00'], [$march['total_amount'], $march['total_cost']], 'March: the first bill and the work done');
        $this->assertSame(['600.00', '0.00'], [$april['total_amount'], $april['total_cost']], 'April: the second bill, no work');
        $this->assertSame(['1000.00', '700.00', '300.00'], [$whole['total_amount'], $whole['total_cost'], $whole['profit']]);
        $this->assertSame('1000.00', $this->add($march['total_amount'], $april['total_amount']));
        $this->assertSame('700.00', $this->add($march['total_cost'], $april['total_cost']));
    }

    public function test_a_period_with_nothing_in_it_is_empty(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $this->invoiceRow($jobOrder, 'sent', [['amount' => '100.00', 'item' => $this->costedItem($jobOrder, '100.00', '10.00')]]);

        $this->assertSame([], $this->rows('?from=2027-01-01'));
        $this->assertSame([], $this->rows('?to=2025-12-31'));
    }

    public function test_two_currencies_stay_apart(): void
    {
        $acme = $this->client('Acme');
        $usd = $this->jobOrderFor($acme);
        $idr = $this->jobOrderFor($acme, 'IDR');
        $this->invoiceRow($usd, 'sent', [['amount' => '100.00', 'item' => $this->costedItem($usd, '100.00', '40.00')]]);
        $this->invoiceRow($idr, 'sent', [['amount' => '14000000.00', 'item' => $this->costedItem($idr, '14000000.00', '4000000.00')]]);

        $rows = $this->rows();

        $this->assertSame(['IDR', 'USD'], array_column($rows, 'currency'));
        $this->assertSame(['14000000.00', '100.00'], array_column($rows, 'total_amount'));
        $this->assertSame(['4000000.00', '40.00'], array_column($rows, 'total_cost'));
        $this->assertSame(['10000000.00', '60.00'], array_column($rows, 'profit'));
    }

    public function test_rows_are_sorted_by_category_then_currency(): void
    {
        $acme = $this->client('Acme');
        $usd = $this->jobOrderFor($acme);
        $idr = $this->jobOrderFor($acme, 'IDR');
        $this->costedItem($usd, '1.00', '1.00', 'Beta');
        $this->costedItem($idr, '1.00', '1.00', 'Beta');
        $this->costedItem($usd, '1.00', '1.00', 'Alpha');

        $this->assertSame(['Alpha USD', 'Beta IDR', 'Beta USD'], array_map(fn (array $row) => $row['category'].' '.$row['currency'], $this->rows()));
    }

    public function test_a_role_with_reports_view_but_not_costs_view_gets_no_cost_and_no_profit(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $billed = $this->costedItem($jobOrder, '1000.00', '300.00');
        $this->invoiceRow($jobOrder, 'sent', [['amount' => '600.00', 'item' => $billed], ['amount' => '-10.00']]);
        $this->costedItem($jobOrder, '90.00', '50.00', 'Port Dues');

        $this->grant('Ops', 'reports.view');
        Passport::actingAs(User::factory()->create(['role' => 'Ops']));

        $response = $this->getJson('/api/v1/reports/profit')->assertOk();

        $this->assertSame([
            ['category' => 'Agency Fee', 'is_discount' => false, 'currency' => 'USD', 'total_amount' => '600.00'],
            ['category' => 'Discount', 'is_discount' => true, 'currency' => 'USD', 'total_amount' => '-10.00'],
        ], $response->json('data'), 'no cost anywhere, and the cost-only Port Dues row is gone');
        $this->assertStringNotContainsString('cost', strtolower($response->getContent()));
        $this->assertStringNotContainsString('profit', strtolower($response->getContent()));

        $this->grant('Ops', 'costs.view');
        $this->assertSame('300.00', $this->row('Agency Fee')['total_cost']);
    }

    public function test_a_bad_filter_is_a_422(): void
    {
        foreach (['from=abc', 'to=2026-02-30', 'from=0000-01-01', 'to=3000-01-01'] as $query) {
            $this->getJson('/api/v1/reports/profit?'.$query)->assertUnprocessable();
        }
    }

    public function test_only_roles_with_reports_view_may_read_it(): void
    {
        Passport::actingAs(User::factory()->create(['role' => 'PR']));

        $this->getJson('/api/v1/reports/profit')->assertForbidden();
    }

    /** Exact decimal addition for the assertions above, so the test itself never adds floats. */
    private function add(string $a, string $b): string
    {
        return Money::format(Money::sum([$a, $b]));
    }
}
