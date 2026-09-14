<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\PortCall;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class RevenueReportTest extends TestCase
{
    use RefreshDatabase;

    private PortCall $portCall;

    protected function setUp(): void
    {
        parent::setUp();
        Passport::actingAs(User::factory()->create(['role' => 'Finance']));

        $vessel = AgencyVessel::create(['name' => 'MV OCEAN STAR']);
        $this->portCall = PortCall::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => 'MV OCEAN STAR',
            'status' => 'departed',
        ]);
    }

    private function invoice(string $number, string $currency, string $status, float $amount): void
    {
        $id = $this->postJson('/api/v1/invoices', [
            'portCallId' => $this->portCall->id,
            'invoiceNumber' => $number,
            'currency' => $currency,
            'lines' => [['description' => 'Fee', 'amount' => $amount]],
        ])->json('data.id');

        if ($status !== 'draft') {
            $this->postJson("/api/v1/invoices/{$id}/status", ['status' => 'sent']);
        }
        if ($status === 'paid') {
            $this->postJson("/api/v1/invoices/{$id}/status", ['status' => 'paid']);
        }
    }

    public function test_revenue_is_grouped_per_currency_and_never_summed_across(): void
    {
        $this->invoice('0001/AST.INV/V/2026', 'USD', 'paid', 1000);
        $this->invoice('0002/AST.INV/V/2026', 'USD', 'sent', 500);
        $this->invoice('0003/AST.INV/V/2026', 'IDR', 'sent', 14_000_000);
        $this->invoice('0004/AST.INV/V/2026', 'USD', 'draft', 999); // excluded

        $res = $this->getJson('/api/v1/reports/revenue')->assertOk();

        $usd = collect($res->json('byCurrency'))->firstWhere('currency', 'USD');
        $idr = collect($res->json('byCurrency'))->firstWhere('currency', 'IDR');

        $this->assertSame('1500', (string) $usd['invoiced']);   // draft excluded
        $this->assertSame('1000', (string) $usd['paid']);
        $this->assertSame('500', (string) $usd['outstanding']);
        $this->assertSame('14000000', (string) $idr['outstanding']);
    }
}
