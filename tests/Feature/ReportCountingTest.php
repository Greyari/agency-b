<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Invoice;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Which invoices the revenue report, the profit report and the executive dashboard count.
 * A proforma and the final converted from it share one AST.INV number; once the final is
 * out, the proforma is superseded and must not be counted again.
 */
class ReportCountingTest extends TestCase
{
    use RefreshDatabase;

    private JobOrder $call;

    private InvoiceLineCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        Passport::actingAs(User::factory()->create(['role' => 'Finance']));

        $vessel = AgencyVessel::create(['name' => 'TAHA ASSAFA']);
        $this->call = JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'TAHA ASSAFA', 'status' => 'departed']);
        $this->category = InvoiceLineCategory::create(['name' => 'Agency Fee']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(string $number, string $type, string $status, float $amount, float $cost, array $attributes = []): Invoice
    {
        $invoice = Invoice::create([
            'job_order_id' => $this->call->id, 'invoice_number' => $number, 'type' => $type, 'status' => $status,
            'currency' => 'USD', 'invoice_date' => '2026-05-10', ...$attributes,
        ]);
        $invoice->lines()->create([
            'description' => 'Agency fee', 'amount' => $amount, 'cost' => $cost, 'category_id' => $this->category->id,
        ]);
        $invoice->recalculateTotal();

        return $invoice;
    }

    private function usdRevenue(string $query = ''): array
    {
        return collect($this->getJson('/api/v1/reports/revenue'.$query)->assertOk()->json('byCurrency'))
            ->firstWhere('currency', 'USD') ?? [];
    }

    private function profitRows(string $query = ''): array
    {
        return $this->getJson('/api/v1/reports/profit'.$query)->assertOk()->json('data');
    }

    public function test_revenue_counts_a_proforma_and_its_sent_final_once(): void
    {
        $this->invoice('0354/AST.INV/IV/2026', 'proforma', 'sent', 1000, 300);
        $this->invoice('0354/AST.INV/IV/2026', 'final', 'sent', 1200, 300);

        $usd = $this->usdRevenue();

        $this->assertEquals(1200, $usd['invoiced']);
        $this->assertEquals(1, $usd['invoices']);
    }

    public function test_revenue_still_counts_the_proforma_while_its_final_is_a_draft(): void
    {
        $this->invoice('0354/AST.INV/IV/2026', 'proforma', 'sent', 1000, 300);
        $this->invoice('0354/AST.INV/IV/2026', 'final', 'draft', 1200, 300);

        $this->assertEquals(1000, $this->usdRevenue()['invoiced']);
    }

    public function test_revenue_falls_back_to_sent_at_when_the_invoice_date_is_empty(): void
    {
        $this->invoice('0001/AST.INV/V/2026', 'proforma', 'sent', 500, 0, [
            'invoice_date' => null, 'sent_at' => Carbon::parse('2026-05-20 09:00:00'),
        ]);

        $this->assertEquals(500, $this->usdRevenue('?from=2026-05-01&to=2026-05-31')['invoiced']);
        $this->assertSame([], $this->usdRevenue('?from=2026-06-01&to=2026-06-30'));
    }

    public function test_profit_counts_a_proforma_and_its_sent_final_once(): void
    {
        $this->invoice('0354/AST.INV/IV/2026', 'proforma', 'paid', 1000, 300);
        $this->invoice('0354/AST.INV/IV/2026', 'final', 'paid', 1200, 300);

        $row = collect($this->profitRows())->sole();

        $this->assertEquals(1200, $row['total_amount']);
        $this->assertEquals(900, $row['profit']);
    }

    public function test_profit_honours_the_date_filter(): void
    {
        $this->invoice('0001/AST.INV/V/2026', 'proforma', 'sent', 500, 100, ['invoice_date' => '2026-05-10']);
        $this->invoice('0002/AST.INV/VI/2026', 'proforma', 'sent', 700, 100, ['invoice_date' => '2026-06-10']);

        $row = collect($this->profitRows('?from=2026-06-01&to=2026-06-30'))->sole();

        $this->assertEquals(700, $row['total_amount']);
    }

    public function test_profit_ignores_a_deleted_invoice_whose_lines_are_still_live(): void
    {
        $gone = $this->invoice('0009/AST.INV/V/2026', 'proforma', 'sent', 500, 100);
        // A query-builder delete soft-deletes without firing the cascade to the lines.
        Invoice::whereKey($gone->id)->delete();

        $this->assertSame([], $this->profitRows());
    }

    public function test_the_executive_dashboard_counts_a_proforma_and_its_final_once(): void
    {
        $this->invoice('0354/AST.INV/IV/2026', 'proforma', 'sent', 1000, 300);
        $this->invoice('0354/AST.INV/IV/2026', 'final', 'sent', 1200, 300);

        $month = collect($this->getJson('/api/v1/dashboard/executive')->assertOk()->json('profitPerMonth'))->sole();

        $this->assertSame('2026-05', $month['month']);
        $this->assertEquals(900, $month['profit']);
    }

    public function test_unpaid_counts_a_proforma_and_its_sent_final_once(): void
    {
        $this->invoice('0354/AST.INV/IV/2026', 'proforma', 'sent', 1000, 300);
        $this->invoice('0354/AST.INV/IV/2026', 'final', 'sent', 1200, 300);

        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('unpaidInvoices', 1);
        $this->getJson('/api/v1/dashboard/executive')->assertOk()->assertJsonPath('unpaidInvoices', 1);
    }

    public function test_unpaid_counts_the_final_when_the_proforma_was_paid_as_a_deposit(): void
    {
        $this->invoice('0354/AST.INV/IV/2026', 'proforma', 'paid', 1000, 300);
        $this->invoice('0354/AST.INV/IV/2026', 'final', 'sent', 1200, 300);

        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('unpaidInvoices', 1);

        // Known limit: outstanding is the whole final, the paid proforma is not deducted.
        $this->assertEquals(1200, $this->usdRevenue()['outstanding']);
    }

    public function test_the_executive_dashboard_buckets_an_undated_invoice_by_sent_at(): void
    {
        $this->invoice('0001/AST.INV/V/2026', 'proforma', 'sent', 500, 100, [
            'invoice_date' => null, 'sent_at' => Carbon::parse('2026-07-02 10:00:00'),
        ]);

        $month = collect($this->getJson('/api/v1/dashboard/executive')->assertOk()->json('profitPerMonth'))->sole();

        $this->assertSame('2026-07', $month['month']);
    }
}
