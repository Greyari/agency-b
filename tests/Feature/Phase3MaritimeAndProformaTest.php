<?php

namespace Tests\Feature;

use App\Enums\ServicePricingType;
use App\Models\AgencyVessel;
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

        // Proforma does NOT lock job sheet items or count as unpaid/invoiced.
        $this->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('unpaidInvoices', 0)
            ->assertJsonPath('uninvoiced', 1);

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
        $this->assertSame($pilot->code, $preview['sections'][0]['items'][0]['code']);

        $pdfResponse = $this->get('/api/v1/quotation/pdf?currency=USD')->assertOk();
        $this->assertSame('application/pdf', $pdfResponse->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $pdfResponse->getContent());
    }

    public function test_price_quote_and_job_order_items_support_multiplier_pct_and_third_party_deduction(): void
    {
        $client = Client::create(['name' => 'ASL Shipyard Customer', 'default_currency' => 'USD']);
        $vessel = $this->postJson('/api/v1/vessels', [
            'name' => 'MV. ANCHOR ONE',
            'grt' => '1993',
            'tradeType' => 'foreign',
        ])->assertCreated()->json('data');

        $jo = $this->postJson('/api/v1/job-orders', [
            'vesselName' => $vessel['name'],
            'callType' => 'in_out',
            'ownerId' => $client->id,
            'ownerName' => $client->name,
            'status' => 'departed',
            'eta' => '2026-08-10',
            'etd' => '2026-08-20',
            'currency' => 'USD',
        ])->assertCreated()->json('data');

        $portdues = $this->postJson('/api/v1/service-items', [
            'categoryId' => $this->harbourCat->id,
            'code' => 'PORT-DUES-80',
            'name' => 'Port Dues (10 Days)',
            'pricingType' => 'gt_block_rate',
            'unit' => 'period',
            'formulaConfig' => [
                'rate_per_gt' => '0.141',
                'period_days' => 10,
                'multiplier_pct' => 80,
            ],
            'isActive' => true,
        ])->assertCreated()->json('data');
        $this->assertSame(80, $portdues['formula_config']['multiplier_pct']);

        // Override multiplierPct=50 and apply deductionAmount=40.51 on live price-quote:
        // 1 * 1,993 * 0.141 * 50% = 140.51 - 40.51 = 100.00
        $quote = $this->getJson(
            "/api/v1/service-items/{$portdues['id']}/price-quote?job_order_id={$jo['id']}&service_date=2026-08-14&days=10&multiplierPct=50&deductionAmount=40.51&deductionNote=Already+invoiced+to+ASL+Shipyard"
        )->assertOk()->json('data');
        $this->assertSame('100.00', $quote['billing_amount']);
        $this->assertStringContainsString('1 x 1,993 GR (Gross Ton) x USD 0.141 x 50% (10d)', (string) $quote['formula_text']);
        $this->assertStringContainsString('- USD 40.51 (Already invoiced to ASL Shipyard)', (string) $quote['formula_text']);

        // Store item with editable formulaParams and verify live update via PUT /job-order-items/{id}
        $created = $this->postJson("/api/v1/job-orders/{$jo['id']}/items", [
            'serviceItemId' => $portdues['id'],
            'source' => 'contract',
            'serviceDate' => '2026-08-14',
            'formulaParams' => [
                'days' => 10,
                'multiplier_pct' => 50,
                'deduction_amount' => '40.51',
                'deduction_note' => 'Already invoiced to ASL Shipyard',
            ],
        ])->assertCreated()->json('data');
        $this->assertSame('100.00', $created['billing_amount']);

        $updated = $this->putJson("/api/v1/job-order-items/{$created['id']}", [
            'formulaParams' => [
                'days' => 10,
                'multiplier_pct' => 80,
                'deduction_amount' => 0,
            ],
        ])->assertOk()->json('data');
        // 1 * 1,993 * 0.141 * 80% = 224.8104 => 224.81
        $this->assertSame('224.81', $updated['billing_amount']);
        $this->assertStringContainsString('x 80% (10d)', (string) $updated['formula_text']);
    }

    public function test_price_quote_and_ad_hoc_attach_auto_resolve_vessel_gr_from_string_fallback(): void
    {
        $vessel = AgencyVessel::create([
            'name' => 'MV STRING GR',
            'flag' => 'MY',
            'grt' => '1,676 GT',
            'grt_numeric' => null,
            'trade_type' => 'foreign',
            'is_active' => true,
        ]);

        $jo = $this->postJson('/api/v1/job-orders', [
            'vesselName' => $vessel->name,
            'callType' => 'in_out',
            'status' => 'departed',
            'currency' => 'USD',
        ])->assertCreated()->json('data');

        $portdues = ServiceItem::create([
            'category_id' => $this->harbourCat->id,
            'code' => 'PORT-DUES-FALLBACK',
            'name' => 'Port Dues (10 Days)',
            'pricing_type' => ServicePricingType::GtBlockRate,
            'unit' => 'period',
            'formula_config' => ['rate_per_gt' => '0.11', 'period_days' => 10],
            'is_active' => true,
        ]);

        // CamelCase params from RowInspectorDrawer + string GR fallback: 1 * 1676 * 0.11 = 184.36
        $quote = $this->getJson(
            "/api/v1/service-items/{$portdues->id}/price-quote?jobOrderId={$jo['id']}&serviceDate=2026-08-14"
        )->assertOk()->json('data');
        $this->assertSame('1676.00', $quote['resolved_gt']);
        $this->assertSame('184.36', $quote['billing_amount']);
        $this->assertStringContainsString('1 x 1,676 GR (Gross Ton) x USD 0.11 x 100% (10d)', (string) $quote['formula_text']);

        // Creating an ad-hoc row then attaching PORT-DUES via PUT recomputes automatically using vessel GR.
        $adHoc = $this->postJson("/api/v1/job-orders/{$jo['id']}/items", [
            'description' => 'Portdues manual placeholder',
            'categoryId' => $this->harbourCat->id,
            'source' => 'contract',
            'serviceDate' => '2026-08-14',
            'qty' => 1,
        ])->assertCreated()->json('data');
        $this->assertNull($adHoc['billing_amount']);

        $attached = $this->putJson("/api/v1/job-order-items/{$adHoc['id']}", [
            'serviceItemId' => $portdues->id,
        ])->assertOk()->json('data');
        $this->assertSame($portdues->id, $attached['service_item_id']);
        $this->assertSame('184.36', $attached['billing_amount']);
        $this->assertStringContainsString('1,676 GR (Gross Ton)', (string) $attached['formula_text']);
    }
}
