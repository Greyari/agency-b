<?php

namespace Database\Seeders;

use App\Enums\JobOrderItemSource;
use App\Enums\PriceSource;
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
use App\Services\CompanyProfile;
use App\Services\DocumentNumbers;
use App\Services\InvoiceLifecycle;
use App\Support\AttachmentStorage;
use App\Support\Audit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ============================================================================
 * Class DemoDataSeeder
 * ============================================================================
 * Deskripsi: Mengisi data demo PT. AST Maritim Nusantara yang realistis dan
 *            koheren di seluruh modul agar setiap layar SPA (Dashboard, Executive,
 *            Job Orders, Job Sheet, Clients, Reference/Catalog, Invoices,
 *            Revenue/Profit Reports, Billing Settings, Users/Sessions, dan
 *            Audit Trail) dapat langsung diuji secara menyeluruh.
 *
 * ALUR KERJA (SEEDER FLOW):
 * 1. Idempotency Guard : Lewati jika data demo (`0001/AST.JO/...` / klien demo)
 *    sudah tersedia agar eksekusi ulang `db:seed` tidak menggandakan transaksi.
 * 2. Pengaturan & Rekening : Isi profil perusahaan (`CompanyProfile`) serta
 *    rekening bank `USD`, `SGD`, dan `IDR` (1 default aktif per mata uang).
 * 3. Pengguna, Sesi & Master : Lengkapi staf tambahan + sesi perangkat, klien
 *    (`default_currency`, `payment_terms_days`), kapal, serta katalog tarif.
 * 4. Operasional & Penagihan : Buat Job Order di seluruh status (`enquiry`,
 *    `ongoing`, `departed`, `lost`), follow-up, item job sheet + lampiran PDF,
 *    serta invoice (`draft`, `sent`, `paid`, `void` + revisi) melalui
 *    `InvoiceLifecycle` agar snapshot, nomor urut, dan audit trail akurat.
 * ============================================================================
 */
class DemoDataSeeder extends Seeder
{
    // ============================================================================
    // 1. KONSTANTA PENANDA IDEMPOTEN & PDF MINI (CONSTANTS)
    // ============================================================================

    /** Nama klien penanda untuk menjaga idempotensi `DemoDataSeeder`. */
    private const DEMO_MARKER_CLIENT = 'Pacific Horizon Maritime Pte Ltd';

    /** Byte PDF minimal valid untuk berkas bukti lampiran demo. */
    private const SAMPLE_PDF_BYTES = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    // ============================================================================
    // 2. EKSEKUSI SEEDER UTAMA (ENTRY POINT)
    // ============================================================================

    /**
     * Menjalankan pengisian seluruh data demo secara atomik dan idempoten.
     */
    public function run(): void
    {
        // [Tahap 1] Hentikan lebih awal bila data demo sudah pernah diisi
        if (Client::withTrashed()->where('name', self::DEMO_MARKER_CLIENT)->exists()) {
            return;
        }

        // [Tahap 2] Bungkus seluruh proses seeding dalam satu transaksi database
        DB::transaction(function (): void {
            $users = $this->seedUsersAndSessions();
            $this->seedBillingSettings($users['admin']);
            $clients = $this->seedClients($users['ops']);
            $vessels = $this->seedVessels($users['ops']);
            $catalog = $this->seedCatalog($users['admin']);
            $this->seedOperationsAndInvoicing($users, $clients, $vessels, $catalog);
        });
    }

    // ============================================================================
    // 3. PENGGUNA, SESI & PENGATURAN PENAGIHAN (USERS, SESSIONS & BILLING)
    // ============================================================================

