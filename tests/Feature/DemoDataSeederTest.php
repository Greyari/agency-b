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
use App\Models\JobOrder;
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
 *            data operasional nyata PT. Awak Samudera Transportasi Fase 3
 *            (tug+barge, 4 rumus tarif maritim, FX IDR->USD, `separate_line`
 *            handling fee, diskon klien 5%, invoice `proforma` & `advance_deduction`)
 *            secara idempoten di non-produksi serta melewatinya di produksi.
 * ============================================================================
 */
final class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_populates_real_ast_phase3_modules_idempotently(): void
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
        $this->assertSame(16, InvoiceLineCategory::count());
        $this->assertSame(56, ServiceItem::count());
        $this->assertGreaterThanOrEqual(70, ServiceItemPrice::count());
        $this->assertSame(8, JobOrder::count());
        $this->assertSame(9, FollowUp::count());
        $this->assertGreaterThan(30, JobOrderItem::count());
        $this->assertSame(2, JobOrderItemAttachment::count());
        $this->assertSame(7, Invoice::count());
        $this->assertGreaterThan(0, Activity::count());

        // 4 rumus tarif maritim, tug+barge, diskon 5%, FX, handling_fee, proforma & advance_deduction
        $this->assertSame(ServicePricingType::GtBlockRate, ServiceItem::where('code', 'PORT-DUES')->firstOrFail()->pricing_type);
        $this->assertSame(ServicePricingType::GtBlockRate, ServiceItem::where('code', 'LIGHT-DUES')->firstOrFail()->pricing_type);
        $this->assertSame(ServicePricingType::FixedPlusGtMin, ServiceItem::where('code', 'PILOTAGE')->firstOrFail()->pricing_type);
        $this->assertSame(ServicePricingType::TieredGtFlat, ServiceItem::where('code', 'VTS-FEE')->firstOrFail()->pricing_type);
        $this->assertSame(ServicePricingType::TieredGtHourly, ServiceItem::where('code', 'ESCORT-TUG')->firstOrFail()->pricing_type);

        $this->assertDatabaseHas('clients', ['name' => 'JASA MERIN (MALAYSIA) SDN BHD', 'default_discount_pct' => 5.00]);
        $this->assertDatabaseHas('agency_vessels', ['name' => 'KEYFIELD JOYFUL', 'ex_vessel_name' => 'ASL VOYAGER']);
        $this->assertSame(4, JobOrder::whereNotNull('secondary_vessel_id')->count());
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

        // Jalankan ulang untuk membuktikan idempotensi
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(6, User::count());
        $this->assertSame(5, Client::count());
        $this->assertSame(8, AgencyVessel::count());
        $this->assertSame(56, ServiceItem::count());
        $this->assertSame(8, JobOrder::count());
        $this->assertSame(7, Invoice::count());
    }

    public function test_seeded_data_powers_dashboard_reports_and_audit_endpoints(): void
    {
        Storage::fake(AttachmentStorage::diskName());

        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'admin@agency.local')->firstOrFail();
        Passport::actingAs($admin);

        // uninvoiced=2 (Macdow 5 hanya punya draft proforma, Yew Choon belum ditagih)
        // unpaidInvoices=2 (Mercury additional rev1 sent, Jasa Merin sent; issued proforma Mercury tidak dihitung)
        // draftInvoices=1 (Macdow 5 draft proforma)
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('enquiries', 1)
            ->assertJsonPath('ongoing', 1)
            ->assertJsonPath('uninvoiced', 2)
            ->assertJsonPath('unpaidInvoices', 2)
            ->assertJsonPath('draftInvoices', 1);

        $exec = $this->getJson('/api/v1/dashboard/executive')->assertOk()->json();
        $this->assertSame(2, $exec['activeJobOrders']);
        $this->assertSame(2, $exec['unpaidInvoices']);
        $this->assertNotEmpty($exec['profitPerMonth']);

        $revenue = $this->getJson('/api/v1/reports/revenue')->assertOk()->json();
        $this->assertNotEmpty($revenue['byCurrency']);
        $this->assertNotEmpty($revenue['byClient']);

        $profit = $this->getJson('/api/v1/reports/profit')->assertOk()->json();
        $this->assertNotEmpty($profit['data']);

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
