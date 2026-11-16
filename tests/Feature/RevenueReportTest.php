<?php

namespace Tests\Feature;

use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsReportData;
use Tests\TestCase;

/**
 * GET reports/revenue (spec §5.4): money is counted per currency, never summed across, from the lines of the invoices that went
 * out (`sent`, `paid`). Every figure is an exact two-decimal string on SQLite and PostgreSQL alike.
 */
final class RevenueReportTest extends TestCase
{
    use BuildsReportData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Finance');
    }

    /** @return array<string, mixed> */
    private function currencyRow(string $currency, string $query = ''): array
    {
        return collect($this->getJson('/api/v1/reports/revenue'.$query)->assertOk()->json('byCurrency'))->firstWhere('currency', $currency) ?? [];
    }

    private function line(JobOrder $jobOrder, string $amount, string $category = 'Agency Fee'): array
    {
        return ['amount' => $amount, 'item' => $this->costedItem($jobOrder, $amount, null, $category)];
    }

    public function test_money_is_counted_per_currency_and_never_summed_across(): void
    {
        $acme = $this->client('Acme');
        $usd = $this->jobOrderFor($acme);
        $idr = $this->jobOrderFor($acme, 'IDR');
        $this->invoiceRow($usd, 'paid', [$this->line($usd, '1000.00')]);
        $this->invoiceRow($usd, 'sent', [$this->line($usd, '500.00')]);
        $this->invoiceRow($usd, 'draft', [$this->line($usd, '999.00')]);
        $this->invoiceRow($idr, 'sent', [$this->line($idr, '14000000.00')]);

        $rows = $this->getJson('/api/v1/reports/revenue')->assertOk()->json('byCurrency');

        $this->assertSame([
            ['currency' => 'IDR', 'invoices' => 1, 'invoiced' => '14000000.00', 'outstanding' => '14000000.00', 'paid' => '0.00'],
            ['currency' => 'USD', 'invoices' => 2, 'invoiced' => '1500.00', 'outstanding' => '500.00', 'paid' => '1000.00'],
        ], $rows);
    }

    public function test_the_shape_is_by_currency_and_by_client_and_nothing_else(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $this->invoiceRow($jobOrder, 'sent', [$this->line($jobOrder, '10.00')]);

        $body = $this->getJson('/api/v1/reports/revenue')->assertOk()->json();

        $this->assertSame(['byCurrency', 'byClient'], array_keys($body));
        $this->assertSame(['client', 'currency', 'invoiced', 'outstanding', 'paid'], array_keys($body['byClient'][0]));
    }

    public function test_an_empty_database_answers_two_empty_lists(): void
    {
        $this->getJson('/api/v1/reports/revenue')->assertOk()->assertExactJson(['byCurrency' => [], 'byClient' => []]);
    }

    public function test_drafts_and_void_versions_are_not_revenue(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $this->invoiceRow($jobOrder, 'draft', [$this->line($jobOrder, '100.00')]);
        $this->invoiceRow($jobOrder, 'void', [$this->line($jobOrder, '200.00')]);

        $this->getJson('/api/v1/reports/revenue')->assertOk()->assertExactJson(['byCurrency' => [], 'byClient' => []]);
    }

    public function test_a_revised_invoice_counts_once_with_its_own_total_discount_included(): void
    {
        $this->billingSetup();
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $item = $this->readyItem($jobOrder, '1000.00');

        $sent = $this->sentInvoice($jobOrder, [$this->billLine($item)]);
        $this->assertSame('1000.00', $this->currencyRow('USD')['invoiced']);

        $draft = $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Discount agreed'])->assertCreated()->json('data.id');
        $this->assertSame([], $this->currencyRow('USD'), 'while the revision is a draft only the void version exists, and neither counts');

        $this->putJson("/api/v1/invoices/{$draft}", ['lines' => [$this->billLine($item), ['description' => 'Goodwill', 'amount' => '-150.00']]])->assertOk();
        $this->postJson("/api/v1/invoices/{$draft}/issue")->assertOk();

        $row = $this->currencyRow('USD');
        $this->assertSame(1, $row['invoices']);
        $this->assertSame('850.00', $row['invoiced'], 'its own total, discount included, and not the void version too');
        $this->assertSame('850.00', $row['outstanding']);
    }

    public function test_the_period_filters_on_the_invoice_date(): void
    {
        $jobOrder = $this->jobOrderFor($this->client('Acme'));
        $this->invoiceRow($jobOrder, 'sent', [$this->line($jobOrder, '100.00')], '2026-01-31');
        $this->invoiceRow($jobOrder, 'sent', [$this->line($jobOrder, '200.00')], '2026-02-01');
        $this->invoiceRow($jobOrder, 'sent', [$this->line($jobOrder, '400.00')], '2026-02-28');
        $this->invoiceRow($jobOrder, 'sent', [$this->line($jobOrder, '800.00')], '2026-03-01');

        $this->assertSame('1500.00', $this->currencyRow('USD')['invoiced']);
        $this->assertSame('600.00', $this->currencyRow('USD', '?from=2026-02-01&to=2026-02-28')['invoiced'], 'both ends are inclusive');
        $this->assertSame('1200.00', $this->currencyRow('USD', '?from=2026-02-28')['invoiced']);
        $this->assertSame('300.00', $this->currencyRow('USD', '?to=2026-02-01')['invoiced']);
        $this->assertSame([], $this->currencyRow('USD', '?from=2027-01-01'));
    }

    public function test_a_client_filter_goes_through_the_job_order(): void
    {
        $acme = $this->client('Acme');
        $other = $this->client('Other');
        $forAcme = $this->jobOrderFor($acme);
        $forOther = $this->jobOrderFor($other);
        $this->invoiceRow($forAcme, 'sent', [$this->line($forAcme, '100.00')]);
        $this->invoiceRow($forOther, 'sent', [$this->line($forOther, '700.00')]);

        $body = $this->getJson("/api/v1/reports/revenue?clientId={$acme->id}")->assertOk()->json();

        $this->assertSame('100.00', $body['byCurrency'][0]['invoiced']);
        $this->assertSame(['Acme'], array_column($body['byClient'], 'client'));
    }

    public function test_by_client_groups_by_client_and_currency_in_order(): void
    {
        $beta = $this->client('Beta');
        $alpha = $this->client('Alpha');
        $betaUsd = $this->jobOrderFor($beta);
        $alphaUsd = $this->jobOrderFor($alpha);
        $alphaIdr = $this->jobOrderFor($alpha, 'IDR');
        $this->invoiceRow($betaUsd, 'paid', [$this->line($betaUsd, '10.00')]);
        $this->invoiceRow($alphaUsd, 'sent', [$this->line($alphaUsd, '20.00')]);
        $this->invoiceRow($alphaUsd, 'paid', [$this->line($alphaUsd, '30.00')]);
        $this->invoiceRow($alphaIdr, 'sent', [$this->line($alphaIdr, '5000.00')]);

        $this->assertSame([
            ['client' => 'Alpha', 'currency' => 'IDR', 'invoiced' => '5000.00', 'outstanding' => '5000.00', 'paid' => '0.00'],
            ['client' => 'Alpha', 'currency' => 'USD', 'invoiced' => '50.00', 'outstanding' => '20.00', 'paid' => '30.00'],
            ['client' => 'Beta', 'currency' => 'USD', 'invoiced' => '10.00', 'outstanding' => '0.00', 'paid' => '10.00'],
        ], $this->getJson('/api/v1/reports/revenue')->assertOk()->json('byClient'));
    }

    public function test_by_client_follows_a_client_merge(): void
    {
        $survivor = $this->client('Acme Shipping');
        $duplicate = $this->client('ACME Shipping Ltd');
        $kept = $this->jobOrderFor($survivor);
        $merged = $this->jobOrderFor($duplicate);
        $this->invoiceRow($kept, 'sent', [$this->line($kept, '100.00')]);
        $this->invoiceRow($merged, 'sent', [$this->line($merged, '50.00')]);
        $this->assertCount(2, $this->getJson('/api/v1/reports/revenue')->json('byClient'));

        $this->assertSame(0, Artisan::call('agency:merge-clients', ['survivor' => $survivor->id, 'merged' => [$duplicate->id]]));

        $this->assertSame([
            ['client' => 'Acme Shipping', 'currency' => 'USD', 'invoiced' => '150.00', 'outstanding' => '150.00', 'paid' => '0.00'],
        ], $this->getJson('/api/v1/reports/revenue')->assertOk()->json('byClient'));
        $this->assertSame('150.00', $this->getJson("/api/v1/reports/revenue?clientId={$survivor->id}")->json('byCurrency.0.invoiced'));
    }

    public function test_a_job_order_without_a_client_falls_back_to_the_owner_name_then_a_dash(): void
    {
        $typed = $this->jobOrderFor(null);
        $typed->update(['owner_name' => 'Walk-in Co']);
        $nameless = $this->jobOrderFor(null);
        $this->invoiceRow($typed, 'sent', [$this->line($typed, '10.00')]);
        $this->invoiceRow($nameless, 'sent', [$this->line($nameless, '20.00')]);

        $clients = collect($this->getJson('/api/v1/reports/revenue')->assertOk()->json('byClient'))->pluck('invoiced', 'client')->all();

        // Only the pairs: the order of the two names is the database's collation (PostgreSQL puts the dash first, SQLite last).
        $this->assertEquals(['Walk-in Co' => '10.00', '—' => '20.00'], $clients);
    }

    public function test_a_bad_filter_is_a_422_not_a_500(): void
    {
        foreach (['from=abc', 'to=2026-02-30', 'from=0000-01-01', 'to=3000-01-01', 'clientId=abc', 'from=2026-1-1'] as $query) {
            $this->getJson('/api/v1/reports/revenue?'.$query)->assertUnprocessable();
        }

        $this->getJson('/api/v1/reports/revenue?from=abc')->assertJsonValidationErrors(['from']);
        $this->getJson('/api/v1/reports/revenue?clientId=abc')->assertJsonValidationErrors(['clientId']);
    }

    public function test_only_roles_with_reports_view_may_read_it(): void
    {
        foreach (['Ops', 'PR'] as $role) {
            Passport::actingAs(User::factory()->create(['role' => $role]));
            $this->getJson('/api/v1/reports/revenue')->assertForbidden();
        }

        $this->grant('Ops', 'reports.view');
        Passport::actingAs(User::factory()->create(['role' => 'Ops']));
        $this->getJson('/api/v1/reports/revenue')->assertOk();
    }
}