    /**
     * Memastikan akun operator inti tersedia, menambahkan staf tambahan (aktif &
     * non-aktif), serta membuat contoh baris `auth_sessions` untuk halaman akun/admin.
     *
     * @return array{admin: User, ops: User, finance: User, pr: User, ops2: User}
     */
    private function seedUsersAndSessions(): array
    {
        // [Tahap 1] Ambil akun standar buatan AgencySeeder
        $admin = User::where('email', 'admin@agency.local')->firstOrFail();
        $ops = User::where('email', 'ops@agency.local')->firstOrFail();
        $finance = User::where('email', 'finance@agency.local')->firstOrFail();
        $pr = User::where('email', 'pr@agency.local')->firstOrFail();

        // [Tahap 2] Tambah contoh staf aktif dan non-aktif dengan password env yang sama
        $password = (string) env('SEED_USER_PASSWORD');

        $ops2 = User::firstOrCreate(
            ['email' => 'vina.ops@agency.local'],
            [
                'name' => 'Vina Kartika',
                'role' => 'Ops',
                'password' => $password,
                'is_active' => true,
            ],
        );
        $ops2->forceFill(['phone' => '+62 812 7001 1101', 'locale' => 'id', 'last_login_at' => now()->subHours(3)])->save();

        $former = User::firstOrCreate(
            ['email' => 'hendra.former@agency.local'],
            [
                'name' => 'Hendra Wijaya',
                'role' => 'Finance',
                'password' => $password,
                'is_active' => false,
            ],
        );
        $former->forceFill(['phone' => '+62 812 7001 1199', 'locale' => 'en', 'last_login_at' => now()->subDays(45)])->save();

        // Perbarui last_login_at akun demo utama agar tabel Users terlihat hidup
        $admin->forceFill(['phone' => '+62 778 412 8801', 'locale' => 'en', 'last_login_at' => now()->subMinutes(18)])->save();
        $ops->forceFill(['phone' => '+62 778 412 8802', 'locale' => 'en', 'last_login_at' => now()->subHours(1)])->save();
        $finance->forceFill(['phone' => '+62 778 412 8803', 'locale' => 'en', 'last_login_at' => now()->subHours(2)])->save();
        $pr->forceFill(['phone' => '+62 778 412 8804', 'locale' => 'id', 'last_login_at' => now()->subHours(5)])->save();

        // [Tahap 3] Buat contoh sesi perangkat aktif & dicabut untuk tampilan Sessions
        $sessions = [
            [$admin, 'Chrome 131', 'Windows 11', '10.20.1.14', 'Internal network', now()->subMinutes(18), null, null],
            [$ops, 'Edge 131', 'Windows 11', '10.20.1.22', 'Internal network', now()->subHours(1), null, null],
            [$finance, 'Safari 18', 'macOS', '10.20.1.35', 'Internal network', now()->subHours(2), null, null],
            [$admin, 'Chrome 130', 'Android', '114.124.18.90', 'Batam, ID', now()->subDays(6), now()->subDays(5), 'logout'],
        ];

        foreach ($sessions as [$user, $browser, $platform, $ip, $location, $lastActive, $revokedAt, $reason]) {
            AuthSession::create([
                'user_id' => $user->id,
                'access_token_id' => null,
                'ip_address' => $ip,
                'user_agent' => "{$browser} on {$platform}",
                'browser' => $browser,
                'platform' => $platform,
                'location' => $location,
                'last_active_at' => $lastActive,
                'revoked_at' => $revokedAt,
                'revoked_reason' => $reason,
            ]);
        }

        Audit::record(Audit::AUTH, 'auth.login', 'User signed in', $admin, ['method' => 'password'], $admin);

        return compact('admin', 'ops', 'finance', 'pr', 'ops2');
    }

    /**
     * Mengisi profil perusahaan pencetak invoice dan rekening bank per mata uang.
     *
     * @param  User  $admin  Pengguna administrator pencatat perubahan
     */
    private function seedBillingSettings(User $admin): void
    {
        // [Tahap 1] Simpan profil perusahaan melalui CompanyProfile agar format konsisten
        $profile = app(CompanyProfile::class);
        $changes = $profile->put([
            'name' => 'PT. AST Maritim Nusantara',
            'address' => "Jl. Yos Sudarso No. 18, Batu Ampar\nBatam 29432, Kepulauan Riau, Indonesia",
            'npwp' => '01.234.567.8-215.000',
            'phone' => '+62 778 412 8890',
            'email' => 'billing@astmaritim.co.id',
        ], $admin->name);

        if ($changes !== []) {
            Audit::record(Audit::ADMIN, 'company_profile.updated', 'Company profile updated', null, ['changes' => $changes], $admin);
        }

        // [Tahap 2] Buat rekening bank USD, SGD, IDR (tepat 1 default aktif per mata uang)
        $accounts = [
            [
                'currency' => 'USD',
                'bank_name' => 'Bank Mandiri (Persero) Tbk',
                'account_name' => 'PT. AST Maritim Nusantara',
                'account_number' => '109-00-8812345-1',
                'swift_code' => 'BMRIIDJA',
                'branch' => 'Batam Nagoya Branch',
                'is_default' => true,
                'is_active' => true,
            ],
            [
                'currency' => 'USD',
                'bank_name' => 'DBS Bank Ltd',
                'account_name' => 'PT. AST Maritim Nusantara',
                'account_number' => '003-948120-5',
                'swift_code' => 'DBSSSGSG',
                'branch' => 'Marina Bay Financial Centre',
                'is_default' => false,
                'is_active' => true,
            ],
            [
                'currency' => 'SGD',
                'bank_name' => 'OCBC Bank Singapore',
                'account_name' => 'PT. AST Maritim Nusantara',
                'account_number' => '687-412098-001',
                'swift_code' => 'OCBCSGSG',
                'branch' => 'Chulia Street Main Branch',
                'is_default' => true,
                'is_active' => true,
            ],
            [
                'currency' => 'IDR',
                'bank_name' => 'Bank Central Asia (BCA)',
                'account_name' => 'PT. AST Maritim Nusantara',
                'account_number' => '061-3098811',
                'swift_code' => 'CENAIDJA',
                'branch' => 'KCU Batam Jodoh',
                'is_default' => true,
                'is_active' => true,
            ],
        ];

        foreach ($accounts as $account) {
            BankAccount::firstOrCreate(
                ['currency' => $account['currency'], 'account_number' => $account['account_number']],
                $account,
            );
        }
    }

    // ============================================================================
    // 4. MASTER KLIEN, KAPAL & KATALOG LAYANAN (CLIENTS, VESSELS & CATALOG)
    // ============================================================================

