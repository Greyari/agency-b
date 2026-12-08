<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\AuthSession;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\FollowUp;
use App\Models\Invoice;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\JobOrderItemAttachment;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Models\User;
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
 *            data demo lengkap di seluruh modul secara idempoten pada non-produksi,
 *            melewati data demo pada lingkungan produksi, serta menghasilkan
 *            metrik dashboard dan laporan keuangan yang valid.
 * ============================================================================
 */
final class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_populates_all_modules_idempotently(): void
    {
        Storage::fake(AttachmentStorage::diskName());

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(6, User::count());
        $this->assertSame(4, AuthSession::count());
        $this->assertSame(4, BankAccount::count());
        $this->assertSame(5, Client::count());
        $this->assertSame(6, AgencyVessel::count());
        $this->assertSame(9, InvoiceLineCategory::count());
        $this->assertSame(8, ServiceItem::count());
        $this->assertSame(19, ServiceItemPrice::count());
        $this->assertSame(8, JobOrder::count());
        $this->assertSame(9, FollowUp::count());
        $this->assertSame(18, JobOrderItem::count());
        $this->assertSame(2, JobOrderItemAttachment::count());
        $this->assertSame(6, Invoice::count());
        $this->assertGreaterThan(0, Activity::count());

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
        $this->assertSame(8, JobOrder::count());
        $this->assertSame(6, Invoice::count());
    }

    public function test_seeded_data_powers_dashboard_reports_and_audit_endpoints(): void
    {
        Storage::fake(AttachmentStorage::diskName());

        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'admin@agency.local')->firstOrFail();
        Passport::actingAs($admin);

        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('enquiries', 1)
            ->assertJsonPath('ongoing', 1)
            ->assertJsonPath('uninvoiced', 1)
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
            $this->assertSame(9, InvoiceLineCategory::count());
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
