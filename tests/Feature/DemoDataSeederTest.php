<?php

namespace Tests\Feature;

use App\Enums\ServicePricingType;
use App\Models\AgencyVessel;
use App\Models\AuthSession;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\FollowUp;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineCategory;
use App\Models\InvoicePayment;
use App\Models\JobOrder;
use App\Models\JobOrderCrew;
use App\Models\JobOrderItem;
use App\Models\JobOrderItemAttachment;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Models\User;
use App\Services\AppSettings;
use App\Services\CompanyProfile;
use App\Support\AttachmentStorage;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * ============================================================================
 * Class DemoDataSeederTest
 * ============================================================================
 * Deskripsi: Memverifikasi bahwa `DatabaseSeeder` dan `DemoDataSeeder` mengisi
 *            data operasional nyata PT. Awak Samudera Transportasi Fase 3 & 5
 *            (tautan kapal->perusahaan `default_client_id`, status `appointed`,
 *            roster kru `job_order_crew`, `quotation_section` I/II/III, `sort_order`
 *            item job sheet, tug+barge, 4 rumus tarif maritim, FX IDR->USD,
 *            `separate_line`, diskon 5%, `proforma` + `advance_deduction`, serta
 *            cicilan `invoice_payments`) secara idempoten dan non-aktif di produksi.
 * ============================================================================
 */