    /**
     * Membuat data master klien lintas mata uang (`USD`, `SGD`, `IDR`).
     *
     * @param  User  $ops  Pengguna pembuat data master
     * @return array<string, Client> Peta klien berdasarkan kunci pendek
     */
    private function seedClients(User $ops): array
    {
        $definitions = [
            'pacific' => [
                'name' => self::DEMO_MARKER_CLIENT,
                'legal_name' => 'Pacific Horizon Maritime Pte. Ltd.',
                'billing_address' => "10 Anson Road #24-08, International Plaza\nSingapore 079903",
                'contact_name' => 'Kenneth Tan',
                'contact_email' => 'ap@pacifichorizon.sg',
                'contact_phone' => '+65 6221 4480',
                'default_currency' => 'USD',
                'payment_terms_days' => 30,
                'is_active' => true,
            ],
            'sentosa' => [
                'name' => 'Sentosa Offshore Logistics',
                'legal_name' => 'Sentosa Offshore Logistics Pte. Ltd.',
                'billing_address' => "25 Tuas South Avenue 2\nSingapore 637120",
                'contact_name' => 'Rachel Lim',
                'contact_email' => 'finance@sentosaoffshore.sg',
                'contact_phone' => '+65 6861 9033',
                'default_currency' => 'SGD',
                'payment_terms_days' => 14,
                'is_active' => true,
            ],
            'nusantara' => [
                'name' => 'PT. Samudra Energi Nusantara',
                'legal_name' => 'PT. Samudra Energi Nusantara Tbk',
                'billing_address' => "Menara Cakrawala Lt. 12, Jl. M.H. Thamrin\nJakarta Pusat 10340, Indonesia",
                'contact_name' => 'Budi Santoso',
                'contact_email' => 'vendor.billing@samudraenergi.co.id',
                'contact_phone' => '+62 21 3983 4100',
                'default_currency' => 'IDR',
                'payment_terms_days' => 30,
                'is_active' => true,
            ],
            'orient' => [
                'name' => 'Orient Star Bulk Carriers',
                'legal_name' => 'Orient Star Bulk Carriers S.A.',
                'billing_address' => "Suite 1802, Two Exchange Square\nCentral, Hong Kong",
                'contact_name' => 'Marcus Cheung',
                'contact_email' => 'disbursements@orientstar.hk',
                'contact_phone' => '+852 2810 7721',
                'default_currency' => 'USD',
                'payment_terms_days' => 45,
                'is_active' => true,
            ],
            'legacy' => [
                'name' => 'Old Charter Marine Ltd',
                'legal_name' => 'Old Charter Marine Ltd.',
                'billing_address' => "80 Broad Street\nMonrovia, Liberia",
                'contact_name' => 'Accounts Desk',
                'contact_email' => 'accounts@oldcharter.example',
                'contact_phone' => null,
                'default_currency' => 'USD',
                'payment_terms_days' => null,
                'is_active' => false,
            ],
        ];

        $clients = [];

        foreach ($definitions as $key => $data) {
            $client = new Client($data);
            $client->created_by = $ops->name;
            $client->updated_by = $ops->name;
            $client->save();
            $clients[$key] = $client;
        }

        return $clients;
    }

    /**
     * Membuat data master kapal agensi dengan beragam bendera dan GRT.
     *
     * @param  User  $ops  Pengguna pembuat data kapal
     * @return array<string, AgencyVessel> Peta kapal berdasarkan kunci pendek
     */
    private function seedVessels(User $ops): array
    {
        $definitions = [
            'horizon' => ['name' => 'MV PACIFIC HORIZON', 'flag' => 'SG', 'grt' => '14,820', 'is_active' => true],
            'sentosa' => ['name' => 'AHTS SENTOSA VANGUARD', 'flag' => 'SG', 'grt' => '3,410', 'is_active' => true],
            'samudra' => ['name' => 'MT SAMUDRA JAYA 8', 'flag' => 'ID', 'grt' => '8,450', 'is_active' => true],
            'orient' => ['name' => 'MV ORIENT TRADER', 'flag' => 'PA', 'grt' => '32,400', 'is_active' => true],
            'barge' => ['name' => 'TB BATAM PERKASA / BG AST 28', 'flag' => 'ID', 'grt' => '253 + 2,834', 'is_active' => true],
            'neptune' => ['name' => 'MV NEPTUNE VENTURE', 'flag' => 'LR', 'grt' => '18,600', 'is_active' => true],
        ];

        $vessels = [];

        foreach ($definitions as $key => $data) {
            $vessel = new AgencyVessel($data);
            $vessel->created_by = $ops->name;
            $vessel->updated_by = $ops->name;
            $vessel->save();
            $vessels[$key] = $vessel;
        }

        return $vessels;
    }

