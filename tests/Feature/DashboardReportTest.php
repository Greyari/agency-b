<?php

namespace Tests\Feature;

use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsReportData;
use Tests\TestCase;

/** The two dashboards: the work queue every role sees, and the executive one for roles that read reports. */
final class DashboardReportTest extends TestCase
{
    use BuildsReportData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Finance');
    }

    /** A departed job order. */
    private function departed(?string $etd = null): JobOrder
    {
        $jobOrder = $this->jobOrderFor($this->client('Client '.uniqid()));
        $jobOrder->update(['status' => 'departed', 'etd' => $etd]);

        return $jobOrder;
    }

    /** @return array<string, int> */
    private function dashboard(): array
    {
        return $this->getJson('/api/v1/dashboard')->assertOk()->json();
    }

    public function test_the_dashboard_has_six_keys(): void
    {
        $this->assertSame(
            ['enquiries', 'ongoing', 'departedThisMonth', 'uninvoiced', 'unpaidInvoices', 'draftInvoices'],
            array_keys($this->dashboard()),
        );
    }

    public function test_job_orders_are_counted_by_status_and_departures_by_this_month(): void
    {
        $this->travelTo(Carbon::parse('2026-05-15 10:00:00'));
        $enquiry = $this->jobOrderFor(null);
        $enquiry->update(['status' => 'enquiry']);
        $this->jobOrderFor(null);
        $this->jobOrderFor(null);
        $this->departed('2026-05-02');
        $this->departed('2026-04-30');
        $this->departed('2025-05-10');

        $this->assertSame(
            ['enquiries' => 1, 'ongoing' => 2, 'departedThisMonth' => 1, 'uninvoiced' => 3, 'unpaidInvoices' => 0, 'draftInvoices' => 0],
            $this->dashboard(),
        );
    }

    public function test_uninvoiced_means_departed_with_no_live_invoice_holding_a_line(): void
    {
        $none = $this->departed();
        $emptyDraft = $this->departed();
        $withLine = $this->departed();
        $onlyVoid = $this->departed();
        $sent = $this->departed();

        $this->invoiceRow($emptyDraft, 'draft', []);
        $this->invoiceRow($withLine, 'draft', [['amount' => '10.00', 'item' => $this->costedItem($withLine, '10.00', null)]]);
        $this->invoiceRow($onlyVoid, 'void', [['amount' => '10.00', 'item' => $this->costedItem($onlyVoid, '10.00', null)]]);
        $this->invoiceRow($sent, 'sent', [['amount' => '10.00', 'item' => $this->costedItem($sent, '10.00', null)]]);

        $this->assertSame(3, $this->dashboard()['uninvoiced'], 'none, an empty draft, and a job order with only a void version');
        $this->assertSame(0, $none->invoices()->count());
    }

    public function test_a_job_order_that_has_not_departed_is_never_uninvoiced(): void
    {
        $this->jobOrderFor(null);

        $this->assertSame(0, $this->dashboard()['uninvoiced']);
    }

    public function test_draft_invoices_ignore_an_empty_draft(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $this->invoiceRow($jobOrder, 'draft', []);
        $this->invoiceRow($jobOrder, 'draft', [['amount' => '10.00', 'item' => $this->costedItem($jobOrder, '10.00', null)]]);

        $this->assertSame(1, $this->dashboard()['draftInvoices']);
    }

    public function test_unpaid_invoices_are_the_sent_ones_only(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));

        foreach (['draft', 'sent', 'sent', 'paid', 'void'] as $status) {
            $this->invoiceRow($jobOrder, $status, [['amount' => '10.00', 'item' => $this->costedItem($jobOrder, '10.00', null)]]);
        }

        $this->assertSame(2, $this->dashboard()['unpaidInvoices']);
    }

    public function test_every_signed_in_role_reads_the_dashboard(): void
    {
        foreach (['Admin', 'Ops', 'Finance', 'PR'] as $role) {
            Passport::actingAs(User::factory()->create(['role' => $role]));

            $this->getJson('/api/v1/dashboard')->assertOk();
        }
    }

    /* ── executive ─────────────────────────────────────────────────────────── */

    /** Two months, two currencies, a month with cost only. */
    private function executiveFixture(): void
    {
        $acme = $this->client('Acme');
        $usd = $this->jobOrderFor($acme);
        $idr = $this->jobOrderFor($acme, 'IDR');

        $marchUsd = $this->costedItem($usd, '500.00', '100.00', 'Agency Fee', ['service_date' => '2026-03-10']);
        $aprilUsd = $this->costedItem($usd, '250.00', '50.00', 'Agency Fee', ['service_date' => '2026-04-01']);
        $marchIdr = $this->costedItem($idr, '14000000.00', '4000000.00', 'Agency Fee', ['service_date' => '2026-03-12']);
        $this->costedItem($usd, '90.00', '70.00', 'Port Dues', ['service_date' => '2026-05-02']);

        $this->invoiceRow($usd, 'sent', [['amount' => '400.00', 'item' => $marchUsd]], '2026-03-20');
        $this->invoiceRow($usd, 'paid', [['amount' => '250.00', 'item' => $aprilUsd]], '2026-04-05');
        $this->invoiceRow($idr, 'sent', [['amount' => '14000000.00', 'item' => $marchIdr]], '2026-03-25');
        $this->invoiceRow($usd, 'draft', [['amount' => '9999.00', 'item' => $this->costedItem($usd, '9999.00', null, 'Agency Fee', ['service_date' => '2026-06-01'])]], '2026-06-02');
    }

    public function test_profit_per_month_is_revenue_by_invoice_date_minus_cost_by_service_date_per_currency(): void
    {
        $this->executiveFixture();

        $body = $this->getJson('/api/v1/dashboard/executive')->assertOk()->json();

        $this->assertSame(['activeJobOrders', 'unpaidInvoices', 'profitPerMonth'], array_keys($body));
        $this->assertSame([
            ['month' => '2026-03', 'currency' => 'IDR', 'profit' => '10000000.00'],
            ['month' => '2026-03', 'currency' => 'USD', 'profit' => '300.00'],
            ['month' => '2026-04', 'currency' => 'USD', 'profit' => '200.00'],
            ['month' => '2026-05', 'currency' => 'USD', 'profit' => '-70.00'],
        ], $body['profitPerMonth']);
    }

    public function test_the_executive_counts_active_job_orders_and_unpaid_invoices(): void
    {
        $this->executiveFixture();
        $enquiry = $this->jobOrderFor(null);
        $enquiry->update(['status' => 'enquiry']);
        $this->departed();

        $body = $this->getJson('/api/v1/dashboard/executive')->assertOk()->json();

        $this->assertSame(3, $body['activeJobOrders'], 'two ongoing and one enquiry; the departed one is not active');
        $this->assertSame(2, $body['unpaidInvoices']);
    }

    public function test_a_role_with_reports_view_but_not_costs_view_gets_no_profit_key_at_all(): void
    {
        $this->executiveFixture();
        $this->grant('Ops', 'reports.view');
        Passport::actingAs(User::factory()->create(['role' => 'Ops']));

        $response = $this->getJson('/api/v1/dashboard/executive')->assertOk();

        $this->assertSame(['activeJobOrders', 'unpaidInvoices'], array_keys($response->json()));
        $response->assertJsonMissingPath('profitPerMonth');

        $this->grant('Ops', 'costs.view');
        $this->getJson('/api/v1/dashboard/executive')->assertOk()->assertJsonPath('profitPerMonth.0.month', '2026-03');
    }

    public function test_a_role_without_reports_view_is_refused(): void
    {
        Passport::actingAs(User::factory()->create(['role' => 'PR']));

        $this->getJson('/api/v1/dashboard/executive')->assertForbidden();
    }

    public function test_an_empty_database_has_an_empty_profit_list(): void
    {
        $this->getJson('/api/v1/dashboard/executive')->assertOk()->assertJsonPath('profitPerMonth', []);
    }
}
