<?php

namespace Tests\Integration;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsReportData;

/**
 * The read side of the invoices on the production database. SQLite forgives a GROUP BY that selects an ungrouped column, answers
 * a float for a SUM, prints dates with STRFTIME and swallows a year 0; PostgreSQL does none of it. These are the queries of the
 * reports, the dashboards, the billing summary, the export and the activity feed, run where they will run.
 */
final class InvoiceReportsPostgresTest extends PostgresTestCase
{
    use BuildsReportData;
    use RefreshDatabase;

    private const CEILING = '9999999999999.99';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Admin');
        $this->billingSetup();
    }

    /** Two months, two currencies, a discount, a paid and a sent invoice, a cost-only month. */
    private function fixture(): void
    {
        $acme = $this->client('Acme');
        $usd = $this->jobOrderFor($acme);
        $idr = $this->jobOrderFor($acme, 'IDR');

        $march = $this->costedItem($usd, '500.00', '100.00', 'Agency Fee', ['service_date' => '2026-03-10']);
        $april = $this->costedItem($usd, '250.00', '50.00', 'Agency Fee', ['service_date' => '2026-04-01']);
        $rupiah = $this->costedItem($idr, '14000000.00', '4000000.00', 'Agency Fee', ['service_date' => '2026-03-12']);
        $this->costedItem($usd, '90.00', '70.00', 'Port Dues', ['service_date' => '2026-05-02']);

        $this->invoiceRow($usd, 'sent', [['amount' => '400.00', 'item' => $march], ['amount' => '-10.00']], '2026-03-20');
        $this->invoiceRow($usd, 'paid', [['amount' => '250.00', 'item' => $april]], '2026-04-05');
        $this->invoiceRow($idr, 'sent', [['amount' => '14000000.00', 'item' => $rupiah]], '2026-03-25');
    }

    public function test_the_revenue_report_runs_with_filter_and_group_by_and_answers_exact_strings(): void
    {
        $this->fixture();

        $body = $this->getJson('/api/v1/reports/revenue')->assertOk()->json();

        $this->assertSame([
            ['currency' => 'IDR', 'invoices' => 1, 'invoiced' => '14000000.00', 'outstanding' => '14000000.00', 'paid' => '0.00'],
            ['currency' => 'USD', 'invoices' => 2, 'invoiced' => '640.00', 'outstanding' => '390.00', 'paid' => '250.00'],
        ], $body['byCurrency']);
        $this->assertSame(['Acme', 'Acme'], array_column($body['byClient'], 'client'));
        $this->assertSame(['IDR', 'USD'], array_column($body['byClient'], 'currency'));
    }

    public function test_the_revenue_report_takes_every_filter(): void
    {
        $this->fixture();
        $client = DB::table('clients')->value('id');

        $this->getJson("/api/v1/reports/revenue?from=2026-03-01&to=2026-03-31&clientId={$client}")->assertOk()
            ->assertJsonPath('byCurrency.1.invoiced', '390.00');
        $this->getJson('/api/v1/reports/revenue?from=2026-04-01')->assertOk()->assertJsonCount(1, 'byCurrency');
    }

    public function test_by_client_falls_back_to_the_owner_name_and_a_dash(): void
    {
        $typed = $this->jobOrderFor(null);
        $typed->update(['owner_name' => 'Walk-in Co']);
        $nameless = $this->jobOrderFor(null);
        $nameless->update(['owner_name' => null]);
        $this->invoiceRow($typed, 'sent', [['amount' => '10.00', 'item' => $this->costedItem($typed, '10.00', null)]]);
        $this->invoiceRow($nameless, 'sent', [['amount' => '20.00', 'item' => $this->costedItem($nameless, '20.00', null)]]);

        // The order of the two names is the database's collation (PostgreSQL puts the dash first, SQLite last), so only the pairs are compared.
        $this->assertEquals(['Walk-in Co' => '10.00', '—' => '20.00'], collect($this->getJson('/api/v1/reports/revenue')->assertOk()->json('byClient'))->pluck('invoiced', 'client')->all());
    }

    public function test_the_profit_report_merges_revenue_cost_and_discounts(): void
    {
        $this->fixture();

        $rows = $this->getJson('/api/v1/reports/profit')->assertOk()->json('data');

        $this->assertSame([
            ['category' => 'Agency Fee', 'is_discount' => false, 'currency' => 'IDR', 'total_amount' => '14000000.00', 'total_cost' => '4000000.00', 'profit' => '10000000.00'],
            ['category' => 'Agency Fee', 'is_discount' => false, 'currency' => 'USD', 'total_amount' => '650.00', 'total_cost' => '150.00', 'profit' => '500.00'],
            ['category' => 'Port Dues', 'is_discount' => false, 'currency' => 'USD', 'total_amount' => '0.00', 'total_cost' => '70.00', 'profit' => '-70.00'],
            ['category' => 'Discount', 'is_discount' => true, 'currency' => 'USD', 'total_amount' => '-10.00', 'total_cost' => '0.00', 'profit' => '-10.00'],
        ], $rows);
    }

    public function test_the_executive_dashboard_groups_by_month_with_to_char(): void
    {
        $this->fixture();

        $this->getJson('/api/v1/dashboard/executive')->assertOk()->assertJsonPath('profitPerMonth', [
            ['month' => '2026-03', 'currency' => 'IDR', 'profit' => '10000000.00'],
            ['month' => '2026-03', 'currency' => 'USD', 'profit' => '290.00'],
            ['month' => '2026-04', 'currency' => 'USD', 'profit' => '200.00'],
            ['month' => '2026-05', 'currency' => 'USD', 'profit' => '-70.00'],
        ]);
    }

    public function test_the_work_queue_dashboard_runs(): void
    {
        $this->fixture();
        $departed = $this->jobOrderFor(null);
        $departed->update(['status' => 'departed', 'etd' => now()->toDateString()]);

        $this->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('departedThisMonth', 1)
            ->assertJsonPath('uninvoiced', 1)
            ->assertJsonPath('unpaidInvoices', 2);
    }

    public function test_sums_at_the_column_ceiling_stay_exact(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $a = $this->costedItem($jobOrder, self::CEILING, self::CEILING, 'Agency Fee', ['service_date' => '2026-03-10']);
        $b = $this->costedItem($jobOrder, self::CEILING, self::CEILING, 'Agency Fee', ['service_date' => '2026-03-11']);
        $this->invoiceRow($jobOrder, 'paid', [['amount' => self::CEILING, 'item' => $a], ['amount' => self::CEILING, 'item' => $b]], '2026-03-20');

        $this->getJson('/api/v1/reports/revenue')->assertOk()
            ->assertJsonPath('byCurrency.0.invoiced', '19999999999999.98')
            ->assertJsonPath('byCurrency.0.paid', '19999999999999.98')
            ->assertJsonPath('byClient.0.invoiced', '19999999999999.98');
        $this->getJson('/api/v1/reports/profit')->assertOk()
            ->assertJsonPath('data.0.total_amount', '19999999999999.98')
            ->assertJsonPath('data.0.total_cost', '19999999999999.98')
            ->assertJsonPath('data.0.profit', '0.00');
        $this->getJson('/api/v1/dashboard/executive')->assertOk()->assertJsonPath('profitPerMonth.0.profit', '0.00');
    }

    public function test_the_billing_summary_at_the_ceiling_is_exact(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $a = $this->costedItem($jobOrder, self::CEILING, '1.00', 'Agency Fee');
        $b = $this->costedItem($jobOrder, self::CEILING, '2.00', 'Agency Fee');
        $this->sentInvoice($jobOrder, [$this->billLine($a), $this->billLine($b), ['description' => 'Goodwill', 'amount' => '-0.01']]);

        $totals = $this->getJson("/api/v1/job-orders/{$jobOrder->id}/billing-summary")->assertOk()->json('data.totals');

        $this->assertSame([
            'billing' => '19999999999999.98', 'billed' => '19999999999999.98', 'unbilled' => '0.00', 'discounts' => '-0.01',
            'revenue' => '19999999999999.97', 'paid' => '0.00', 'cost' => '3.00', 'profit' => '19999999999996.97',
        ], $totals);
    }

    public function test_the_billing_summary_of_an_empty_job_order_runs(): void
    {
        $jobOrder = $this->jobOrderFor(null);

        $this->getJson("/api/v1/job-orders/{$jobOrder->id}/billing-summary")->assertOk()->assertJsonPath('data.billing_status', 'not_billed');
    }

    /** @return array<string, array{0: string}> */
    public static function badReportQueries(): array
    {
        return [
            'year zero' => ['from=0000-01-01'],
            'after the window' => ['to=3000-01-01'],
            'not a uuid' => ['clientId=abc'],
            'a NUL in it' => ['clientId=a%00b'],
        ];
    }

    #[DataProvider('badReportQueries')]
    public function test_a_bad_query_is_a_422_not_a_500_on_every_report_and_the_export(string $query): void
    {
        foreach (['reports/revenue', 'invoices/export'] as $path) {
            $this->getJson("/api/v1/{$path}?{$query}")->assertUnprocessable();
        }

        if (! str_contains($query, 'clientId')) {
            $this->getJson("/api/v1/reports/profit?{$query}")->assertUnprocessable();
        }
    }

    public function test_the_export_runs_with_filters_in_both_formats(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $paid = $this->sentInvoice($jobOrder, [$this->billLine($this->readyItem($jobOrder, '10.00'))], ['invoiceDate' => '2026-03-05']);
        $this->postJson("/api/v1/invoices/{$paid->id}/mark-paid")->assertOk();
        $this->sentInvoice($jobOrder, [$this->billLine($this->readyItem($jobOrder, '20.00'))], ['invoiceDate' => '2026-04-05']);
        $query = 'status=paid&currency=USD&type=pre_departure&from=2026-03-01&to=2026-03-31&search=Acme&jobOrderId='.$jobOrder->id.'&clientId='.$jobOrder->owner_id;

        $this->get("/api/v1/invoices/export?format=xlsx&{$query}")->assertOk();
        $pdf = $this->get("/api/v1/invoices/export?format=pdf&{$query}")->assertOk();

        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_the_invoice_pdf_renders_from_a_snapshot_stored_as_json(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $sent = $this->sentInvoice($jobOrder, [$this->billLine($this->readyItem($jobOrder, '10.00'))]);

        $response = $this->get("/api/v1/invoices/{$sent->id}/pdf")->assertOk();

        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_the_activity_feed_ignores_a_row_whose_subject_id_is_a_bigint(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $sent = $this->sentInvoice($jobOrder, [$this->billLine($this->readyItem($jobOrder, '10.00'))]);
        // A user is a subject too (sign-in): its id is a bigint in the same varchar column. A join or a whereHas against a
        // uuid column would be refused by PostgreSQL (42883) on exactly this table.
        DB::table('activity_log')->insert([
            'log_name' => 'auth', 'description' => 'Signed in', 'subject_type' => User::class, 'subject_id' => '42', 'event' => 'login',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('activity_log')->insert([
            'log_name' => 'data', 'description' => 'Old line', 'subject_type' => 'App\Models\InvoiceLineAttachment', 'subject_id' => (string) Str::uuid7(), 'event' => 'updated',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $events = array_column($this->getJson("/api/v1/invoices/{$sent->id}/activities")->assertOk()->json('data'), 'event');

        $this->assertContains('invoice.issued', $events);
        $this->assertNotContains('login', $events);
    }

    public function test_every_report_answers_for_a_role_that_reads_it_without_costs(): void
    {
        $this->fixture();
        $this->grant('Ops', 'reports.view');
        Passport::actingAs(User::factory()->create(['role' => 'Ops']));

        foreach (['reports/revenue', 'reports/profit', 'dashboard/executive', 'dashboard'] as $path) {
            $this->getJson("/api/v1/{$path}")->assertOk();
        }
    }
}