    /**
     * Membuat item katalog layanan (`fixed_unit`, `cost_plus_percent`, `ad_hoc`)
     * beserta daftar tarif umum dan tarif khusus klien lintas mata uang.
     *
     * @param  User  $admin  Pengguna pembuat katalog
     * @return array{categories: array<string, InvoiceLineCategory>, items: array<string, ServiceItem>}
     */
    private function seedCatalog(User $admin): array
    {
        // [Tahap 1] Muat kategori standar dari InvoiceLineCategorySeeder
        $categories = InvoiceLineCategory::query()->get()->keyBy('name')->all();

        $itemDefs = [
            'agency_fee' => ['Agency Fee', 'AGENCY-FEE', ServicePricingType::FixedUnit, 'call', null],
            'ciqp' => ['Clearance In/Out CIQP', 'CIQP-CLR', ServicePricingType::FixedUnit, 'call', null],
            'port_dues' => ['Port Dues/Labuh', 'PORT-DUES', ServicePricingType::CostPlusPercent, 'call', '10.00'],
            'pilot_tug' => ['Pilotage & Tug Escort', 'PILOT-TUG', ServicePricingType::CostPlusPercent, 'movement', '12.50'],
            'visa' => ['Visa', 'IMMIG-VISA', ServicePricingType::FixedUnit, 'crew', null],
            'hotel' => ['Hotel Accomodation', 'HOTEL-ACC', ServicePricingType::CostPlusPercent, 'room-night', '10.00'],
            'hospital' => ['Hospitalization', 'HOSP-MED', ServicePricingType::CostPlusPercent, 'case', '15.00'],
            'pkka' => ['Apply PKKA', 'PKKA-PROC', ServicePricingType::AdHoc, 'permit', null],
        ];

        // [Tahap 2] Buat item katalog layanan lengkap dengan tipe harga
        $items = [];
        foreach ($itemDefs as $key => [$catName, $code, $pricingType, $unit, $feePct]) {
            $category = $categories[$catName] ?? InvoiceLineCategory::firstOrCreate(['name' => $catName]);
            $categories[$catName] = $category;

            $item = new ServiceItem([
                'category_id' => $category->id,
                'code' => $code,
                'name' => $catName === 'Visa' ? 'Crew Visa & Immigration Clearance' : $catName,
                'pricing_type' => $pricingType,
                'unit' => $unit,
                'default_fee_pct' => $feePct,
                'is_active' => true,
            ]);
            $item->created_by = $admin->name;
            $item->updated_by = $admin->name;
            $item->save();
            $items[$key] = $item;
        }

        // [Tahap 3] Isi tarif umum (client_id = null) untuk USD, SGD, dan IDR
        $validFrom = now()->startOfYear()->toDateString();
        $generalPrices = [
            ['agency_fee', 'USD', '1500.00', null, 'Standard Batam anchorage agency attendance fee'],
            ['agency_fee', 'SGD', '2000.00', null, 'Standard SGD agency attendance fee'],
            ['agency_fee', 'IDR', '22500000.00', null, 'Tarif standar keagenan kapal domestik'],
            ['ciqp', 'USD', '450.00', null, 'Inward & outward CIQP harbor clearance'],
            ['ciqp', 'SGD', '600.00', null, 'Inward & outward CIQP clearance (SGD)'],
            ['ciqp', 'IDR', '6750000.00', null, 'Pengurusan CIQP masuk & keluar pelabuhan'],
            ['visa', 'USD', '185.00', null, 'Per crew visa-on-arrival / sign-on handling'],
            ['visa', 'SGD', '250.00', null, 'Per crew visa handling (SGD)'],
            ['port_dues', 'USD', null, '10.00', 'Official port authority dues + 10% admin fee'],
            ['port_dues', 'IDR', null, '10.00', 'PNBP Labuh/Tambat + 10% fee administrasi'],
            ['pilot_tug', 'USD', null, '12.50', 'Pilot & tug boat tariff + 12.5% coordination fee'],
            ['pilot_tug', 'SGD', null, '12.50', 'Pilot & tug boat tariff + 12.5% coordination fee'],
            ['pilot_tug', 'IDR', null, '10.00', 'Pandu & tunda pelabuhan + 10% fee'],
            ['hotel', 'USD', null, '10.00', 'Crew hotel voucher reimbursement + 10%'],
            ['hospital', 'USD', null, '15.00', 'Clinic/hospital medical escort + 15%'],
        ];

        foreach ($generalPrices as [$itemKey, $currency, $unitPrice, $feePct, $notes]) {
            $price = new ServiceItemPrice([
                'service_item_id' => $items[$itemKey]->id,
                'client_id' => null,
                'currency' => $currency,
                'unit_price' => $unitPrice,
                'fee_pct' => $feePct,
                'valid_from' => $validFrom,
                'valid_to' => null,
                'notes' => $notes,
            ]);
            $price->created_by = $admin->name;
            $price->updated_by = $admin->name;
            $price->save();
        }

        // [Tahap 4] Tambahkan tarif kontrak khusus untuk Pacific Horizon & Sentosa Offshore
        $pacific = Client::where('name', 'Pacific Horizon Maritime Pte Ltd')->firstOrFail();
        $sentosa = Client::where('name', 'Sentosa Offshore Logistics')->firstOrFail();

        $clientPrices = [
            [$items['agency_fee']->id, $pacific->id, 'USD', '1350.00', null, '2026 Annual Fleet Contract Rate'],
            [$items['ciqp']->id, $pacific->id, 'USD', '400.00', null, '2026 Annual Fleet Contract Rate'],
            [$items['pilot_tug']->id, $pacific->id, 'USD', null, '8.00', 'Negotiated 8% pilotage handling fee'],
            [$items['agency_fee']->id, $sentosa->id, 'SGD', '1850.00', null, 'Offshore vessel repeat caller rate'],
        ];

        foreach ($clientPrices as [$itemId, $clientId, $currency, $unitPrice, $feePct, $notes]) {
            $price = new ServiceItemPrice([
                'service_item_id' => $itemId,
                'client_id' => $clientId,
                'currency' => $currency,
                'unit_price' => $unitPrice,
                'fee_pct' => $feePct,
                'valid_from' => $validFrom,
                'valid_to' => null,
                'notes' => $notes,
            ]);
            $price->created_by = $admin->name;
            $price->updated_by = $admin->name;
            $price->save();
        }

        return compact('categories', 'items');
    }

    // ============================================================================
    // 5. JOB ORDERS, JOB SHEET, LAMPIRAN & INVOICE (OPERATIONS & INVOICING)
    // ============================================================================

