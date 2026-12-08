<?php

namespace Tests\Feature;

use App\Enums\ServicePricingType;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLineCategory;
use App\Models\ServiceItem;
use App\Services\AppSettings;
use App\Services\CompanyProfile;
use App\Services\InvoicePdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

final class Phase3MaritimeAndProformaTest extends TestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

    private InvoiceLineCategory $agencyCat;

    private InvoiceLineCategory $harbourCat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Admin');
        $this->billingSetup();
        app(AppSettings::class)->put(CompanyProfile::SETTING, [
            'name' => 'PT. Awak Samudera Transportasi',
            'tagline' => 'Marine Transport, Vessel Charter',
            'address' => "Jl. Brigjen Katamso KM 6\nTanjung Uncang, Batam, Indonesia",
            'npwp' => '01.234.567.8-901.000',
            'phone' => '+62 778 391888',
            'fax' => '+62 778 391999',
            'email' => 'ops@awak.co.id',
            'website' => 'www.awak.co.id',
        ]);
        BankAccount::where('currency', 'USD')->update(['branch' => 'Batam Branch', 'location' => 'Indonesia']);

        $this->agencyCat = InvoiceLineCategory::create(['name' => 'Agency Fee & Clearance']);
        $this->harbourCat = InvoiceLineCategory::create(['name' => 'Harbour & Port Authority Charges']);
    }

    public function test_extended_client_vessel_tug_barge_jo_and_maritime_formulas_work_end_to_end(): void
    {
        $clientRes = $this->postJson('/api/v1/clients', [
            'name' => 'Jasa Merin',
            'legalName' => 'Jasa Merin (Malaysia) Sdn Bhd',
            'fax' => '+60 3-1234-5678',
            'website' => 'https://jasamerin.com.my',
            'defaultCurrency' => 'USD',
            'paymentTermsDays' => 30,
            'defaultDiscountPct' => 5,
        ])->assertCreated();
        $clientId = $clientRes->json('data.id');
        $this->assertSame('5.00', $clientRes->json('data.default_discount_pct'));

        $tug = $this->postJson('/api/v1/vessels', [
            'name' => 'MV. MERCURY 5',
            'flag' => 'Malaysia',
            'grt' => '295',
            'loaMeters' => 38.50,
            'tradeType' => 'foreign',
            'exVesselName' => 'EX PACIFIC 5',
        ])->assertCreated()->json('data');
        $this->assertSame('295.00', $tug['grt_numeric']);

        $barge = $this->postJson('/api/v1/vessels', [
            'name' => 'BG. PB-11',
            'flag' => 'Malaysia',
            'grt' => '1,698 GT',
            'tradeType' => 'foreign',
        ])->assertCreated()->json('data');
        $this->assertSame('1698.00', $barge['grt_numeric']);

        $joData = $this->postJson('/api/v1/job-orders', [
            'vesselName' => $tug['name'],
            'secondaryVesselId' => $barge['id'],
            'callType' => 'in_out',
            'ownerId' => $clientId,
            'ownerName' => 'Jasa Merin',
            'status' => 'departed',
            'eta' => '2026-08-10',
            'etd' => '2026-08-24',
            'currency' => 'USD',
        ])->assertCreated()->json('data');
        $this->assertSame('MV. MERCURY 5 / BG. PB-11 (In & Out)', $joData['subject']);

        $portdues = ServiceItem::create([
            'category_id' => $this->harbourCat->id,
            'code' => 'PORT-DUES',
            'name' => 'Port Dues (10 Days)',
            'pricing_type' => ServicePricingType::GtBlockRate,
            'unit' => 'period',
            'formula_config' => ['rate_per_gt' => '0.141', 'period_days' => 10, 'combine_tug_barge' => true],
            'is_active' => true,
        ]);

        $quote = $this->getJson("/api/v1/service-items/{$portdues->id}/price-quote?job_order_id={$joData['id']}&service_date=2026-08-14&days=14&dockDaysExcluded=5")
            ->assertOk()->json('data');
        $this->assertSame('1993.00', $quote['resolved_gt']);
        $this->assertSame('5.00', $quote['discount_pct']);
        $this->assertSame('266.96', $quote['billing_amount']);

        $createdItem = $this->postJson("/api/v1/job-orders/{$joData['id']}/items", [
            'serviceItemId' => $portdues->id,
            'source' => 'contract',
            'serviceDate' => '2026-08-14',
            'dockDaysExcluded' => 5,
            'formulaParams' => ['days' => 14],
        ])->assertCreated()->json('data');
        $this->assertSame('266.96', $createdItem['billing_amount']);
        $this->assertStringContainsString('after disc. 5%', (string) $createdItem['formula_text']);
    }

    public function test_proforma_is_excluded_from_billing_lock_reports_and_invoice_numbers_and_supports_advance_deduction_and_separate_handling(): void
    {
        $client = Client::create(['name' => 'Alpha Marine']);
        $jo = $this->jobOrderFor($client, 'USD');
        $jo->update(['status' => 'departed', 'subject' => 'TB 1000-07 / BG MACDOW 5 (In & Out)']);

        $hotelCatalog = ServiceItem::create([
            'category_id' => $this->agencyCat->id,
            'code' => 'HOTEL',
            'name' => 'Hotel Accommodation',
            'pricing_type' => ServicePricingType::CostPlusPercent,
            'unit' => 'night',
            'default_fee_pct' => '15.00',
            'is_active' => true,
        ]);

        $pilot = $this->readyItem($jo, '1000.00', ['description' => 'Pilotage In & Out', 'category_id' => $this->harbourCat->id]);
        $hotel = $this->postJson("/api/v1/job-orders/{$jo->id}/items", [
            'serviceItemId' => $hotelCatalog->id,
            'description' => 'Hotel Accommodation (2 nights)',
            'categoryId' => $this->agencyCat->id,
            'source' => 'by_request',
            'serviceDate' => '2026-11-02',
            'crewName' => 'MUHAMMAD KHAIRIL',
            'costCurrency' => 'IDR',
            'costOriginal' => 1600000,
            'exchangeRate' => 16000,
            'feePct' => 15,
            'handlingFeeMode' => 'separate_line',
        ])->assertCreated()->json('data');
        $this->assertSame('100.00', $hotel['cost']);
        $this->assertSame('115.00', $hotel['billing_amount']);

        // Ops cannot see cost FX breakdown fields.
        $this->actAs('Ops');
        $this->getJson("/api/v1/job-orders/{$jo->id}/items")->assertOk()
            ->assertJsonMissingPath('data.1.cost')
            ->assertJsonMissingPath('data.1.cost_original')
            ->assertJsonMissingPath('data.1.exchange_rate')
            ->assertJsonMissingPath('data.1.cost_currency');

        $this->actAs('Admin');

        // 1. Issue a Proforma Invoice for Pilotage ($500 deposit).
        $proforma = $this->postJson('/api/v1/invoices', [
            'jobOrderId' => $jo->id,
            'type' => 'proforma',
            'invoiceDate' => '2026-11-01',
            'lines' => [
                ['jobOrderItemId' => $pilot->id, 'amount' => '500.00'],
            ],
        ])->assertCreated()->json('data');

        $issuedProforma = $this->postJson("/api/v1/invoices/{$proforma['id']}/issue")->assertOk()->json('data');
        $this->assertNull($issuedProforma['invoice_number']);
        $this->assertNull($this->invoiceCounter(2026), 'Proforma must never burn an AST.INV sequence number');

        $proformaHtml = app(InvoicePdf::class)->html(Invoice::findOrFail($proforma['id']));
        $this->assertStringContainsString('PROFORMA INVOICE', $proformaHtml);
        $this->assertStringNotContainsString('Invoice No.', $proformaHtml);

        // Proforma does NOT lock job sheet items or count as revenue/unpaid/invoiced.
        $this->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('unpaidInvoices', 0)
            ->assertJsonPath('uninvoiced', 1);
        $this->getJson('/api/v1/dashboard/executive')->assertOk()
            ->assertJsonPath('unpaidInvoices', 0);
        $this->getJson('/api/v1/reports/revenue')->assertOk()
            ->assertJsonCount(0, 'byCurrency');

        // 2. Final Invoice bills FULL Pilotage ($1,000) + Hotel separate_line ($100 + $15 handling) - $500 Advance = $615.00!
        $finalDraft = $this->postJson('/api/v1/invoices', [
            'jobOrderId' => $jo->id,
            'type' => 'pre_departure',
            'invoiceDate' => '2026-11-05',
            'lessProformaId' => $proforma['id'],
            'lines' => [
                ['lineKind' => 'group_header', 'description' => 'PORT & AGENCY CHARGES'],
                ['jobOrderItemId' => $pilot->id],
                ['jobOrderItemId' => $hotel['id']],
            ],
        ])->assertCreated()->json('data');

        $this->assertSame('1115.00', $finalDraft['subtotal']);
        $this->assertSame('500.00', $finalDraft['advance_deduction']);
        $this->assertSame('615.00', $finalDraft['total']);
        $this->assertCount(4, $finalDraft['lines']);
        $this->assertSame('handling_fee', $finalDraft['lines'][3]['line_kind']);
        $this->assertSame('15% agent handling charges from total cost', $finalDraft['lines'][3]['description']);
        $this->assertSame('15.00', $finalDraft['lines'][3]['amount']);

        // Validation: advanceDeduction >= subtotal is refused.
        $this->putJson("/api/v1/invoices/{$finalDraft['id']}", ['advanceDeduction' => '1115.00'])
            ->assertUnprocessable()->assertJsonValidationErrors(['advanceDeduction']);

        $issuedFinal = $this->postJson("/api/v1/invoices/{$finalDraft['id']}/issue")->assertOk()->json('data');
        $this->assertSame('0001/AST.INV/XI/2026', $issuedFinal['invoice_number']);

        $finalHtml = app(InvoicePdf::class)->html(Invoice::findOrFail($finalDraft['id']));
        $this->assertStringContainsString('TB 1000-07 / BG MACDOW 5 (In &amp; Out)', $finalHtml);
        $this->assertStringContainsString('SUBTOTAL', $finalHtml);
        $this->assertStringContainsString('Less: Advance / Proforma', $finalHtml);
        $this->assertStringContainsString('GRAND TOTAL', $finalHtml);
        $this->assertStringContainsString('615.00', $finalHtml);
        $this->assertStringContainsString('15% agent handling charges from total cost', $finalHtml);
        $this->assertStringContainsString('Batam Branch, Indonesia', $finalHtml);

        // Revise preserves advance_deduction and hierarchical lines.
        $rev = $this->postJson("/api/v1/invoices/{$finalDraft['id']}/revise", ['reason' => 'Adjust note'])
            ->assertCreated()->json('data');
        $this->assertSame('500.00', $rev['advance_deduction']);
        $this->assertSame($proforma['id'], $rev['less_proforma_id']);
        $this->assertCount(4, $rev['lines']);
    }

    public function test_general_quotation_preview_and_pdf_render_live_catalog_and_bp_batam_schedule(): void
    {
        $pilot = ServiceItem::create([
            'category_id' => $this->harbourCat->id,
            'code' => 'PILOTAGE',
            'name' => 'Pilotage (Pandu)',
            'pricing_type' => ServicePricingType::FixedPlusGtMin,
            'unit' => 'trip',
            'formula_config' => ['fixed_fee' => '227.00', 'var_rate' => '0.045', 'min_per_trip' => '520.00'],
            'is_active' => true,
        ]);

        $preview = $this->getJson('/api/v1/quotation/preview?currency=USD')
            ->assertOk()->json('data');

        $this->assertSame('GENERAL QUOTATION', $preview['title']);
        $this->assertCount(3, $preview['sections']);
        $this->assertCount(8, $preview['escort_tug_tiers']);
        $this->assertSame($pilot->code, $preview['sections'][2]['items'][0]['code']);

        $pdfResponse = $this->get('/api/v1/quotation/pdf?currency=USD')->assertOk();
        $this->assertSame('application/pdf', $pdfResponse->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $pdfResponse->getContent());
    }
}
