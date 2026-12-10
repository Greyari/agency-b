<?php

namespace Tests\Feature;

use App\Models\JobOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/** Operational dashboard counters (`GET /api/v1/dashboard`). */
final class DashboardTest extends TestCase
{
    use BuildsInvoices;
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

    public function test_the_dashboard_has_seven_operational_keys(): void
    {
        $this->assertSame(
            ['enquiries', 'appointed', 'ongoing', 'departedThisMonth', 'uninvoiced', 'unpaidInvoices', 'draftInvoices'],
            array_keys($this->dashboard()),
        );
    }

    public function test_job_orders_are_counted_by_status_and_departures_by_this_month(): void
    {
        $this->travelTo(Carbon::parse('2026-05-15 10:00:00'));
        $enquiry = $this->jobOrderFor(null);
        $enquiry->update(['status' => 'enquiry']);
        $appointed = $this->jobOrderFor(null);
        $appointed->update(['status' => 'appointed', 'appointed_at' => now()]);
        $this->jobOrderFor(null);
        $this->jobOrderFor(null);
        $this->departed('2026-05-02');
        $this->departed('2026-04-30');
        $this->departed('2025-05-10');

        $this->assertSame(
            ['enquiries' => 1, 'appointed' => 1, 'ongoing' => 2, 'departedThisMonth' => 1, 'uninvoiced' => 3, 'unpaidInvoices' => 0, 'draftInvoices' => 0],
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
        $this->invoiceRow($jobOrder, 'draft', [['amount' => '10.00', 'item' => $this->costedItem($jobOrder, '10.00', null)]]);
        $this->invoiceRow($jobOrder, 'sent', [['amount' => '10.00', 'item' => $this->costedItem($jobOrder, '10.00', null)]]);
        $this->invoiceRow($jobOrder, 'paid', [['amount' => '10.00', 'item' => $this->costedItem($jobOrder, '10.00', null)]]);
        $this->invoiceRow($jobOrder, 'void', [['amount' => '10.00', 'item' => $this->costedItem($jobOrder, '10.00', null)]]);

        $this->assertSame(1, $this->dashboard()['unpaidInvoices']);
    }
}