    /**
     * Membuat rangkaian Job Order di seluruh status (`enquiry`, `ongoing`,
     * `departed`, `lost`), follow-up, item job sheet, lampiran PDF, dan
     * invoice multi-status (`draft`, `sent`, `paid`, `void` + revisi).
     *
     * @param  array{admin: User, ops: User, finance: User, pr: User, ops2: User}  $users
     * @param  array<string, Client>  $clients
     * @param  array<string, AgencyVessel>  $vessels
     * @param  array{categories: array<string, InvoiceLineCategory>, items: array<string, ServiceItem>}  $catalog
     */
    private function seedOperationsAndInvoicing(array $users, array $clients, array $vessels, array $catalog): void
    {
        $nowWib = Carbon::now(DocumentNumbers::TIMEZONE);
        $twoMonthsAgo = $nowWib->copy()->subMonthsNoOverflow(2)->startOfMonth()->addDays(9);
        $lastMonth = $nowWib->copy()->subMonthNoOverflow()->startOfMonth()->addDays(11);
        $thisMonth = $nowWib->day >= 4 ? $nowWib->copy()->subDays(2) : $nowWib->copy();
        $lifecycle = app(InvoiceLifecycle::class);

        // [Tahap 1] JO #1: Departed (2 bulan lalu, USD) — Paid penuh (dengan diskon baris)
        $jo1 = $this->createJobOrder($vessels['horizon'], $clients['pacific'], $users['pr'], $users['ops'], [
            'status' => 'departed',
            'currency' => 'USD',
            'eta' => $twoMonthsAgo->copy()->subDays(2)->toDateString(),
            'etd' => $twoMonthsAgo->toDateString(),
            'ata' => $twoMonthsAgo->copy()->subDays(2)->setTime(8, 15),
            'atd' => $twoMonthsAgo->copy()->setTime(17, 40),
            'location' => 'Batam Anchorage (Batu Ampar)',
            'superintendent' => 'Capt. Hendri Gunawan',
            'notes' => 'Bunkering & crew change attendance completed smoothly.',
        ]);
        $this->addFollowUps($jo1, [
            [$twoMonthsAgo->copy()->subDays(3), 'Pre-arrival documents received; PKKA submitted to KSOP Batam.'],
            [$twoMonthsAgo, 'Vessel cleared outward CIQP and departed on schedule.'],
        ]);
        $jo1Items = $this->addItems($jo1, $catalog, $users, $twoMonthsAgo->toDateString(), [
            ['agency_fee', JobOrderItemSource::Contract, '1.000', '1350.00', null, null, '1350.00', false, PriceSource::ClientPrice, null, 'Full port agency attendance'],
            ['ciqp', JobOrderItemSource::Contract, '1.000', '400.00', null, null, '400.00', false, PriceSource::ClientPrice, null, 'Inward & outward CIQP clearance'],
            ['pilot_tug', JobOrderItemSource::Contract, '2.000', null, '2200.00', '8.00', '2376.00', false, PriceSource::ClientPrice, null, 'Pilotage & 2x tug escort (arrival/departure)'],
            ['visa', JobOrderItemSource::ByRequest, '4.000', '185.00', '480.00', null, '740.00', false, PriceSource::GeneralPrice, null, '4x on-signer crew VOA & immigration clearance'],
        ]);
        $this->attachSamplePdf($jo1Items[2], 'pilotage-tug-receipt-01.pdf', $users['finance']);
        $inv1 = $this->createDraftInvoice($jo1, 'pre_departure', $twoMonthsAgo->copy()->addDays(1)->toDateString(), $users['finance'], [
            [$jo1Items[0], 'Agency Fee — MV PACIFIC HORIZON', '1.000', '1350.00', '1350.00'],
            [$jo1Items[1], 'Clearance In/Out CIQP', '1.000', '400.00', '400.00'],
            [$jo1Items[2], 'Pilotage & Tug Escort (Arrival & Departure)', '2.000', null, '2376.00'],
            [$jo1Items[3], 'Crew Visa & Immigration (4 crew)', '4.000', '185.00', '740.00'],
            [null, 'Contract Fleet Loyalty Discount', null, null, '-150.00'],
        ], 'Paid via Mandiri USD wire.');
        $inv1 = $lifecycle->issue($inv1, $users['finance']);
        $lifecycle->markPaid($inv1, $twoMonthsAgo->copy()->addDays(10)->toDateString(), $users['finance']);

        // [Tahap 2] JO #2: Departed (bulan lalu, SGD) — Pre-departure Paid + Additional Sent (revisi R1)
        $jo2 = $this->createJobOrder($vessels['sentosa'], $clients['sentosa'], $users['ops2'], $users['ops'], [
            'status' => 'departed',
            'currency' => 'SGD',
            'eta' => $lastMonth->copy()->subDays(3)->toDateString(),
            'etd' => $lastMonth->toDateString(),
            'ata' => $lastMonth->copy()->subDays(3)->setTime(6, 30),
            'atd' => $lastMonth->copy()->setTime(19, 10),
            'location' => 'Sekupang Shipyard',
            'superintendent' => 'Daniel Koh',
            'notes' => 'Drydock mobilization + emergency crew hotel stay.',
        ]);
        $this->addFollowUps($jo2, [
            [$lastMonth->copy()->subDays(4), 'Berth window confirmed with Sekupang terminal.'],
            [$lastMonth->copy()->subDays(1), 'Additional crew hotel extension requested by master.'],
        ]);
        $jo2Items = $this->addItems($jo2, $catalog, $users, $lastMonth->toDateString(), [
            ['agency_fee', JobOrderItemSource::Contract, '1.000', '1850.00', null, null, '1850.00', false, PriceSource::ClientPrice, null, 'Offshore vessel attendance fee'],
            ['ciqp', JobOrderItemSource::Contract, '1.000', '600.00', null, null, '600.00', false, PriceSource::GeneralPrice, null, 'CIQP inward/outward clearance'],
            ['pilot_tug', JobOrderItemSource::Contract, '2.000', null, '1600.00', '12.50', '1800.00', false, PriceSource::GeneralPrice, null, 'Harbor pilotage & tug assistance'],
            ['hotel', JobOrderItemSource::ByRequest, '3.000', null, '540.00', '10.00', '620.00', true, PriceSource::Manual, 'Rounded per master-approved hotel package', '3 nights crew accommodation at Nagoya'],
        ]);
        $this->attachSamplePdf($jo2Items[3], 'hotel-voucher-sentosa.pdf', $users['pr']);
        $inv2a = $this->createDraftInvoice($jo2, 'pre_departure', $lastMonth->copy()->addDays(1)->toDateString(), $users['finance'], [
            [$jo2Items[0], 'Agency Fee — AHTS SENTOSA VANGUARD', '1.000', '1850.00', '1850.00'],
            [$jo2Items[1], 'Clearance In/Out CIQP', '1.000', '600.00', '600.00'],
        ]);
        $inv2a = $lifecycle->issue($inv2a, $users['finance']);
        $lifecycle->markPaid($inv2a, $lastMonth->copy()->addDays(8)->toDateString(), $users['finance']);

        // Invoice tambahan yang direvisi: Rev 0 menjadi void dan Rev 1 terbit (sent)
        $inv2b = $this->createDraftInvoice($jo2, 'additional', $lastMonth->copy()->addDays(3)->toDateString(), $users['finance'], [
            [$jo2Items[2], 'Pilotage & Tug Escort', '2.000', null, '1800.00'],
            [$jo2Items[3], 'Crew Hotel Accommodation (3 nights)', '3.000', null, '620.00'],
        ]);
        $inv2b = $lifecycle->issue($inv2b, $users['finance']);
        $inv2bRev1 = $lifecycle->revise($inv2b, 'Updated pilotage tug standby tariff per port receipt', $users['finance']);
        $inv2bRev1->update(['invoice_date' => $lastMonth->copy()->addDays(4)->toDateString()]);
        $lifecycle->issue($inv2bRev1, $users['finance']);

        // [Tahap 3] JO #3: Departed (bulan ini, USD) — Sent (unpaidInvoices & departedThisMonth)
        $jo3 = $this->createJobOrder($vessels['orient'], $clients['orient'], $users['pr'], $users['ops2'], [
            'status' => 'departed',
            'currency' => 'USD',
            'eta' => $thisMonth->copy()->subDays(2)->toDateString(),
            'etd' => $thisMonth->toDateString(),
            'ata' => $thisMonth->copy()->subDays(2)->setTime(9, 0),
            'atd' => $thisMonth->copy()->setTime(16, 20),
            'location' => 'Karimun Anchorage',
            'superintendent' => 'Capt. Raymond Wu',
            'notes' => 'STS transfer clearance and port dues settlement.',
        ]);
        $jo3Items = $this->addItems($jo3, $catalog, $users, $thisMonth->toDateString(), [
            ['agency_fee', JobOrderItemSource::Contract, '1.000', '1500.00', null, null, '1500.00', false, PriceSource::GeneralPrice, null, 'Karimun STS attendance fee'],
            ['port_dues', JobOrderItemSource::Contract, '1.000', null, '2800.00', '10.00', '3080.00', false, PriceSource::GeneralPrice, null, 'Official PNBP anchorage & port dues'],
            ['pkka', JobOrderItemSource::ByRequest, '1.000', null, '350.00', null, '550.00', true, PriceSource::Manual, 'Urgent weekend security clearance tariff', 'PKKA & security clearance permit'],
        ]);
        $inv3 = $this->createDraftInvoice($jo3, 'pre_departure', $thisMonth->toDateString(), $users['finance'], [
            [$jo3Items[0], 'Agency Fee — MV ORIENT TRADER', '1.000', '1500.00', '1500.00'],
            [$jo3Items[1], 'Port Dues / PNBP Labuh', '1.000', null, '3080.00'],
            [$jo3Items[2], 'Apply PKKA Security Permit', '1.000', null, '550.00'],
        ], 'Awaiting client TT remittance.');
        $lifecycle->issue($inv3, $users['finance']);

        // [Tahap 4] JO #4: Departed (bulan ini, IDR) — Draft invoice aktif (draftInvoices) + item awaiting_cost
        $jo4 = $this->createJobOrder($vessels['samudra'], $clients['nusantara'], $users['ops'], $users['ops2'], [
            'status' => 'departed',
            'currency' => 'IDR',
            'eta' => $thisMonth->copy()->subDays(2)->toDateString(),
            'etd' => $thisMonth->toDateString(),
            'ata' => $thisMonth->copy()->subDays(2)->setTime(11, 0),
            'atd' => $thisMonth->copy()->setTime(15, 0),
            'location' => 'Kabil Oil Terminal',
            'superintendent' => 'Ir. Agus Pratama',
            'notes' => 'Domestic tanker discharge; draft proforma under Finance review.',
        ]);
        $jo4Items = $this->addItems($jo4, $catalog, $users, $thisMonth->toDateString(), [
            ['agency_fee', JobOrderItemSource::Contract, '1.000', '22500000.00', null, null, '22500000.00', false, PriceSource::GeneralPrice, null, 'Keagenan kapal tanker domestik'],
            ['ciqp', JobOrderItemSource::Contract, '1.000', '6750000.00', null, null, '6750000.00', false, PriceSource::GeneralPrice, null, 'Clearance In/Out CIQP Kabil'],
            ['port_dues', JobOrderItemSource::Contract, '1.000', null, null, '10.00', null, false, PriceSource::GeneralPrice, null, 'Nota Labuh/Tambat Kabil (menunggu bukti PNBP)'],
        ]);
        $this->createDraftInvoice($jo4, 'pre_departure', $thisMonth->toDateString(), $users['finance'], [
            [$jo4Items[0], 'Agency Fee — MT SAMUDRA JAYA 8', '1.000', '22500000.00', '22500000.00'],
            [$jo4Items[1], 'Clearance In/Out CIQP Kabil', '1.000', '6750000.00', '6750000.00'],
        ], 'Draft proforma sebelum finalisasi nota PNBP.');

        // [Tahap 5] JO #5: Departed (bulan ini, USD) — Belum ditagih sama sekali (uninvoiced)
        $jo5 = $this->createJobOrder($vessels['neptune'], $clients['pacific'], $users['pr'], $users['ops'], [
            'status' => 'departed',
            'currency' => 'USD',
            'eta' => $thisMonth->copy()->subDays(1)->toDateString(),
            'etd' => $thisMonth->toDateString(),
            'ata' => $thisMonth->copy()->subDays(1)->setTime(7, 45),
            'atd' => $thisMonth->copy()->setTime(21, 15),
            'location' => 'Singapore OPL / Batam',
            'superintendent' => 'Kenneth Tan',
            'notes' => 'Departed yesterday; job sheet finalized and ready for Finance billing.',
        ]);
        $this->addItems($jo5, $catalog, $users, $thisMonth->toDateString(), [
            ['agency_fee', JobOrderItemSource::Contract, '1.000', '1350.00', null, null, '1350.00', false, PriceSource::ClientPrice, null, 'Fleet contract agency fee'],
            ['ciqp', JobOrderItemSource::Contract, '1.000', '400.00', null, null, '400.00', false, PriceSource::ClientPrice, null, 'Outward clearance CIQP'],
        ]);

        // [Tahap 6] JO #6: Ongoing (USD) — Kapal sedang sandar / operasional berjalan
        $jo6 = $this->createJobOrder($vessels['barge'], $clients['orient'], $users['ops2'], $users['ops'], [
            'status' => 'ongoing',
            'currency' => 'USD',
            'eta' => $nowWib->copy()->subDays(1)->toDateString(),
            'etd' => $nowWib->copy()->addDays(3)->toDateString(),
            'ata' => $nowWib->copy()->subDays(1)->setTime(14, 20),
            'atd' => null,
            'location' => 'Nongsa Anchorage',
            'superintendent' => 'Capt. Hendri Gunawan',
            'notes' => 'Vessel currently alongside for hull inspection & crew medical check.',
        ]);
        $this->addFollowUps($jo6, [
            [$nowWib->copy()->subDays(1), 'Tug & barge arrived at Nongsa Anchorage; inward clearance completed.'],
            [$nowWib, 'Arranged launch boat and clinic escort for 1 crew member.'],
        ]);
        $this->addItems($jo6, $catalog, $users, $nowWib->toDateString(), [
            ['agency_fee', JobOrderItemSource::Contract, '1.000', '1500.00', null, null, '1500.00', false, PriceSource::GeneralPrice, null, 'Ongoing port call agency fee'],
            ['hospital', JobOrderItemSource::ByRequest, '1.000', null, '240.00', '15.00', '276.00', false, PriceSource::GeneralPrice, null, 'Crew outpatient clinic & transport'],
        ]);

        // [Tahap 7] JO #7: Enquiry (SGD) — Prospek kedatangan minggu depan
        $jo7 = $this->createJobOrder($vessels['sentosa'], $clients['sentosa'], $users['pr'], $users['ops2'], [
            'status' => 'enquiry',
            'currency' => 'SGD',
            'eta' => $nowWib->copy()->addDays(5)->toDateString(),
            'etd' => $nowWib->copy()->addDays(9)->toDateString(),
            'ata' => null,
            'atd' => null,
            'location' => 'Batu Ampar Terminal',
            'superintendent' => 'Rachel Lim',
            'notes' => 'Client requested proforma PDA estimate prior to vessel departure from Singapore.',
        ]);
        $this->addFollowUps($jo7, [
            [$nowWib->copy()->subDays(2), 'Sent initial PDA quotation in SGD; awaiting owner confirmation.'],
            [$nowWib, 'Confirmed berth slot availability with terminal planner.'],
        ]);

        // [Tahap 8] JO #8: Lost (bulan lalu, USD) — Enquiry batal
        $jo8 = $this->createJobOrder($vessels['horizon'], $clients['legacy'], $users['pr'], $users['ops'], [
            'status' => 'lost',
            'currency' => 'USD',
            'eta' => $lastMonth->toDateString(),
            'etd' => $lastMonth->copy()->addDays(4)->toDateString(),
            'ata' => null,
            'atd' => null,
            'location' => 'Batam Anchorage',
            'superintendent' => 'Owner Chartering Desk',
            'notes' => 'Vessel diverted directly to Tanjung Pelepas; call cancelled.',
        ]);
        $this->addFollowUps($jo8, [
            [$lastMonth->copy()->subDays(2), 'Owner advised voyage rerouted to Tanjung Pelepas, call cancelled.'],
        ]);
    }