final class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_populates_real_ast_phase5_modules_idempotently(): void
    {
        Storage::fake(AttachmentStorage::diskName());

        $this->seed(DatabaseSeeder::class);

        // Profil perusahaan & rekening bank resmi AST (OCBC NISP + location)
        $profile = app(AppSettings::class)->get(CompanyProfile::SETTING, []);
        $this->assertSame('PT. AWAK SAMUDERA TRANSPORTASI', $profile['name']);
        $this->assertSame('platforms@awak.co.id', $profile['email']);
        $this->assertSame('www.awak.co.id', $profile['website']);
        $this->assertDatabaseHas('bank_accounts', [
            'currency' => 'USD',
            'account_number' => '090.800.01917.7',
            'swift_code' => 'NISPIDJAXXX',
            'branch' => 'Indonesia',
            'location' => 'Indonesia',
            'is_default' => true,
        ]);
        $this->assertDatabaseHas('bank_accounts', [
            'currency' => 'IDR',
            'account_number' => '090.800.01915.1',
            'swift_code' => 'NISPIDJAXXX',
            'branch' => 'Indonesia',
            'location' => 'Indonesia',
            'is_default' => true,
        ]);

        // Entitas master & operasional Fase 3
        $this->assertSame(6, User::count());
        $this->assertSame(4, AuthSession::count());
        $this->assertSame(3, BankAccount::count());
        $this->assertSame(5, Client::count());
        $this->assertSame(8, AgencyVessel::count());
        $this->assertSame(8, AgencyVessel::whereNotNull('default_client_id')->count());
        $this->assertSame(16, InvoiceLineCategory::count());
        $this->assertSame(54, ServiceItem::count());
        $this->assertSame(12, ServiceItem::where('quotation_section', 'I')->count());
        $this->assertSame(32, ServiceItem::where('quotation_section', 'II')->count());
        $this->assertSame(10, ServiceItem::where('quotation_section', 'III')->count());
        $this->assertGreaterThanOrEqual(54, ServiceItemPrice::count());
        $this->assertSame(9, JobOrder::count());
        $this->assertSame(1, JobOrder::where('status', 'appointed')->whereNotNull('appointed_at')->count());
        $this->assertSame(10, FollowUp::count());
        $this->assertSame(8, JobOrderCrew::count());
        $this->assertGreaterThan(30, JobOrderItem::count());
        $this->assertGreaterThan(20, JobOrderItem::where('sort_order', '>', 0)->count());
        $this->assertSame(2, JobOrderItemAttachment::count());
        $this->assertSame(7, Invoice::count());
        $this->assertSame(6, InvoicePayment::count());
        $this->assertGreaterThan(0, Activity::count());

        // 4 rumus tarif maritim, tug+barge, diskon 5%, FX, handling_fee, proforma & advance_deduction
        $this->assertSame(ServicePricingType::GtBlockRate, ServiceItem::where('code', 'PORT-DUES')->firstOrFail()->pricing_type);
        $this->assertSame(ServicePricingType::GtBlockRate, ServiceItem::where('code', 'LIGHT-DUES')->firstOrFail()->pricing_type);
        $this->assertSame(ServicePricingType::FixedPlusGtMin, ServiceItem::where('code', 'PILOTAGE')->firstOrFail()->pricing_type);
        $this->assertSame(ServicePricingType::TieredGtFlat, ServiceItem::where('code', 'VTS-FEE')->firstOrFail()->pricing_type);
        $this->assertSame(ServicePricingType::TieredGtHourly, ServiceItem::where('code', 'ESCORT-TUG')->firstOrFail()->pricing_type);

        $this->assertDatabaseHas('clients', ['name' => 'JASA MERIN (MALAYSIA) SDN BHD', 'default_discount_pct' => 5.00]);
        $this->assertDatabaseHas('agency_vessels', ['name' => 'KEYFIELD JOYFUL', 'ex_vessel_name' => 'ASL VOYAGER']);
        $this->assertSame(5, JobOrder::whereNotNull('secondary_vessel_id')->count());
        $this->assertSame(2, Invoice::where('type', 'proforma')->count());
        $this->assertSame(1, Invoice::whereNotNull('less_proforma_id')->whereNotNull('advance_deduction')->count());
        $this->assertSame(2, InvoiceLine::where('line_kind', 'handling_fee')->count());
        $this->assertSame(2, JobOrderItem::where('cost_currency', 'IDR')->where('handling_fee_mode', 'separate_line')->count());

        foreach (JobOrder::STATUSES as $status) {
            $this->assertGreaterThan(0, JobOrder::where('status', $status)->count(), "Missing job order status: {$status}");
        }

        foreach (Invoice::STATUSES as $status) {
            $this->assertGreaterThan(0, Invoice::where('status', $status)->count(), "Missing invoice status: {$status}");
        }

        // Verifikasi cicilan 50%+50%, 3 termin, dan pembayaran parsial pada invoice
        $paidTwoPart = Invoice::with(['lines', 'payments'])->where('status', 'paid')->where('notes', 'like', '%50% + 50% installments%')->firstOrFail();
        $this->assertSame(2, $paidTwoPart->payments->count());
        $this->assertSame($paidTwoPart->total, $paidTwoPart->paid_amount);
        $this->assertSame('0.00', $paidTwoPart->balance_due);

        $paidThreePart = Invoice::with(['lines', 'payments'])->where('status', 'paid')->whereNotNull('less_proforma_id')->firstOrFail();
        $this->assertSame(3, $paidThreePart->payments->count());
        $this->assertSame($paidThreePart->total, $paidThreePart->paid_amount);
        $this->assertSame('0.00', $paidThreePart->balance_due);

        $partialSent = Invoice::with(['lines', 'payments'])->where('status', 'sent')->whereHas('payments')->firstOrFail();
        $this->assertSame(1, $partialSent->payments->count());
        $this->assertGreaterThan(0.0, (float) $partialSent->paid_amount);
        $this->assertGreaterThan(0.0, (float) $partialSent->balance_due);

        // Jalankan ulang untuk membuktikan idempotensi
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(6, User::count());
        $this->assertSame(5, Client::count());
        $this->assertSame(8, AgencyVessel::count());
        $this->assertSame(54, ServiceItem::count());
        $this->assertSame(9, JobOrder::count());
        $this->assertSame(8, JobOrderCrew::count());
        $this->assertSame(7, Invoice::count());
        $this->assertSame(6, InvoicePayment::count());
    }

    public function test_seeded_data_powers_dashboard_and_phase5_endpoints(): void
    {
        Storage::fake(AttachmentStorage::diskName());

        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'admin@agency.local')->firstOrFail();
        Passport::actingAs($admin);

        // enquiries=1 (Mercury 5/PB-11), appointed=1 (Yew Choon upcoming), ongoing=1 (Keyfield Joyful)
        // uninvoiced=2 (Macdow 5 hanya punya draft proforma, Yew Choon departed belum ditagih)
        // unpaidInvoices=2 (Mercury additional rev1 sent, Jasa Merin sent + partial payment)
        // draftInvoices=1 (Macdow 5 draft proforma)
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('enquiries', 1)
            ->assertJsonPath('appointed', 1)
            ->assertJsonPath('ongoing', 1)
            ->assertJsonPath('uninvoiced', 2)
            ->assertJsonPath('unpaidInvoices', 2)
            ->assertJsonPath('draftInvoices', 1);

        $vessel = AgencyVessel::where('name', 'KEYFIELD JOYFUL')->firstOrFail();
        $history = $this->getJson("/api/v1/vessels/{$vessel->id}/history")->assertOk()->json('data');
        $this->assertSame($vessel->default_client_id, $history['vessel']['default_client_id']);
        $this->assertNotEmpty($history['job_orders']);
        $this->assertGreaterThanOrEqual(2, $history['summary']['total_calls']);

        $ongoingJo = JobOrder::where('status', 'ongoing')->firstOrFail();
        $crew = $this->getJson("/api/v1/job-orders/{$ongoingJo->id}/crew")->assertOk()->json('data');
        $this->assertCount(3, $crew);

        $partialInvoice = Invoice::where('status', 'sent')->whereHas('payments')->firstOrFail();
        $payments = $this->getJson("/api/v1/invoices/{$partialInvoice->id}/payments")->assertOk()->json();
        $this->assertCount(1, $payments['data']);
        $this->assertGreaterThan(0.0, (float) $payments['meta']['paid_amount']);
        $this->assertGreaterThan(0.0, (float) $payments['meta']['balance_due']);

        $this->get('/api/v1/quotation/pdf?currency=USD')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $audit = $this->getJson('/api/v1/audit/logs')->assertOk()->json();
        $this->assertNotEmpty($audit['data']);
    }

    public function test_database_seeder_skips_demo_data_in_production(): void
    {
        $this->app['env'] = 'production';
        $saved = getenv('SEED_ADMIN_EMAIL') ?: null;
        $_SERVER['SEED_ADMIN_EMAIL'] = $_ENV['SEED_ADMIN_EMAIL'] = 'owner@astmaritim.co.id';
        putenv('SEED_ADMIN_EMAIL=owner@astmaritim.co.id');

        try {
            $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertSuccessful();

            $this->assertSame(1, User::count());
            $this->assertSame(16, InvoiceLineCategory::count());
            $this->assertSame(0, Client::count());
            $this->assertSame(0, JobOrder::count());
            $this->assertSame(0, Invoice::count());
        } finally {
            if ($saved === null) {
                unset($_SERVER['SEED_ADMIN_EMAIL'], $_ENV['SEED_ADMIN_EMAIL']);
                putenv('SEED_ADMIN_EMAIL');
            } else {
                $_SERVER['SEED_ADMIN_EMAIL'] = $_ENV['SEED_ADMIN_EMAIL'] = $saved;
                putenv("SEED_ADMIN_EMAIL={$saved}");
            }
        }
    }
}
