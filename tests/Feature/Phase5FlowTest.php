<?php

namespace Tests\Feature;

use App\Enums\ServicePricingType;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\ServiceItem;
use App\Services\AppSettings;
use App\Services\CompanyProfile;
use App\Services\InvoicePdf;
use App\Services\QuotationPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

final class Phase5FlowTest extends TestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

    private InvoiceLineCategory $agencyCat;

    private InvoiceLineCategory $crewCat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Admin');
        $this->billingSetup();
        app(AppSettings::class)->put(CompanyProfile::SETTING, [
            'name' => 'PT. Awak Samudera Transportasi',
            'tagline' => 'Marine Transport, Vessel Charter',
            'address' => "Jl. Brigjen Katamso KM 6\nBatam, Indonesia",
            'npwp' => '01.234.567.8-901.000',
            'phone' => '+62 778 391888',
            'email' => 'ops@awak.co.id',
        ]);
        $this->agencyCat = InvoiceLineCategory::create(['name' => 'Agency Fee']);
        $this->crewCat = InvoiceLineCategory::create(['name' => 'Crew Handling']);
    }

    public function test_vessel_default_company_autofills_job_order_sets_appointed_at_and_returns_vessel_history(): void
    {
        $company = Client::create([
            'name' => 'PT Pelayaran Mandiri',
            'legal_name' => 'PT Pelayaran Mandiri Tbk',
            'contact_name' => 'Capt. Hendra',
            'default_currency' => 'SGD',
        ]);

        $vessel = $this->postJson('/api/v1/vessels', [
            'name' => 'TB. HARBOUR STAR',
            'flag' => 'Indonesia',
            'grt' => '320',
            'tradeType' => 'domestic',
            'defaultClientId' => $company->id,
        ])->assertCreated()->json('data');

        $this->assertSame($company->id, $vessel['default_client_id']);
        $this->assertSame('PT Pelayaran Mandiri', $vessel['default_client']['name']);

        // Creating a Job Order by agencyVesselId auto-fills owner_id, owner_name & currency from Vessel's default company!
        $jo = $this->postJson('/api/v1/job-orders', [
            'agencyVesselId' => $vessel['id'],
            'status' => 'enquiry',
            'eta' => '2026-09-01',
        ])->assertCreated()->json('data');

        $this->assertSame($company->id, $jo['owner_id']);
        $this->assertSame('PT Pelayaran Mandiri', $jo['owner_name']);
        $this->assertSame('SGD', $jo['currency']);

        $appointed = $this->postJson("/api/v1/job-orders/{$jo['id']}/status", ['status' => 'appointed'])
            ->assertOk()->json('data');
        $this->assertSame('appointed', $appointed['status']);
        $this->assertNotNull($appointed['appointed_at']);

        // Also issue an invoice on this call and verify GET /vessels/{id}/history returns both call & invoice.
        $joModel = JobOrder::findOrFail($jo['id']);
        $item = $this->readyItem($joModel, '750.00', ['category_id' => $this->agencyCat->id, 'description' => 'Agency Attendance']);
        $this->sentInvoice($joModel, [$this->billLine($item)], ['invoiceDate' => '2026-09-02']);

        $history = $this->getJson("/api/v1/vessels/{$vessel['id']}/history")->assertOk()->json('data');
        $this->assertSame(1, $history['summary']['total_calls']);
        $this->assertSame(1, $history['summary']['total_invoices']);
        $this->assertSame('750.00', $history['invoices'][0]['total']);
    }

    public function test_crew_roster_batch_item_creation_and_item_reorder_work_together(): void
    {
        $jo = $this->jobOrderFor($this->client('Crew Charter'));

        // Bulk add crew manifest.
        $crew = $this->postJson("/api/v1/job-orders/{$jo->id}/crew", [
            'crew' => [
                ['name' => 'Ahmad Fauzi', 'roleType' => 'on_signer', 'nationality' => 'Indonesia'],
                ['name' => 'Budi Prasetyo', 'roleType' => 'on_signer', 'nationality' => 'Indonesia'],
                ['name' => 'Rudi Hartono', 'roleType' => 'off_signer', 'nationality' => 'Malaysia'],
            ],
        ])->assertCreated()->json('data');
        $this->assertCount(3, $crew);

        $visa = ServiceItem::create([
            'category_id' => $this->crewCat->id,
            'quotation_section' => 'II',
            'code' => 'VISA-ARR',
            'name' => 'Crew Visa Arrival',
            'pricing_type' => ServicePricingType::FixedUnit,
            'unit' => 'pax',
            'is_active' => true,
        ]);
        $this->price($visa, ['unit_price' => '120.00']);

        // Batch generate 3 job sheet items in 1 request by selecting crewIds.
        $created = $this->postJson("/api/v1/job-orders/{$jo->id}/items", [
            'serviceItemId' => $visa->id,
            'source' => 'contract',
            'serviceDate' => '2026-10-05',
            'crewIds' => [$crew[0]['id'], $crew[1]['id'], $crew[2]['id']],
        ])->assertCreated()->json('data');

        $this->assertCount(3, $created);
        $this->assertSame('Ahmad Fauzi', $created[0]['crew_name']);
        $this->assertSame('120.00', $created[0]['billing_amount']);
        $this->assertSame(0, $created[0]['sort_order']);
        $this->assertSame(2, $created[2]['sort_order']);

        // Reorder items (put third first).
        $reordered = $this->putJson("/api/v1/job-orders/{$jo->id}/items/reorder", [
            'orderedIds' => [$created[2]['id'], $created[0]['id'], $created[1]['id']],
        ])->assertOk()->json('data');

        $this->assertSame([$created[2]['id'], $created[0]['id'], $created[1]['id']], array_column($reordered, 'id'));
        $this->assertSame([0, 1, 2], array_column($reordered, 'sort_order'));
    }

    public function test_billing_sheet_sync_revision_diff_and_flexible_installment_payments(): void
    {
        $jo = $this->jobOrderFor($this->client('Oceanic Shipping'), 'USD');
        $i1 = $this->readyItem($jo, '1000.00', ['description' => 'Port Clearance', 'category_id' => $this->agencyCat->id, 'sort_order' => 0]);
        $i2 = $this->readyItem($jo, '500.00', ['description' => 'Launch Boat', 'category_id' => $this->agencyCat->id, 'sort_order' => 1]);

        // Sync live sheet -> creates draft invoice in 1 click.
        $synced = $this->postJson("/api/v1/job-orders/{$jo->id}/sync-billing-sheet", [
            'type' => 'pre_departure',
            'invoiceDate' => '2026-11-01',
        ])->assertCreated()->json('data');
        $this->assertSame('1500.00', $synced['total']);
        $this->assertCount(2, $synced['lines']);

        // Issue invoice, then modify job sheet (edit i2 + add i3) -> billing-diff highlights added & changed rows!
        $issued = $this->postJson("/api/v1/invoices/{$synced['id']}/issue")->assertOk()->json('data');
        $i2->update(['billing_amount' => '650.00']);
        $i3 = $this->readyItem($jo, '200.00', ['description' => 'Fresh Water', 'category_id' => $this->agencyCat->id, 'sort_order' => 2]);

        $diff = $this->getJson("/api/v1/job-orders/{$jo->id}/billing-diff")->assertOk()->json('data');
        $this->assertSame($issued['id'], $diff['base_invoice_id']);
        $this->assertSame([$i3->id], $diff['added_item_ids']);
        $this->assertSame([$i2->id], $diff['changed_item_ids']);

        // Flexible Installment Payments on issued invoice ($1,500): 50% DP + 50% final.
        $bankId = BankAccount::where('currency', 'USD')->value('id');
        $dp = $this->postJson("/api/v1/invoices/{$issued['id']}/payments", [
            'paymentDate' => '2026-11-02',
            'amount' => '750.00',
            'bankAccountId' => $bankId,
            'reference' => 'TT-DP-01',
        ])->assertCreated()->json();

        $this->assertSame('sent', $dp['invoice']['status']);
        $this->assertSame('750.00', $dp['invoice']['paid_amount']);
        $this->assertSame('750.00', $dp['invoice']['balance_due']);

        // PDF shows Paid & BALANCE DUE only when partial payment exists.
        $partialHtml = app(InvoicePdf::class)->html(Invoice::findOrFail($issued['id']));
        $this->assertStringContainsString('BALANCE DUE', $partialHtml);
        $this->assertStringContainsString('750.00', $partialHtml);

        // Overpayment rejected.
        $this->postJson("/api/v1/invoices/{$issued['id']}/payments", [
            'paymentDate' => '2026-11-05',
            'amount' => '750.01',
        ])->assertUnprocessable()->assertJsonValidationErrors(['amount']);

        // 2nd installment pays full balance -> auto transitions to paid!
        $finalPay = $this->postJson("/api/v1/invoices/{$issued['id']}/payments", [
            'paymentDate' => '2026-11-05',
            'amount' => '750.00',
            'reference' => 'TT-BAL-02',
        ])->assertCreated()->json();
        $this->assertSame('paid', $finalPay['invoice']['status']);
        $this->assertSame('1500.00', $finalPay['invoice']['paid_amount']);
        $this->assertSame('0.00', $finalPay['invoice']['balance_due']);

        // Deleting 2nd installment reverts status from paid back to sent!
        $this->deleteJson("/api/v1/invoice-payments/{$finalPay['data']['id']}")->assertNoContent();
        $this->getJson("/api/v1/invoices/{$issued['id']}")->assertOk()
            ->assertJsonPath('data.status', 'sent')
            ->assertJsonPath('data.paid_amount', '750.00')
            ->assertJsonPath('data.balance_due', '750.00');
    }

    public function test_quotation_preview_uses_explicit_service_item_quotation_sections_and_gr_wording(): void
    {
        ServiceItem::create([
            'category_id' => $this->agencyCat->id,
            'quotation_section' => 'I',
            'code' => 'SEC-ONE',
            'name' => 'Port Clearance',
            'pricing_type' => ServicePricingType::FixedUnit,
            'is_active' => true,
        ]);
        ServiceItem::create([
            'category_id' => $this->crewCat->id,
            'quotation_section' => 'II',
            'code' => 'SEC-TWO',
            'name' => 'Crew Immigration Sign-On',
            'pricing_type' => ServicePricingType::FixedUnit,
            'is_active' => true,
        ]);
        ServiceItem::create([
            'category_id' => $this->agencyCat->id,
            'quotation_section' => 'III',
            'code' => 'SEC-THREE',
            'name' => 'Fresh Water Supply',
            'pricing_type' => ServicePricingType::CostPlusPercent,
            'default_fee_pct' => '15.00',
            'is_active' => true,
        ]);

        $preview = $this->getJson('/api/v1/quotation/preview?currency=USD')->assertOk()->json('data');

        $this->assertSame('SECTION I : AGENCY SERVICES & GOVERNMENT DUES', $preview['sections'][0]['title']);
        $this->assertSame('SECTION II : CREWING FORMALITIES', $preview['sections'][1]['title']);
        $this->assertSame('SECTION III : OPTIONAL BY REQUEST', $preview['sections'][2]['title']);
        $this->assertSame('SEC-ONE', $preview['sections'][0]['items'][0]['code']);
        $this->assertSame('SEC-TWO', $preview['sections'][1]['items'][0]['code']);
        $this->assertSame('SEC-THREE', $preview['sections'][2]['items'][0]['code']);

        $html = app(QuotationPdf::class)->html('USD');
        $this->assertStringContainsString('GR (Gross Ton) Range', $html);
    }
}