    // ============================================================================
    // 6. HELPER PEMBUATAN ENTITAS TRANSAKSIONAL (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Membuat satu Job Order beserta PIC dan snapshot nama kapal/klien.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function createJobOrder(AgencyVessel $vessel, Client $client, User $marketingPic, User $opsPic, array $attributes): JobOrder
    {
        $jobOrder = new JobOrder(array_merge([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => $vessel->name,
            'owner_id' => $client->id,
            'owner_name' => $client->name,
            'marketing_pic_id' => $marketingPic->id,
            'ops_pic_id' => $opsPic->id,
        ], $attributes));
        $jobOrder->created_by = $opsPic->name;
        $jobOrder->updated_by = $opsPic->name;
        $jobOrder->save();

        return $jobOrder;
    }

    /**
     * Menambahkan catatan follow-up bertanggal pada Job Order.
     *
     * @param  list<array{0: Carbon, 1: string}>  $entries
     */
    private function addFollowUps(JobOrder $jobOrder, array $entries): void
    {
        foreach ($entries as [$date, $note]) {
            $followUp = new FollowUp([
                'job_order_id' => $jobOrder->id,
                'follow_up_date' => $date->toDateString(),
                'note' => $note,
            ]);
            $followUp->created_by = $jobOrder->created_by;
            $followUp->save();
        }
    }

