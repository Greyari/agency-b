<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineAttachment;
use App\Models\InvoiceLineCategory;
use App\Models\PortCall;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * agency:seed-demo fills the app with the sample PT. AST jobs for a walkthrough, and
 * agency:purge-demo removes them again before go-live. Neither runs on its own.
 */
class DemoDataTest extends TestCase
{
    use RefreshDatabase;

    private const SEED_CONFIRM = 'Seed DEMO data into this PRODUCTION database?';

    private const PURGE_CONFIRM = 'Permanently delete all DEMO data from this PRODUCTION database?';

    private function seedDemo(): void
    {
        $this->artisan('agency:seed-demo')->assertSuccessful();
    }

    private function demoCalls()
    {
        return PortCall::withTrashed()->where('created_by', DemoDataSeeder::MARKER);
    }

    public function test_the_database_seeder_does_not_seed_demo_data(): void
    {
        putenv('SEED_USER_PASSWORD=Seeded@Password9');
        $this->seed(DatabaseSeeder::class);
        putenv('SEED_USER_PASSWORD');

        $this->assertSame(0, PortCall::count());
        $this->assertSame(0, Invoice::count());
    }

    public function test_seed_demo_creates_the_sample_jobs(): void
    {
        $this->seedDemo();

        $this->assertSame(3, $this->demoCalls()->count());

        $macdow = Invoice::where('invoice_number', 'DEMO-0376/AST.INV/V/2026')->sole();
        $this->assertSame('IDR', $macdow->currency);
        $this->assertSame('290640220.00', $macdow->total);
        $this->assertSame(21, $macdow->lines()->count());

        $this->assertSame(2, Invoice::where('invoice_number', 'DEMO-0354/AST.INV/V/2026')->count());
        $this->assertTrue(InvoiceLineCategory::where('name', 'Clearance In/Out CIQP')->exists());
        $this->assertTrue(InvoiceLineCategory::where('name', 'Hotel Accomodation')->exists());
    }

    public function test_seed_demo_is_idempotent(): void
    {
        $this->seedDemo();
        $this->seedDemo();

        $this->assertSame(3, $this->demoCalls()->count());
        $this->assertSame(3, Client::count());
        $this->assertSame(3, AgencyVessel::count());
        $this->assertSame(1, User::where('email', 'pr@agency.local')->count());
    }

    public function test_seed_demo_creates_the_pr_account_and_prints_its_password_once(): void
    {
        $this->artisan('agency:seed-demo')
            ->expectsOutputToContain('pr@agency.local')
            ->assertSuccessful();

        $hash = User::where('email', 'pr@agency.local')->value('password');

        $this->artisan('agency:seed-demo')
            ->doesntExpectOutputToContain('Password for pr@agency.local')
            ->assertSuccessful();

        $this->assertSame($hash, User::where('email', 'pr@agency.local')->value('password'));
    }

    public function test_seed_demo_refuses_production_without_force(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('agency:seed-demo')->assertFailed();

        $this->assertSame(0, PortCall::count());
    }

    public function test_seed_demo_in_production_asks_before_writing(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('agency:seed-demo', ['--force' => true])
            ->expectsConfirmation(self::SEED_CONFIRM, 'no')
            ->assertFailed();
        $this->assertSame(0, PortCall::count());

        $this->artisan('agency:seed-demo', ['--force' => true])
            ->expectsConfirmation(self::SEED_CONFIRM, 'yes')
            ->assertSuccessful();
        $this->assertSame(3, $this->demoCalls()->count());
    }

    public function test_purge_removes_demo_data_and_keeps_real_data(): void
    {
        Storage::fake('local');
        config(['filesystems.attachments' => 'local']);
        $this->seedDemo();

        // An attachment uploaded onto demo data during the walkthrough.
        $line = InvoiceLine::whereHas('invoice', fn ($q) => $q->where('invoice_number', 'DEMO-0376/AST.INV/V/2026'))->first();
        $line->attachments()->create(['file_path' => 'attachments/demo.pdf', 'file_name' => 'demo.pdf']);
        Storage::disk('local')->put('attachments/demo.pdf', 'pdf');

        $vessel = AgencyVessel::create(['name' => 'MV REAL']);
        $real = PortCall::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'MV REAL', 'status' => 'ongoing']);
        $realInvoice = $real->openDraft('finance');

        $this->artisan('agency:purge-demo')->assertSuccessful();

        $this->assertSame(0, $this->demoCalls()->count());
        $this->assertSame(0, Invoice::withTrashed()->where('invoice_number', 'like', 'DEMO-%')->count());
        $this->assertSame(0, InvoiceLineAttachment::count());
        Storage::disk('local')->assertMissing('attachments/demo.pdf');
        $this->assertSame(0, Client::withTrashed()->where('created_by', DemoDataSeeder::MARKER)->count());

        $this->assertModelExists($real);
        $this->assertModelExists($realInvoice);
        $this->assertModelExists($vessel);
        $this->assertTrue(InvoiceLineCategory::where('name', 'Agency Fee')->exists());
        $this->assertTrue(User::where('email', 'pr@agency.local')->exists());
    }

    public function test_purge_keeps_a_demo_client_that_real_data_now_uses(): void
    {
        $this->seedDemo();
        $client = Client::where('name', 'YEW CHOON PTE LTD')->sole();
        $vessel = AgencyVessel::create(['name' => 'MV REAL']);
        PortCall::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'MV REAL', 'owner_id' => $client->id, 'status' => 'enquiry']);

        $this->artisan('agency:purge-demo')->assertSuccessful();

        $this->assertModelExists($client);
    }

    public function test_purge_dry_run_writes_nothing(): void
    {
        $this->seedDemo();

        $this->artisan('agency:purge-demo', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(3, $this->demoCalls()->count());
    }

    public function test_purge_refuses_production_without_force(): void
    {
        $this->seedDemo();
        $this->app['env'] = 'production';

        $this->artisan('agency:purge-demo')->assertFailed();

        $this->assertSame(3, $this->demoCalls()->count());
    }

    public function test_purge_in_production_asks_before_deleting(): void
    {
        $this->seedDemo();
        $this->app['env'] = 'production';

        $this->artisan('agency:purge-demo', ['--force' => true])
            ->expectsConfirmation(self::PURGE_CONFIRM, 'no')
            ->assertFailed();

        $this->assertSame(3, $this->demoCalls()->count());
    }
}