    /**
     * Menambahkan item job sheet ke sebuah Job Order.
     *
     * @param  array{categories: array<string, InvoiceLineCategory>, items: array<string, ServiceItem>}  $catalog
     * @param  array{admin: User, ops: User, finance: User, pr: User, ops2: User}  $users
     * @param  list<array{0: string, 1: JobOrderItemSource, 2: string, 3: ?string, 4: ?string, 5: ?string, 6: ?string, 7: bool, 8: PriceSource, 9: ?string, 10: string}>  $rows
     * @return list<JobOrderItem>
     */
    private function addItems(JobOrder $jobOrder, array $catalog, array $users, string $serviceDate, array $rows): array
    {
        $created = [];

        foreach ($rows as [$itemKey, $source, $qty, $unitPrice, $cost, $feePct, $billingAmount, $overridden, $priceSource, $overrideReason, $description]) {
            $serviceItem = $catalog['items'][$itemKey];
            $created[] = JobOrderItem::create([
                'job_order_id' => $jobOrder->id,
                'service_item_id' => $serviceItem->id,
                'category_id' => $serviceItem->category_id,
                'description' => $description,
                'source' => $source,
                'service_date' => $serviceDate,
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'cost' => $cost,
                'fee_pct' => $feePct,
                'billing_amount' => $billingAmount,
                'billing_overridden' => $overridden,
                'price_source' => $priceSource,
                'price_override_reason' => $overrideReason,
                'requested_by' => $source === JobOrderItemSource::ByRequest ? $users['pr']->id : $users['ops']->id,
                'created_by' => $users['ops']->id,
            ]);
        }

        return $created;
    }

    /**
     * Menyimpan file PDF contoh ke disk lampiran dan menautkannya ke item job sheet.
     */
    private function attachSamplePdf(JobOrderItem $item, string $fileName, User $uploader): void
    {
        $path = 'attachments/'.$fileName;
        AttachmentStorage::disk()->put($path, self::SAMPLE_PDF_BYTES);

        $attachment = JobOrderItemAttachment::create([
            'job_order_item_id' => $item->id,
            'file_path' => $path,
            'file_name' => $fileName,
            'mime_type' => 'application/pdf',
            'size' => strlen(self::SAMPLE_PDF_BYTES),
            'uploaded_by' => $uploader->id,
        ]);

        Audit::record(Audit::DATA, 'attachment.uploaded', 'Uploaded a job sheet attachment', $attachment, $attachment->auditProperties(), $uploader);
    }

    /**
     * Membuat draft invoice lengkap dengan baris tagihan/diskon.
     *
     * @param  list<array{0: ?JobOrderItem, 1: string, 2: ?string, 3: ?string, 4: string}>  $lines
     */
    private function createDraftInvoice(JobOrder $jobOrder, string $type, string $invoiceDate, User $author, array $lines, ?string $notes = null): Invoice
    {
        $invoice = new Invoice([
            'job_order_id' => $jobOrder->id,
            'type' => $type,
            'status' => 'draft',
            'currency' => $jobOrder->currency,
            'invoice_date' => $invoiceDate,
            'notes' => $notes,
        ]);
        $invoice->created_by = $author->name;
        $invoice->updated_by = $author->name;
        $invoice->save();

        foreach ($lines as $index => [$item, $description, $qty, $unitPrice, $amount]) {
            InvoiceLine::create([
                'invoice_id' => $invoice->id,
                'job_order_item_id' => $item?->id,
                'description' => $description,
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'amount' => $amount,
                'category_id' => $item?->category_id,
                'sort_order' => $index,
            ]);
        }

        return $invoice;
    }
}
