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
use App\Services\DocumentNumbers;
use App\Services\InvoiceDrafts;
use App\Services\InvoiceLifecycle;
use App\Services\JobSheetPricing;
use App\Support\AttachmentStorage;
use App\Support\Audit;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ============================================================================
 * Class DemoDataSeeder
 * ============================================================================
 * Deskripsi: Mengisi data demo PT. Awak Samudera Transportasi (AST) yang
 *            merepresentasikan dokumen operasional nyata (General Quotation
 *            20.06.2025 serta invoice KEYFIELD JOYFUL, Mercury 5 towing PB-11,
 *            MV TAHA ASSAFA, TB 1000-07 / MACDOW 5, dan YEW CHOON) dengan fitur
 *            penuh Fase 3 & Fase 5: kapal terhubung ke perusahaan (`default_client_id`),
 *            status `appointed`, roster kru (`job_order_crew`), `quotation_section`
 *            I/II/III, `sort_order` item job sheet, serta cicilan fleksibel
 *            `invoice_payments` (50%+50%, 3 termin, dan parsial).
 *
 * ALUR KERJA (SEEDER FLOW):
 * 1. Idempotency Guard       : Lewati bila klien penanda `KEYFIELD OFFSHORE SDN BHD` sudah ada.
 * 2. Pengguna & Billing      : Lengkapi staf/sesi, profil `PT. AWAK SAMUDERA TRANSPORTASI`,
 *                              serta rekening OCBC NISP (`location: Indonesia`).
 * 3. Klien & Kapal Nyata     : Buat 5 klien (termasuk fax, website, default_discount_pct)
 *                              dan 8 kapal (`default_client_id`, `grt_numeric`, `loa_meters`,
 *                              `trade_type`, `ex_vessel_name`).
 * 4. Katalog Quotation I-III : Daftarkan 56 item layanan (`quotation_section` I/II/III)
 *                              termasuk `gt_block_rate`, `fixed_plus_gt_min`,
 *                              `tiered_gt_flat`, `tiered_gt_hourly`, dan `discount_pct`.
 * 5. Operasional & Invoice   : Buat 9 Job Order lintas 5 status (`enquiry`..`lost`),
 *                              roster `job_order_crew`, item terurut `sort_order`, invoice
 *                              `proforma`/`pre_departure`/`additional`, dan `invoice_payments`.
 * ============================================================================
 */
class DemoDataSeeder extends Seeder
{
    // ============================================================================
    // 1. KONSTANTA PENANDA IDEMPOTEN & PDF MINI (CONSTANTS)
    // ============================================================================

    /** Nama klien penanda untuk menjaga idempotensi `DemoDataSeeder`. */
    private const DEMO_MARKER_CLIENT = 'KEYFIELD OFFSHORE SDN BHD';

    /** Byte PDF minimal valid untuk berkas bukti lampiran demo. */
    private const SAMPLE_PDF_BYTES = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    // ============================================================================
    // 2. EKSEKUSI SEEDER UTAMA (ENTRY POINT)
    // ============================================================================

    /**
     * Menjalankan pengisian seluruh data demo AST Fase 3 secara atomik dan idempoten.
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
            $vessels = $this->seedVessels($users['ops'], $clients);
            $catalog = $this->seedCatalog($users['admin'], $clients);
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
            ['email' => 'benediktus@agency.local'],
            [
                'name' => 'Benediktus (Shipping Coord.)',
                'role' => 'Ops',
                'password' => $password,
                'is_active' => true,
            ],
        );
        $ops2->forceFill(['phone' => '+62 811 7000 878', 'locale' => 'id', 'last_login_at' => now()->subHours(3)])->save();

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

        // Perbarui metadata kontak akun demo utama agar halaman Users terlihat realistis
        $admin->forceFill(['phone' => '+62 811 7722 697', 'locale' => 'en', 'last_login_at' => now()->subMinutes(18)])->save();
        $ops->forceFill(['phone' => '+62 823 8930 9603', 'locale' => 'en', 'last_login_at' => now()->subHours(1)])->save();
        $finance->forceFill(['phone' => '+62 778 600 7249', 'locale' => 'en', 'last_login_at' => now()->subHours(2)])->save();
        $pr->forceFill(['phone' => '+62 822 8823 9930', 'locale' => 'id', 'last_login_at' => now()->subHours(5)])->save();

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
     * Mengisi profil resmi PT. Awak Samudera Transportasi dan rekening bank OCBC NISP.
     *
     * @param  User  $admin  Pengguna administrator pencatat perubahan
     */
    private function seedBillingSettings(User $admin): void
    {
        // [Tahap 1] Simpan profil resmi PT. AWAK SAMUDERA TRANSPORTASI melalui CompanyProfile
        $profileData = [
            'name' => 'PT. AWAK SAMUDERA TRANSPORTASI',
            'tagline' => 'Marine Transport, Vessel Charter, Dredging, Crew Agency',
            'address' => 'Jl. Brigjen Katamso, RT. 001/XV, Tanjung Uncang, Batu Aji, Batam, Kepulauan Riau, Indonesia.',
            'npwp' => null,
            'phone' => '+62 (778) 6007249/50',
            'fax' => '+62 (778) 6007226',
            'email' => 'platforms@awak.co.id',
            'website' => 'www.awak.co.id',
        ];

        app(AppSettings::class)->put(CompanyProfile::SETTING, $profileData, $admin->email);
        Audit::record(Audit::ADMIN, 'company_profile.updated', 'Company profile seeded for PT. AWAK SAMUDERA TRANSPORTASI', null, ['name' => $profileData['name']], $admin);

        // [Tahap 2] Rekening bank resmi OCBC NISP (USD & IDR) + rekening demo SGD
        $accounts = [
            [
                'currency' => 'USD',
                'bank_name' => 'OCBC NISP Bank (Oversea Chinese Banking Corporation)',
                'account_name' => 'PT. Awak Samudera Transportasi',
                'account_number' => '090.800.01917.7',
                'swift_code' => 'NISPIDJAXXX',
                'branch' => 'Indonesia',
                'location' => 'Indonesia',
                'is_default' => true,
                'is_active' => true,
            ],
            [
                'currency' => 'IDR',
                'bank_name' => 'OCBC NISP Bank (Oversea Chinese Banking Corporation)',
                'account_name' => 'PT. Awak Samudera Transportasi',
                'account_number' => '090.800.01915.1',
                'swift_code' => 'NISPIDJAXXX',
                'branch' => 'Indonesia',
                'location' => 'Indonesia',
                'is_default' => true,
                'is_active' => true,
            ],
            [
                'currency' => 'SGD',
                'bank_name' => 'OCBC Bank Singapore',
                'account_name' => 'PT. Awak Samudera Transportasi',
                'account_number' => '687-412098-001',
                'swift_code' => 'OCBCSGSG',
                'branch' => 'Singapore',
                'location' => 'Singapore',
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
    // 4. MASTER KLIEN, KAPAL & KATALOG QUOTATION I-III (CLIENTS, VESSELS & CATALOG)
    // ============================================================================

    /**
     * Membuat data master klien nyata lengkap dengan fax, website, dan diskon kontrak.
     *
     * @param  User  $ops  Pengguna pembuat data master
     * @return array<string, Client> Peta klien berdasarkan kunci pendek
     */
    private function seedClients(User $ops): array
    {
        $definitions = [
            'keyfield' => [
                'name' => 'KEYFIELD OFFSHORE SDN BHD',
                'legal_name' => 'KEYFIELD OFFSHORE SDN BHD',
                'billing_address' => 'B-31-02, Tower B, Pavilion Embassy, 200 Jalan Ampang, 50450 Kuala Lumpur, Malaysia.',
                'contact_name' => 'Mr. Ab Haqz Bin Ab Rahim',
                'contact_email' => 'zulhazmi@keyfieldoffshore.com',
                'contact_phone' => '+603-7972 9118 / 9117',
                'fax' => '+603-7972 9110',
                'website' => 'keyfieldoffshore.com',
                'default_currency' => 'USD',
                'default_discount_pct' => null,
                'payment_terms_days' => 30,
                'is_active' => true,
            ],
            'mercury' => [
                'name' => 'MERCURY FIVE PTE LTD',
                'legal_name' => 'MERCURY FIVE PTE LTD',
                'billing_address' => '1 Harbourfront Place Harbourfront Tower one, Unit No #13-01, Singapore 098633',
                'contact_name' => 'Mr. Masaki Yokoyama',
                'contact_email' => 'yokoyama.masaki@mail.penta-ocean.co.jp',
                'contact_phone' => '+65-9115-9128',
                'fax' => null,
                'website' => null,
                'default_currency' => 'USD',
                'default_discount_pct' => null,
                'payment_terms_days' => 30,
                'is_active' => true,
            ],
            'jasamerin' => [
                'name' => 'JASA MERIN (MALAYSIA) SDN BHD',
                'legal_name' => 'JASA MERIN (MALAYSIA) SDN BHD',
                'billing_address' => 'No. 7776 Jalan Kubang Kurus 24000 Kemaman, Terengganu Darul Iman Malaysia',
                'contact_name' => 'Mr Shaharudin Zainin',
                'contact_email' => 'accounts@jasamerin.com.my',
                'contact_phone' => '+60139494777',
                'fax' => null,
                'website' => null,
                'default_currency' => 'USD',
                'default_discount_pct' => '5.00',
                'payment_terms_days' => 30,
                'is_active' => true,
            ],
            'macdow' => [
                'name' => 'PT. McConnell Dowell Services',
                'legal_name' => 'PT. McConnell Dowell Services',
                'billing_address' => "Jl. Sei Binti, RT. 003/RW. 019\nKel. Tanjung Uncang, Kec. Batu Aji\nBatam 29424, Indonesia",
                'contact_name' => 'Account Department',
                'contact_email' => 'ap.batam@mcdowell.co.id',
                'contact_phone' => '+62 778 391 989',
                'fax' => '+62 778 391 986',
                'website' => null,
                'default_currency' => 'IDR',
                'default_discount_pct' => null,
                'payment_terms_days' => 30,
                'is_active' => true,
            ],
            'yewchoon' => [
                'name' => 'YEW CHOON PTE LTD',
                'legal_name' => 'YEW CHOON PTE LTD',
                'billing_address' => 'No 8, Pioneer Sector 1, Singapore 628420',
                'contact_name' => 'Mr. Beng Ai/Kew',
                'contact_email' => 'accounts@yewchoon.com.sg',
                'contact_phone' => '+65 6861 1808',
                'fax' => '+65 6861 1789',
                'website' => null,
                'default_currency' => 'USD',
                'default_discount_pct' => null,
                'payment_terms_days' => 14,
                'is_active' => true,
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
     * Membuat data master kapal nyata terpisah untuk tug, barge, dan vessel utama
     * lengkap dengan `default_client_id`, `grt_numeric`, `loa_meters`, `trade_type`, dan `ex_vessel_name`.
     *
     * @param  User  $ops  Pengguna pembuat data kapal
     * @param  array<string, Client>  $clients  Peta klien untuk tautan perusahaan default
     * @return array<string, AgencyVessel> Peta kapal berdasarkan kunci pendek
     */
    private function seedVessels(User $ops, array $clients): array
    {
        $definitions = [
            'keyfield' => [
                'name' => 'KEYFIELD JOYFUL',
                'flag' => 'MY',
                'grt' => '1676',
                'grt_numeric' => '1676.00',
                'loa_meters' => '65.00',
                'trade_type' => 'foreign',
                'ex_vessel_name' => 'ASL VOYAGER',
                'default_client_id' => $clients['keyfield']->id,
                'is_active' => true,
            ],
            'mercury5' => [
                'name' => 'Mercury 5',
                'flag' => 'SG',
                'grt' => '486',
                'grt_numeric' => '486.00',
                'loa_meters' => '32.00',
                'trade_type' => 'foreign',
                'ex_vessel_name' => null,
                'default_client_id' => $clients['mercury']->id,
                'is_active' => true,
            ],
            'pb11' => [
                'name' => 'PB-11',
                'flag' => 'SG',
                'grt' => '7864',
                'grt_numeric' => '7864.00',
                'loa_meters' => '91.50',
                'trade_type' => 'foreign',
                'ex_vessel_name' => null,
                'default_client_id' => $clients['mercury']->id,
                'is_active' => true,
            ],
            'taha' => [
                'name' => 'MV TAHA ASSAFA',
                'flag' => 'MY',
                'grt' => '2534',
                'grt_numeric' => '2534.00',
                'loa_meters' => '75.00',
                'trade_type' => 'foreign',
                'ex_vessel_name' => null,
                'default_client_id' => $clients['jasamerin']->id,
                'is_active' => true,
            ],
            'tb1000' => [
                'name' => 'TB 1000-07',
                'flag' => 'SG',
                'grt' => '295',
                'grt_numeric' => '295.00',
                'loa_meters' => '29.00',
                'trade_type' => 'foreign',
                'ex_vessel_name' => null,
                'default_client_id' => $clients['macdow']->id,
                'is_active' => true,
            ],
            'macdow5' => [
                'name' => 'Macdow 5',
                'flag' => 'SG',
                'grt' => '1455',
                'grt_numeric' => '1455.00',
                'loa_meters' => '60.00',
                'trade_type' => 'foreign',
                'ex_vessel_name' => null,
                'default_client_id' => $clients['macdow']->id,
                'is_active' => true,
            ],
            'yewchoon7' => [
                'name' => 'YEW CHOON 7',
                'flag' => 'SG',
                'grt' => '298',
                'grt_numeric' => '298.00',
                'loa_meters' => '30.00',
                'trade_type' => 'foreign',
                'ex_vessel_name' => null,
                'default_client_id' => $clients['yewchoon']->id,
                'is_active' => true,
            ],
            'yewchoon12' => [
                'name' => 'YEW CHOON MARINE 12',
                'flag' => 'SG',
                'grt' => '2581',
                'grt_numeric' => '2581.00',
                'loa_meters' => '76.00',
                'trade_type' => 'foreign',
                'ex_vessel_name' => null,
                'default_client_id' => $clients['yewchoon']->id,
                'is_active' => true,
            ],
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
     * Membuat seluruh katalog layanan AST dari General Quotation Bagian I, II, dan III
     * menggunakan tipe rumus maritim (`gt_block_rate`, `fixed_plus_gt_min`,
     * `tiered_gt_flat`, `tiered_gt_hourly`) serta diskon klien `discount_pct`.
     *
     * @param  User  $admin  Pengguna pembuat katalog
     * @param  array<string, Client>  $clients  Peta klien untuk tarif khusus
     * @return array{categories: array<string, InvoiceLineCategory>, items: array<string, ServiceItem>}
     */
    private function seedCatalog(User $admin, array $clients): array
    {
        // [Tahap 1] Muat seluruh kategori dari InvoiceLineCategorySeeder
        $categories = InvoiceLineCategory::query()->get()->keyBy('name')->all();

        // Format: key => [categoryName, code, name, pricingType, unit, defaultFeePct, isActive, formulaConfig, priceRows[[currency, unitPrice, feePct, notes]]]
        $catalogDefs = [
            // --- BAGIAN I: AGENCY SERVICES & GOVERNMENT DUES INCURRED ---
            'agency_fee' => [
                'Agency Fee', 'AGENCY-FEE', 'Agency Fees (Monthly / Call)', ServicePricingType::FixedUnit, 'month', null, true, null,
                [
                    ['USD', '900.00', null, 'Quotation I.1: Monthly agency fee (>30 days invoiced monthly)'],
                    ['IDR', '11000000.00', null, 'Domestic / IDR monthly agency fee rate (after discount)'],
                    ['SGD', '1250.00', null, 'SGD equivalent monthly agency fee'],
                ],
            ],
            'pkka' => [
                'Apply PKKA', 'PKKA-PROC', 'Apply PKKA (Sailing Routine Permit)', ServicePricingType::FixedUnit, 'permit', null, true, null,
                [
                    ['USD', '100.00', null, 'Quotation I.2: Foreign flag vessel, per vessel & movement (Arrival/Departure/Shifting/Sea Trial/Dahsuskim)'],
                    ['IDR', '4340000.00', null, 'PKKA routine permit rate in IDR (Shifting / Departure)'],
                ],
            ],
            'ciqp' => [
                'Clearance In/Out CIQP', 'CIQP-CLR', 'Inward/Outward CIQP Clearance', ServicePricingType::FixedUnit, 'call', null, true, null,
                [
                    ['USD', '1100.00', null, 'Quotation I.3: Incl. CIQP onboard inspection at Anchorage; 24h validity'],
                    ['IDR', '11250000.00', null, 'Outward/Inward CIQP clearance in IDR'],
                ],
            ],
            'ciqp_one' => [
                'Clearance In/Out CIQP', 'CIQP-ONE', 'Inward or Outward CIQP Clearance (One-Way)', ServicePricingType::FixedUnit, 'way', null, true, null,
                [
                    ['USD', '550.00', null, 'Single-way Inward or Outward CIQP clearance (observed on 0035 / 0063)'],
                ],
            ],
            'pilotage' => [
                'Pilotage & Tug Escort', 'PILOTAGE', 'Pilotage (Fixed US$106 + Variable US$0.037/GT, Min US$185/trip)', ServicePricingType::FixedPlusGtMin, 'trip', null, true,
                ['fixed_fee' => '106.00', 'var_rate' => '0.037', 'min_per_trip' => '185.00'],
                [
                    ['USD', '0.037', null, 'Quotation I.4: Fixed = US$106.00 + Variable = GT x US$0.037; Minimum US$185.00/trip'],
                    ['IDR', '488.00', null, 'IDR Pilotage: Fixed = IDR 1,399,200 + Variable = GT x IDR 488; Minimum IDR 2,400,000/trip'],
                ],
            ],
            'pob_prem' => [
                'Pilot On Board Premium', 'POB-PREM', 'Pilot On Board Premium (Arrival & Departure)', ServicePricingType::FixedUnit, 'call', null, true, null,
                [
                    ['USD', '500.00', null, 'Quotation I.5: Pilot On Board Premium for Arrival & Departure'],
                    ['IDR', '7750000.00', null, 'Pilot On Board Premium Arrival & Departure in IDR'],
                ],
            ],
            'pob_way' => [
                'Pilot On Board Premium', 'POB-WAY', 'Pilot On Board Premium (One-Way)', ServicePricingType::FixedUnit, 'way', null, true, null,
                [
                    ['USD', '250.00', null, 'Single-way Arrival or Departure Pilot On Board Premium'],
                    ['IDR', '3875000.00', null, 'Single-way Pilot On Board Premium in IDR'],
                ],
            ],
            'port_dues' => [
                'Port Dues/Labuh', 'PORT-DUES', 'Port Dues — Anchoring Dues (10-day block x GT x US$0.11)', ServicePricingType::GtBlockRate, 'block', null, true,
                ['period_days' => 10, 'rate_per_gt' => '0.11'],
                [
                    ['USD', '0.11', null, 'Quotation I.6a: ceil(net_anchorage_days / 10) x GT x US$0.11 x 100% per vessel; dock/shipyard days excluded'],
                    ['IDR', '1452.00', null, 'IDR Anchoring Dues: (10-day block) x GT x IDR 1,452 x 100% per vessel; dock days excluded'],
                ],
            ],
            'moor_dues' => [
                'Port Dues/Labuh', 'MOOR-DUES', 'Port Dues — Mooring/Berthage Dues (day x GT x US$0.10 x 50%)', ServicePricingType::AdHoc, 'day', null, false, null,
                [
                    ['USD', null, null, 'Quotation I.6b: Suspended since Nov 2021 pending official authority letter'],
                ],
            ],
            'escort_tug' => [
                'Pilotage & Tug Escort', 'ESCORT-TUG', 'Escort / Assist Tug (BP Batam 8-Tier GT Schedule, min 2.17h/way)', ServicePricingType::TieredGtHourly, 'movement', null, true,
                ['min_hours_per_way' => '2.17', 'tariff_currency' => 'IDR', 'default_ways' => 1],
                [
                    ['USD', null, null, 'Quotation I.7: BP Batam 8-tier GT schedule (Foreign Var IDR 120/GT, Fixed IDR 3.06M-30.93M; Domestic Var IDR 10/GT, Fixed IDR 481.5k-3.62M), min 2.17 hrs/way, converted IDR->USD'],
                ],
            ],
            'lightdues' => [
                'Lightdues & VTS', 'LIGHT-DUES', 'Lightdues / Navigation (30-day block x GT x US$0.034)', ServicePricingType::GtBlockRate, 'block', null, true,
                ['period_days' => 30, 'rate_per_gt' => '0.034'],
                [
                    ['USD', '0.034', null, 'Quotation I.8: ceil(days / 30) x GT x US$0.034'],
                    ['IDR', '503.00', null, 'IDR Lightdues: (30-day block) x GT x IDR 503'],
                ],
            ],
            'vts' => [
                'Lightdues & VTS', 'VTS-FEE', 'Vessel Traffic Service (VTS: USD 20 / 25 / 30 by GT)', ServicePricingType::TieredGtFlat, 'call', null, true,
                [
                    'tariff_currency' => 'USD',
                    'tiers' => [
                        ['min_gt' => 1, 'max_gt' => 5000, 'label' => '1 – 5,000 GT', 'foreign_rate' => '20.00', 'domestic_rate' => '295840.00'],
                        ['min_gt' => 5001, 'max_gt' => 10000, 'label' => '5,001 – 10,000 GT', 'foreign_rate' => '25.00', 'domestic_rate' => '295840.00'],
                        ['min_gt' => 10001, 'max_gt' => null, 'label' => '> 10,000 GT', 'foreign_rate' => '30.00', 'domestic_rate' => '295840.00'],
                    ],
                ],
                [
                    ['USD', null, null, 'Quotation I.9: Schedule I (1-5,000 GT) = USD 20.00; Schedule II (5,001-10,000 GT) = USD 25.00; Schedule III (>10,000 GT) = USD 30.00'],
                    ['IDR', '295840.00', null, 'IDR VTS: 1-5,000 GT = IDR 295,840.00'],
                ],
            ],
            'cargo_clr' => [
                'Cargo & Loading Permits', 'CARGO-CLR', 'Cargo Clearance (Incoming / Outgoing)', ServicePricingType::AdHoc, 'permit', null, true, null,
                [
                    ['USD', null, null, 'Quotation I.10a: By case if applicable'],
                ],
            ],
            'load_permit' => [
                'Cargo & Loading Permits', 'LOAD-PERMIT', 'Loading / Unloading Permit', ServicePricingType::AdHoc, 'permit', null, true, null,
                [
                    ['USD', null, null, 'Quotation I.10b: By case if applicable'],
                ],
            ],

            // --- BAGIAN II: CREWING FORMALITIES ---
            'covid_antigen' => [
                'Medical & Covid Test', 'COVID-ANTIGEN', 'Covid Test — Rapid Test Antigen On Board', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '30.00', null, 'Quotation II.1a: Arrange Rapid Test Antigen on board the vessel']],
            ],
            'covid_pcr_hosp' => [
                'Medical & Covid Test', 'COVID-PCR-HOSP', 'Covid Test — PCR Test On Board (From Hospital)', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '100.00', null, 'Quotation II.1b: Arrange PCR Test on board the vessel (Hospital)']],
            ],
            'covid_pcr_clinic' => [
                'Medical & Covid Test', 'COVID-PCR-CLINIC', 'Covid Test — PCR Test On Board (From Clinic)', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '50.00', null, 'Quotation II.1b: Arrange PCR Test on board the vessel (Clinic)']],
            ],
            'covid_officer' => [
                'Medical & Covid Test', 'COVID-OFFICER', 'Covid Test — Arrange Officer On Board for Test', ServicePricingType::FixedUnit, 'visit', null, true, null,
                [['USD', '70.00', null, 'Quotation II.1c: Arrange officer on board the vessel for test']],
            ],
            'hotel_quar_jkt' => [
                'Hotel Accomodation', 'HOTEL-QUAR-JKT', 'Quarantine Hotel — Jakarta (+15% handling)', ServicePricingType::CostPlusPercent, 'stay', '15.00', true, null,
                [
                    ['USD', null, '15.00', 'Quotation II.2a: 15% agent handling fee for quarantine hotel at Jakarta (see Appendix 1)'],
                    ['IDR', null, '15.00', 'Quotation II.2a: Quarantine hotel Jakarta + 15% handling'],
                ],
            ],
            'hotel_quar_btm' => [
                'Hotel Accomodation', 'HOTEL-QUAR-BTM', 'Quarantine Hotel — Batam (+15% handling)', ServicePricingType::CostPlusPercent, 'stay', '15.00', true, null,
                [
                    ['USD', null, '15.00', 'Quotation II.2b: 15% agent handling fee for quarantine hotel at Batam (see Appendix 1)'],
                    ['IDR', null, '15.00', 'Quotation II.2b: Quarantine hotel Batam + 15% handling'],
                ],
            ],
            'visa_c13' => [
                'Visa', 'VISA-C13', 'On-Signer C13 VISA Processing', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '600.00', null, 'Quotation II.3a: C13 VISA Processing']],
            ],
            'visa_c13_exp' => [
                'Visa', 'VISA-C13-EXP', 'On-Signer C13 VISA Processing (EXPRESS)', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '780.00', null, 'Quotation II.3b: C13 VISA Processing (EXPRESS)']],
            ],
            'visa_c18' => [
                'Visa', 'VISA-C18', 'On-Signer C18 VISA Processing', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '625.00', null, 'Quotation II.3c: C18 VISA Processing']],
            ],
            'visa_d17' => [
                'Visa', 'VISA-D17', 'On-Signer D17 Multiple VISA Processing', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '780.00', null, 'Quotation II.3d: D17 Multiple VISA Processing']],
            ],
            'sign_on' => [
                'Immigration', 'SIGN-ON', 'Sign-On Immigration', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '25.00', null, 'Quotation II.3e: Sign-on Immigration']],
            ],
            'jkt_escort' => [
                'Immigration', 'JKT-ESCORT', 'Arrival via Jakarta Airport (Escort)', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '90.00', null, 'Quotation II.3f: Arrival via Jakarta Airport (Escort)']],
            ],
            'jkt_meet' => [
                'Immigration', 'JKT-MEET', 'Arrival via Jakarta Airport (Meet & Greet only)', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '35.00', null, 'Quotation II.3g: Arrival via Jakarta Airport (Meet & Greet only)']],
            ],
            'epo_btm' => [
                'Immigration', 'EPO-BTM', 'Off-Signer Exit Permit Only (EPO) via Batam', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '160.00', null, 'Quotation II.4a: Exit Permit Only (EPO) for Off-Signer']],
            ],
            'epo_jkt' => [
                'Immigration', 'EPO-JKT', 'Off-Signer EPO + Immigration Escort via Jakarta', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '550.00', null, 'Quotation II.4b: EPO + Immigration Escort for Off-Signer via Jakarta']],
            ],
            'erp_retr' => [
                'Immigration', 'ERP-RETR', 'Exit Re-Entry Permit (ERP) DAHSUSKIM Retraction', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '250.00', null, 'Quotation II.4c: ERP for DAHSUSKIM retraction (crew depart with vessel)']],
            ],
            'sign_off' => [
                'Immigration', 'SIGN-OFF', 'Sign-Off Immigration', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '25.00', null, 'Quotation II.4d: Sign-off Immigration']],
            ],
            'dahsuskim_conv' => [
                'Immigration', 'DAHSUSKIM-CONV', 'SK Dahsuskim + Implementation + MERP with Conversion', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '800.00', null, 'Quotation II.5a: SK Dahsuskim + Implementation + MERP with Conversion']],
            ],
            'dahsuskim' => [
                'Immigration', 'DAHSUSKIM', 'SK Dahsuskim + Implementation + MERP', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '600.00', null, 'Quotation II.5b: SK Dahsuskim + Implementation + MERP']],
            ],
            'immig_lop' => [
                'Immigration', 'IMMIG-LOP', 'Immigration Report / Letter of Protection (LOP)', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '140.00', null, 'Quotation II.5c: Immigration Report / Letter of Protection (LOP)']],
            ],
            'shorepass' => [
                'Immigration', 'SHOREPASS', 'Shorepass (per person / 7 days)', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '15.00', null, 'Quotation II.5d: Shorepass /person /7 days']],
            ],
            'overstay' => [
                'Immigration', 'OVERSTAY', 'Overstay (per day / pax)', ServicePricingType::FixedUnit, 'day', null, true, null,
                [['USD', '75.00', null, 'Quotation II.5e: Over stay /day/pax']],
            ],
            'imta_dpkk' => [
                'Immigration', 'IMTA-DPKK', 'IMTA & DPKK (Foreign Crew on Indonesian-Flag Vessel)', ServicePricingType::FixedUnit, 'crew', null, true, null,
                [['USD', '660.00', null, 'Quotation II.6: Only applicable for Foreign crew working on Indonesian-flag vessel']],
            ],
            'trans_air_yard_4' => [
                'Crew Transportation', 'TRANS-AIR-YARD-4', 'Transport Batam Airport to Shipyard/Hotel (max. 4 pax)', ServicePricingType::FixedUnit, 'trip', null, true, null,
                [['USD', '40.00', null, 'Quotation II.7a: From Batam Airport to Shipyard / Hotel (max. 4 person)']],
            ],
            'trans_yard_air_4' => [
                'Crew Transportation', 'TRANS-YARD-AIR-4', 'Transport Shipyard/Hotel to Batam Airport (max. 4 pax)', ServicePricingType::FixedUnit, 'trip', null, true, null,
                [['USD', '40.00', null, 'Quotation II.7b: From Shipyard/Hotel to Batam Airport (max. 4 person)']],
            ],
            'trans_air_yard_4p' => [
                'Crew Transportation', 'TRANS-AIR-YARD-4P', 'Transport Batam Airport to Shipyard/Hotel (> 4 pax)', ServicePricingType::FixedUnit, 'trip', null, true, null,
                [['USD', '100.00', null, 'Quotation II.7c: From Batam Airport to Shipyard / Hotel (more than 4 person)']],
            ],
            'trans_yard_air_4p' => [
                'Crew Transportation', 'TRANS-YARD-AIR-4P', 'Transport Shipyard/Hotel to Batam Airport (> 4 pax)', ServicePricingType::FixedUnit, 'trip', null, true, null,
                [['USD', '100.00', null, 'Quotation II.7d: From Shipyard/Hotel to Batam Airport (more than 4 person)']],
            ],
            'launch_sekupang' => [
                'Crew Transportation', 'LAUNCH-SEKUPANG', 'Boat Charges to Sekupang Anchorage Area', ServicePricingType::FixedUnit, 'trip', null, true, null,
                [['USD', '100.00', null, 'Quotation II.7e: Boat charges to anchorage area (Sekupang Anchorage Area)']],
            ],
            'hospital' => [
                'Hospitalization', 'HOSP-MED', 'Crew Hospitalization / Medical Handling (+18% handling)', ServicePricingType::CostPlusPercent, 'case', '18.00', true, null,
                [
                    ['USD', null, '18.00', 'Quotation II.8: 18% agent handling fee for crew hospitalization (total bills)'],
                    ['IDR', null, '18.00', 'Quotation II.8: Crew hospitalization total bills + 18% handling'],
                ],
            ],
            'hotel_btm_incl' => [
                'Hotel Accomodation', 'HOTEL-BTM-INCL', 'Non-Quarantine Hotel Batam (incl. Transport, +15% handling)', ServicePricingType::CostPlusPercent, 'stay', '15.00', true, null,
                [
                    ['USD', null, '15.00', 'Quotation II.9: Holiday Inn, Harris Resort Waterfront, Batam City Hotel, OS Hotel Tanjung Uncang (+15% handling, incl. transport)'],
                    ['IDR', null, '15.00', 'Quotation II.9: Batam non-quarantine hotel incl. transport + 15% handling'],
                ],
            ],
            'hotel_btm_excl' => [
                'Hotel Accomodation', 'HOTEL-BTM-EXCL', 'Non-Quarantine Hotel Batam (excl. Transport, +15% handling)', ServicePricingType::CostPlusPercent, 'stay', '15.00', true, null,
                [
                    ['USD', null, '15.00', 'Quotation II.10: Marriott Hotel, Swiss-Belhotel Harbourbay, Asialink (+15% handling, excl. transport)'],
                    ['IDR', null, '15.00', 'Quotation II.10: Batam non-quarantine hotel excl. transport + 15% handling'],
                ],
            ],
            'air_ticket' => [
                'Air Ticket', 'AIR-TKT', 'Air Ticket (Jakarta - Batam, +15% handling)', ServicePricingType::CostPlusPercent, 'ticket', '15.00', true, null,
                [
                    ['USD', null, '15.00', 'Quotation II.11: 15% agent handling fee for air ticket Jakarta-Batam (total bills)'],
                    ['IDR', null, '15.00', 'Quotation II.11: Air ticket Jakarta-Batam + 15% handling'],
                ],
            ],

            // --- BAGIAN III: OPTIONAL AS PER OWNER'S REQUEST ---
            'hot_work' => [
                'Optional / By Request Permits', 'HOT-WORK', 'Hot Work Permit', ServicePricingType::AdHoc, 'permit', null, true, null,
                [['USD', null, null, 'Quotation III.1: By case / By Request']],
            ],
            'psc_insp' => [
                'Optional / By Request Permits', 'PSC-INSP', 'PSC (Port State Control) Inspection', ServicePricingType::AdHoc, 'case', null, true, null,
                [['USD', null, null, 'Quotation III.2: By case / By Request']],
            ],
            'psc_officer' => [
                'Optional / By Request Permits', 'PSC-OFFICER', 'PSC Officer Inspection', ServicePricingType::AdHoc, 'case', null, true, null,
                [['USD', null, null, 'Quotation III.3: By case / By Request']],
            ],
            'sea_trial' => [
                'Optional / By Request Permits', 'SEA-TRIAL', 'Apply Sea Trial Permit', ServicePricingType::AdHoc, 'permit', null, true, null,
                [['USD', null, null, 'Quotation III.4: By case / By Request (observed USD 800-950)']],
            ],
            'bollard_pull' => [
                'Optional / By Request Permits', 'BOLLARD-PULL', 'Apply Bollard Pull Test Permit', ServicePricingType::AdHoc, 'permit', null, true, null,
                [['USD', null, null, 'Quotation III.5: By case / By Request (observed USD 1,000)']],
            ],
            'shift_permit' => [
                'Optional / By Request Permits', 'SHIFT-PERMIT', 'Apply Shifting Permit', ServicePricingType::AdHoc, 'permit', null, true, null,
                [['USD', null, null, 'Quotation III.6: By case / By Request (observed IDR 3,875,000 / movement)']],
            ],
            'sscec_std' => [
                'Optional / By Request Permits', 'SSCEC-STD', 'Renew SSCEC (up to 10,000 GRT)', ServicePricingType::AdHoc, 'cert', null, true, null,
                [['USD', null, null, 'Quotation III.7: By case / By Request (observed USD 235; 223.25 after 5% disc.)']],
            ],
            'sscec_lg' => [
                'Optional / By Request Permits', 'SSCEC-LG', 'Renew SSCEC (Above GRT 10,000)', ServicePricingType::AdHoc, 'cert', null, true, null,
                [['USD', null, null, 'Quotation III.8: By case / By Request (observed USD 335)']],
            ],
            'drone_vid' => [
                'Optional / By Request Permits', 'DRONE-VID', 'Video by Drone (/15 minutes)', ServicePricingType::AdHoc, '15 min', null, true, null,
                [['USD', null, null, 'Quotation III.9: By case / By Request']],
            ],
            'bunker_permit' => [
                'Optional / By Request Permits', 'BUNKER-PERMIT', 'Apply Bunker Permit', ServicePricingType::AdHoc, 'permit', null, true, null,
                [['USD', null, null, 'Quotation III.10: By case / By Request (observed USD 150)']],
            ],
        ];

        // [Tahap 2] Buat item katalog lengkap dengan quotation_section I/II/III, formula_config, dan harga umum
        $sectionIIKeys = [
            'covid_antigen', 'covid_pcr_hosp', 'covid_pcr_clinic', 'covid_officer',
            'hotel_quar_jkt', 'hotel_quar_btm', 'visa_c13', 'visa_c13_exp', 'visa_c18', 'visa_d17',
            'sign_on', 'jkt_escort', 'jkt_meet', 'epo_btm', 'epo_jkt', 'erp_retr', 'sign_off',
            'dahsuskim_conv', 'dahsuskim', 'immig_lop', 'shorepass', 'overstay', 'imta_dpkk',
            'trans_air_yard_4', 'trans_yard_air_4', 'trans_air_yard_4p', 'trans_yard_air_4p',
            'launch_sekupang', 'hospital', 'hotel_btm_incl', 'hotel_btm_excl', 'air_ticket',
        ];
        $sectionIIIKeys = [
            'hot_work', 'psc_insp', 'psc_officer', 'sea_trial', 'bollard_pull',
            'shift_permit', 'sscec_std', 'sscec_lg', 'drone_vid', 'bunker_permit',
        ];
        $validFrom = '2025-06-20';
        $items = [];

        foreach ($catalogDefs as $key => [$catName, $code, $name, $pricingType, $unit, $feePct, $isActive, $formulaConfig, $priceRows]) {
            $category = $categories[$catName] ?? InvoiceLineCategory::firstOrCreate(['name' => $catName]);
            $categories[$catName] = $category;
            $quotationSection = match (true) {
                in_array($key, $sectionIIKeys, true) => 'II',
                in_array($key, $sectionIIIKeys, true) => 'III',
                default => 'I',
            };

            $item = new ServiceItem([
                'category_id' => $category->id,
                'quotation_section' => $quotationSection,
                'code' => $code,
                'name' => $name,
                'pricing_type' => $pricingType,
                'unit' => $unit,
                'default_fee_pct' => $feePct,
                'formula_config' => $formulaConfig,
                'is_active' => $isActive,
            ]);
            $item->created_by = $admin->name;
            $item->updated_by = $admin->name;
            $item->save();
            $items[$key] = $item;

            foreach ($priceRows as [$currency, $unitPrice, $rowFeePct, $notes]) {
                $price = new ServiceItemPrice([
                    'service_item_id' => $item->id,
                    'client_id' => null,
                    'currency' => $currency,
                    'unit_price' => $unitPrice,
                    'fee_pct' => $rowFeePct,
                    'discount_pct' => null,
                    'valid_from' => $validFrom,
                    'valid_to' => null,
                    'notes' => $notes,
                ]);
                $price->created_by = $admin->name;
                $price->updated_by = $admin->name;
                $price->save();
            }
        }

        // [Tahap 3] Tambahkan tarif khusus klien & discount_pct (Jasa Merin 5%, Keyfield 15%, Yew Choon)
        $clientPrices = [
            [$items['agency_fee']->id, $clients['jasamerin']->id, 'USD', '789.47', null, '5.00', 'Jasa Merin contracted monthly rate (USD 750.00 after disc. 5%)'],
            [$items['ciqp']->id, $clients['jasamerin']->id, 'USD', '1000.00', null, '5.00', 'Jasa Merin Inward/Outward CIQP (USD 950.00 after disc. 5%)'],
            [$items['pkka']->id, $clients['jasamerin']->id, 'USD', '100.00', null, '5.00', 'Jasa Merin PKKA (USD 95.00 after disc. 5%)'],
            [$items['immig_lop']->id, $clients['jasamerin']->id, 'USD', '140.00', null, '5.00', 'Jasa Merin Immigration Report / LOP (USD 133.00 after disc. 5%)'],
            [$items['hospital']->id, $clients['jasamerin']->id, 'USD', null, '15.00', null, 'Jasa Merin hospitalization 15% handling per actual invoice 0354'],
            [$items['hospital']->id, $clients['keyfield']->id, 'USD', null, '15.00', null, 'Keyfield hospitalization 15% handling per actual invoice 0035'],
            [$items['agency_fee']->id, $clients['yewchoon']->id, 'USD', '1000.00', null, null, 'Yew Choon standard proforma agency fee'],
            [$items['ciqp']->id, $clients['yewchoon']->id, 'USD', '1450.00', null, null, 'Yew Choon tug+barge CIQP clearance'],
            [$items['pkka']->id, $clients['yewchoon']->id, 'USD', '280.00', null, null, 'Yew Choon PKKA proforma rate'],
        ];

        foreach ($clientPrices as [$itemId, $clientId, $currency, $unitPrice, $feePct, $discountPct, $notes]) {
            $price = new ServiceItemPrice([
                'service_item_id' => $itemId,
                'client_id' => $clientId,
                'currency' => $currency,
                'unit_price' => $unitPrice,
                'fee_pct' => $feePct,
                'discount_pct' => $discountPct,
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
     * Membuat 9 Job Order lintas 5 status (`enquiry`, `appointed`, `ongoing`, `departed`, `lost`)
     * dengan kombinasi tug+barge, roster kru, item rumus maritim terurut `sort_order`,
     * biaya FX IDR->USD, handling fee terpisah, invoice `proforma`, potongan `advance_deduction`,
     * dan cicilan pembayaran fleksibel (`invoice_payments`).
     *
     * @param  array{admin: User, ops: User, finance: User, pr: User, ops2: User}  $users
     * @param  array<string, Client>  $clients
     * @param  array<string, AgencyVessel>  $vessels
     * @param  array{categories: array<string, InvoiceLineCategory>, items: array<string, ServiceItem>}  $catalog
     */
    private function seedOperationsAndInvoicing(array $users, array $clients, array $vessels, array $catalog): void
    {
        $nowWib = Carbon::now(DocumentNumbers::TIMEZONE);
        $twoMonthsAgo = $nowWib->copy()->subMonthsNoOverflow(2)->startOfMonth()->addDays(13);
        $lastMonth = $nowWib->copy()->subMonthNoOverflow()->startOfMonth()->addDays(10);
        $thisMonth = $nowWib->day >= 4 ? $nowWib->copy()->subDays(2) : $nowWib->copy();
        $pricing = app(JobSheetPricing::class);
        $drafts = app(InvoiceDrafts::class);
        $lifecycle = app(InvoiceLifecycle::class);
        $usdBankId = BankAccount::where('currency', 'USD')->where('is_default', true)->value('id');

        // [Tahap 1] JO #1: KEYFIELD JOYFUL (departed, 2 bulan lalu, USD) — Paid + FX Hotel separate_line + rumus maritim
        $jo1 = $this->createJobOrder($vessels['keyfield'], null, $clients['keyfield'], $users['pr'], $users['ops'], [
            'status' => 'departed',
            'currency' => 'USD',
            'call_type' => 'in_out',
            'subject' => 'KEYFIELD JOYFUL (Eks. ASL VOYAGER)',
            'eta' => $twoMonthsAgo->copy()->subDays(10)->toDateString(),
            'etd' => $twoMonthsAgo->copy()->addDays(4)->toDateString(),
            'ata' => $twoMonthsAgo->copy()->subDays(10)->setTime(8, 15),
            'atd' => $twoMonthsAgo->copy()->addDays(4)->setTime(17, 40),
            'location' => 'Batam Anchorage / ASL Shipyard',
            'superintendent' => 'Mr. Ab Haqz Bin Ab Rahim',
            'notes' => 'Ref. 0035/AST.INV/VIII/2026 — KEYFIELD JOYFUL Eks. ASL VOYAGER (Sea trials, bollard pull, bunkering, SSCEC, HALAL MUI, crew visa & hotel).',
        ]);
        $this->addFollowUps($jo1, [
            [$twoMonthsAgo->copy()->subDays(8), 'Sea trial permit & pilotage arranged; 15 dock days excluded from anchoring dues.'],
            [$twoMonthsAgo->copy()->addDays(4), 'Outward CIQP clearance completed; final disbursement invoice settled.'],
        ]);

        $jo1Port = $pricing->compute(ServicePricingType::GtBlockRate, [
            'currency' => 'USD', 'gt' => '1676', 'dock_days_excluded' => 15,
            'config' => $catalog['items']['port_dues']->formula_config,
            'params' => ['days' => 48, 'dock_days_excluded' => 15],
        ]);
        $jo1Pilot = $pricing->compute(ServicePricingType::FixedPlusGtMin, [
            'currency' => 'USD', 'gt' => '1676', 'qty' => '5.000',
            'config' => $catalog['items']['pilotage']->formula_config,
            'params' => ['trips' => 5],
        ]);
        $jo1Light = $pricing->compute(ServicePricingType::GtBlockRate, [
            'currency' => 'USD', 'gt' => '1676',
            'config' => $catalog['items']['lightdues']->formula_config,
            'params' => ['days' => 48],
        ]);
        $jo1Vts = $pricing->compute(ServicePricingType::TieredGtFlat, [
            'currency' => 'USD', 'gt' => '1676', 'trade_type' => 'foreign',
            'config' => $catalog['items']['vts']->formula_config,
        ]);
        $jo1HotelFx = $pricing->convertCost('219746800.00', 'IDR', 'USD', '14000.000000');
        $jo1HotelCalc = $pricing->compute(ServicePricingType::CostPlusPercent, [
            'currency' => 'USD', 'cost' => $jo1HotelFx, 'fee_pct' => '15.00',
            'cost_currency' => 'IDR', 'cost_original' => '219746800.00', 'exchange_rate' => '14000.000000',
        ]);

        $jo1Items = $this->addItems($jo1, $catalog, $users, $twoMonthsAgo->toDateString(), [
            ['ciqp_one', JobOrderItemSource::Contract, '1.000', '550.00', null, null, null, null, null, null, 'inline', '550.00', false, PriceSource::GeneralPrice, null, null, 0, null, null, 'Outward clearance for Customs Immigration Quarantine and Port'],
            ['agency_fee', JobOrderItemSource::Contract, '2.000', '900.00', null, null, null, null, null, null, 'inline', '1800.00', false, PriceSource::GeneralPrice, null, null, 0, null, null, "2 Months Agency Fee (21.06.2026 - 18.08.2026)\nUS$ 900.00/month"],
            ['port_dues', JobOrderItemSource::Contract, '4.000', '0.11', '480.00', null, null, null, null, null, 'inline', $jo1Port['billing_amount'], false, PriceSource::GeneralPrice, null, null, 15, ['days' => 48, 'dock_days_excluded' => 15], $jo1Port['formula_text'], 'Portdues KEYFIELD JOYFUL (01.07.2026 - 18.08.2026)'],
            ['pilotage', JobOrderItemSource::Contract, '5.000', '0.037', '810.00', null, null, null, null, null, 'inline', $jo1Pilot['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, ['trips' => 5], $jo1Pilot['formula_text'], 'Pilotage KEYFIELD JOYFUL (Sea Trial + Departure)'],
            ['pob_way', JobOrderItemSource::Contract, '5.000', '250.00', null, null, null, null, null, null, 'inline', '1250.00', false, PriceSource::GeneralPrice, null, null, 0, null, null, 'Pilot On Board Premium (2x Departure/Arrival + Departure)'],
            ['lightdues', JobOrderItemSource::Contract, '2.000', '0.034', '100.00', null, null, null, null, null, 'inline', $jo1Light['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, ['days' => 48], $jo1Light['formula_text'], 'Lightdues 01.07.2026 - 18.08.2026'],
            ['vts', JobOrderItemSource::Contract, '1.000', null, null, null, null, null, null, null, 'inline', $jo1Vts['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, ['gt' => '1676'], $jo1Vts['formula_text'], 'Vessel Traffic Service'],
            ['sea_trial', JobOrderItemSource::ByRequest, '2.000', null, '1350.00', null, null, null, null, null, 'inline', '1600.00', true, PriceSource::Manual, '2x Sea Trial Permit @ US$ 800.00', null, 0, null, null, 'Apply Sea Trial Permit (2 movements)'],
            ['bollard_pull', JobOrderItemSource::ByRequest, '1.000', null, '850.00', null, null, null, null, null, 'inline', '1000.00', true, PriceSource::Manual, 'Bollard Pull Test Permit', null, 0, null, null, 'Apply Bollard Pull Test Permit'],
            ['hotel_btm_incl', JobOrderItemSource::ByRequest, '1.000', null, $jo1HotelFx, 'IDR', '219746800.00', '14000.000000', '15.00', null, 'separate_line', $jo1HotelCalc['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, null, $jo1HotelCalc['formula_text'], 'Crew accommodation at Harris Resort Waterfront'],
            ['visa_c13', JobOrderItemSource::ByRequest, '18.000', '600.00', '9200.00', null, null, null, null, null, 'inline', '10800.00', false, PriceSource::GeneralPrice, null, 'Balai Anak Berasa (18 crew)', 0, null, null, 'Apply Telex/e-Visa C13 for foreign on-signer crew'],
        ]);
        $this->attachSamplePdf($jo1Items[9], 'harris-resort-hotel-receipt.pdf', $users['finance']);

        $inv1 = $drafts->create(
            $jo1,
            ['type' => 'pre_departure', 'invoice_date' => $twoMonthsAgo->toDateString(), 'notes' => 'Settlement per 0035/AST.INV/VIII/2026 (50% + 50% installments).'],
            array_map(fn (JobOrderItem $item) => ['jobOrderItemId' => $item->id], $jo1Items),
            $users['finance']->name,
        );
        $inv1 = $lifecycle->issue($inv1, $users['finance']);
        // Pembayaran 2 termin (50% DP + 50% pelunasan)
        $inv1Half = BigDecimal::of($inv1->load('lines')->total)->dividedBy(2, 2, RoundingMode::HalfUp);
        InvoicePayment::create([
            'invoice_id' => $inv1->id,
            'payment_date' => $twoMonthsAgo->copy()->addDays(4)->toDateString(),
            'amount' => Money::format($inv1Half),
            'bank_account_id' => $usdBankId,
            'reference' => 'TT-OCBC-KJ-50PCT-1',
            'notes' => 'First 50% installment transfer (KEYFIELD OFFSHORE).',
            'recorded_by' => $users['finance']->id,
        ]);
        $lifecycle->markPaid($inv1, $twoMonthsAgo->copy()->addDays(9)->toDateString(), $users['finance']);

        // [Tahap 2] JO #2: Mercury 5 towing PB-11 (departed, bulan lalu, USD) — Tug+Barge, Proforma + Final Paid (less_proforma_id) + Revisi Sent
        $jo2 = $this->createJobOrder($vessels['mercury5'], $vessels['pb11'], $clients['mercury'], $users['ops2'], $users['ops'], [
            'status' => 'departed',
            'currency' => 'USD',
            'call_type' => 'in',
            'subject' => 'Mercury 5 towing PB-11',
            'eta' => $lastMonth->copy()->subDays(5)->toDateString(),
            'etd' => $lastMonth->copy()->addDays(5)->toDateString(),
            'ata' => $lastMonth->copy()->subDays(5)->setTime(6, 30),
            'atd' => $lastMonth->copy()->addDays(5)->setTime(19, 10),
            'location' => 'Batam Anchorage / Shipyard',
            'superintendent' => 'Mr. Masaki Yokoyama',
            'notes' => 'Ref. 0063/AST.INV/IX/2026 — Mercury 5 (486 GT) towing PB-11 (7,864 GT).',
        ]);
        $this->addFollowUps($jo2, [
            [$lastMonth->copy()->subDays(6), 'Submitted PKKA arrival permits for Mercury 5 & PB-11; BP Batam escort tug ordered (3.17 hrs).'],
            [$lastMonth->copy()->addDays(2), 'Completed SSCEC renewal, crew sign-off (15 crew), and EPO Batam.'],
        ]);
        $this->addCrew($jo2, [
            ['Gaturian Jojelabie Pabilada', 'off_signer', 'Philippines', 'P4829104B', 'Master / Off-signer via Batam'],
            ['Saren Melvin Francisco', 'off_signer', 'Philippines', 'P5192837A', 'Chief Engineer / EPO Batam'],
            ['Rizaldy Santos Cruz', 'off_signer', 'Philippines', 'P6031942C', 'Bosun / EPO Batam'],
        ]);

        $jo2PortTug = $pricing->compute(ServicePricingType::GtBlockRate, [
            'currency' => 'USD', 'gt' => '486',
            'config' => $catalog['items']['port_dues']->formula_config,
            'params' => ['days' => 31],
        ]);
        $jo2Pilot = $pricing->compute(ServicePricingType::FixedPlusGtMin, [
            'currency' => 'USD', 'gt' => '8350', 'qty' => '1.000',
            'config' => $catalog['items']['pilotage']->formula_config,
            'params' => ['trips' => 1, 'gt' => '8350'],
        ]);
        $jo2Escort = $pricing->compute(ServicePricingType::TieredGtHourly, [
            'currency' => 'USD', 'gt' => '7864', 'trade_type' => 'foreign', 'exchange_rate' => '14000',
            'config' => $catalog['items']['escort_tug']->formula_config,
            'params' => ['gt' => '7864', 'hours' => '3.17', 'ways' => '1', 'exchange_rate' => '14000'],
        ]);

        $jo2Items = $this->addItems($jo2, $catalog, $users, $lastMonth->toDateString(), [
            ['ciqp_one', JobOrderItemSource::Contract, '1.000', '550.00', null, null, null, null, null, null, 'inline', '550.00', false, PriceSource::GeneralPrice, null, null, 0, null, null, 'Inward clearance for Customs Immigration Quarantine and Port'],
            ['agency_fee', JobOrderItemSource::Contract, '1.000', '900.00', null, null, null, null, null, null, 'inline', '900.00', false, PriceSource::GeneralPrice, null, null, 0, null, null, 'Agency Fee — Mercury 5 towing PB-11'],
            ['port_dues', JobOrderItemSource::Contract, '4.000', '0.11', '190.00', null, null, null, null, null, 'inline', $jo2PortTug['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, ['days' => 31, 'gt' => '486'], $jo2PortTug['formula_text'], 'Portdues Mercury 5 (06.08.2026 - 05.09.2026)'],
            ['pilotage', JobOrderItemSource::Contract, '1.000', '0.037', '360.00', null, null, null, null, null, 'inline', $jo2Pilot['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, ['trips' => 1, 'gt' => '8350'], $jo2Pilot['formula_text'], 'Pilotage Arrival (Mercury 5 + PB-11 combined 8,350 GT)'],
            ['escort_tug', JobOrderItemSource::Contract, '3.170', null, '1680.00', 'IDR', '26549637.60', '14000.000000', null, null, 'inline', $jo2Escort['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, ['gt' => '7864', 'hours' => '3.17', 'exchange_rate' => '14000'], $jo2Escort['formula_text'], 'Escort Tug Arrival (PB-11 7,864 GT, 3.17 hrs BP Batam)'],
            ['pob_way', JobOrderItemSource::Contract, '1.000', '250.00', null, null, null, null, null, null, 'inline', '250.00', false, PriceSource::GeneralPrice, null, null, 0, null, null, 'Pilot On Board Premium for arrival'],
            ['sscec_std', JobOrderItemSource::ByRequest, '2.000', null, '400.00', null, null, null, null, null, 'inline', '470.00', true, PriceSource::Manual, '2 vessels @ US$ 235.00', null, 0, null, null, 'Apply SSCEC for Mercury 5 & PB-11'],
            ['sign_off', JobOrderItemSource::ByRequest, '15.000', '25.00', null, null, null, null, null, null, 'inline', '375.00', false, PriceSource::GeneralPrice, null, 'Gaturian Jojelabie Pabilada (15 crew)', 0, null, null, 'Sign off at Crew Passport (15 crew)'],
            ['epo_btm', JobOrderItemSource::ByRequest, '3.000', '160.00', null, null, null, null, null, null, 'inline', '480.00', false, PriceSource::GeneralPrice, null, 'Saren Melvin Francisco (3 crew)', 0, null, null, 'Apply E.P.O (Exit Permit Only) via Batam (3 crew)'],
        ]);
        $this->attachSamplePdf($jo2Items[4], 'bp-batam-escort-tug-receipt.pdf', $users['finance']);

        // Proforma awal sebelum kedatangan (tidak mengunci penagihan final & tidak membakar nomor AST.INV)
        $proforma2 = $drafts->create(
            $jo2,
            ['type' => 'proforma', 'invoice_date' => $lastMonth->copy()->subDays(5)->toDateString(), 'notes' => '50% arrival / 50% pre-departure proforma estimate.'],
            [
                ['jobOrderItemId' => $jo2Items[0]->id],
                ['jobOrderItemId' => $jo2Items[1]->id],
                ['jobOrderItemId' => $jo2Items[3]->id],
                ['jobOrderItemId' => $jo2Items[4]->id],
                ['jobOrderItemId' => $jo2Items[5]->id],
            ],
            $users['finance']->name,
        );
        $proforma2 = $lifecycle->issue($proforma2, $users['finance']);

        // Invoice final pre_departure (paid) dengan potongan advance_deduction dari proforma
        $inv2a = $drafts->create(
            $jo2,
            [
                'type' => 'pre_departure',
                'invoice_date' => $lastMonth->toDateString(),
                'less_proforma_id' => $proforma2->id,
                'advance_deduction' => '2000.00',
                'notes' => 'Ref. 0063/AST.INV/IX/2026 arrival & port dues (less 50% upfront proforma advance).',
            ],
            array_map(fn (JobOrderItem $item) => ['jobOrderItemId' => $item->id], array_slice($jo2Items, 0, 6)),
            $users['finance']->name,
        );
        $inv2a = $lifecycle->issue($inv2a, $users['finance']);
        // Pembayaran 3 termin (40% + 35% + sisa 25% pelunasan)
        $inv2aTotal = BigDecimal::of($inv2a->load('lines')->total);
        $inv2aPart1 = $inv2aTotal->multipliedBy('0.40')->toScale(2, RoundingMode::HalfUp);
        $inv2aPart2 = $inv2aTotal->multipliedBy('0.35')->toScale(2, RoundingMode::HalfUp);
        InvoicePayment::create([
            'invoice_id' => $inv2a->id,
            'payment_date' => $lastMonth->copy()->addDays(2)->toDateString(),
            'amount' => Money::format($inv2aPart1),
            'bank_account_id' => $usdBankId,
            'reference' => 'TT-OCBC-M5-PART1',
            'notes' => 'Installment 1 of 3 (40% arrival advance).',
            'recorded_by' => $users['finance']->id,
        ]);
        InvoicePayment::create([
            'invoice_id' => $inv2a->id,
            'payment_date' => $lastMonth->copy()->addDays(5)->toDateString(),
            'amount' => Money::format($inv2aPart2),
            'bank_account_id' => $usdBankId,
            'reference' => 'TT-OCBC-M5-PART2',
            'notes' => 'Installment 2 of 3 (35% interim disbursement).',
            'recorded_by' => $users['finance']->id,
        ]);
        $lifecycle->markPaid($inv2a, $lastMonth->copy()->addDays(8)->toDateString(), $users['finance']);

        // Invoice tambahan yang direvisi: Rev 0 menjadi void dan Rev 1 terbit (sent)
        $inv2b = $drafts->create(
            $jo2,
            ['type' => 'additional', 'invoice_date' => $lastMonth->copy()->addDays(5)->toDateString(), 'notes' => 'Additional crew & SSCEC disbursement.'],
            array_map(fn (JobOrderItem $item) => ['jobOrderItemId' => $item->id], array_slice($jo2Items, 6, 3)),
            $users['finance']->name,
        );
        $inv2b = $lifecycle->issue($inv2b, $users['finance']);
        $inv2bRev1 = $lifecycle->revise($inv2b, 'Adjusted SSCEC & crew EPO schedule per master confirmation', $users['finance']);
        $inv2bRev1->update(['invoice_date' => $lastMonth->copy()->addDays(6)->toDateString()]);
        $lifecycle->issue($inv2bRev1, $users['finance']);

        // [Tahap 3] JO #3: MV TAHA ASSAFA (departed, bulan ini, USD) — Sent + diskon 5% + FX hospital separate_line
        $jo3 = $this->createJobOrder($vessels['taha'], null, $clients['jasamerin'], $users['pr'], $users['ops2'], [
            'status' => 'departed',
            'currency' => 'USD',
            'call_type' => 'in_out',
            'subject' => 'MV TAHA ASSAFA',
            'eta' => $thisMonth->copy()->subDays(2)->toDateString(),
            'etd' => $thisMonth->toDateString(),
            'ata' => $thisMonth->copy()->subDays(2)->setTime(9, 0),
            'atd' => $thisMonth->copy()->setTime(16, 20),
            'location' => 'Batam Shipyard / Anchorage',
            'superintendent' => 'Mr Shaharudin Zainin',
            'notes' => 'Ref. 0354/AST.INV/V/2026 — MV TAHA ASSAFA (5-month stay, 5% contract discount applied).',
        ]);

        $jo3Port = $pricing->compute(ServicePricingType::GtBlockRate, [
            'currency' => 'USD', 'gt' => '2534', 'dock_days_excluded' => 34,
            'config' => $catalog['items']['port_dues']->formula_config,
            'params' => ['days' => 150, 'dock_days_excluded' => 34],
        ]);
        $jo3Pilot = $pricing->compute(ServicePricingType::FixedPlusGtMin, [
            'currency' => 'USD', 'gt' => '2534', 'qty' => '2.000',
            'config' => $catalog['items']['pilotage']->formula_config,
            'params' => ['trips' => 2],
        ]);
        $jo3Light = $pricing->compute(ServicePricingType::GtBlockRate, [
            'currency' => 'USD', 'gt' => '2534',
            'config' => $catalog['items']['lightdues']->formula_config,
            'params' => ['days' => 129],
        ]);
        $jo3HospFx = $pricing->convertCost('6720000.00', 'IDR', 'USD', '14000.000000');
        $jo3HospCalc = $pricing->compute(ServicePricingType::CostPlusPercent, [
            'currency' => 'USD', 'cost' => $jo3HospFx, 'fee_pct' => '15.00',
            'cost_currency' => 'IDR', 'cost_original' => '6720000.00', 'exchange_rate' => '14000.000000',
        ]);

        $jo3Items = $this->addItems($jo3, $catalog, $users, $thisMonth->toDateString(), [
            ['ciqp', JobOrderItemSource::Contract, '1.000', '1000.00', null, null, null, null, null, '5.00', 'inline', '950.00', false, PriceSource::ClientPrice, null, null, 0, null, '1 x USD 1,000.00 (after disc. 5%)', 'Inward/Outward clearance for CIQP'],
            ['agency_fee', JobOrderItemSource::Contract, '5.000', '789.47', null, null, null, null, null, '5.00', 'inline', '3750.00', true, PriceSource::ClientPrice, 'Contracted 5-month discounted rate $750/mo', null, 0, null, '5 x USD 789.47 (after disc. 5%)', '5 Months Agency Fee (14.01.2026 - 22.05.2026)'],
            ['port_dues', JobOrderItemSource::Contract, '12.000', '0.11', '740.00', null, null, null, null, null, 'inline', $jo3Port['billing_amount'], false, PriceSource::GeneralPrice, null, null, 34, ['days' => 150, 'dock_days_excluded' => 34], $jo3Port['formula_text'], 'Portdues MV TAHA ASSAFA (dock periods excluded)'],
            ['pilotage', JobOrderItemSource::Contract, '2.000', '0.037', '350.00', null, null, null, null, null, 'inline', $jo3Pilot['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, ['trips' => 2], $jo3Pilot['formula_text'], 'Pilotage Arrival and Departure'],
            ['lightdues', JobOrderItemSource::Contract, '5.000', '0.034', '380.00', null, null, null, null, null, 'inline', $jo3Light['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, ['days' => 129], $jo3Light['formula_text'], 'Lightdues 14.01.2026 - 22.05.2026'],
            ['hospital', JobOrderItemSource::ByRequest, '1.000', null, $jo3HospFx, 'IDR', '6720000.00', '14000.000000', '15.00', null, 'separate_line', $jo3HospCalc['billing_amount'], false, PriceSource::ClientPrice, null, 'Mr. Ahmad Hafiy Bin Faizal', 0, null, $jo3HospCalc['formula_text'], 'Hospitalization cost at RS Awal Bros Batam'],
            ['immig_lop', JobOrderItemSource::ByRequest, '10.000', '140.00', null, null, null, null, null, '5.00', 'inline', '1330.00', false, PriceSource::ClientPrice, null, 'Zarul Zamir Bin Abdul Halil (10 crew)', 0, null, '10 x USD 140.00 (after disc. 5%)', 'Apply Immigration Report / LOP'],
        ]);

        $inv3 = $drafts->create(
            $jo3,
            ['type' => 'pre_departure', 'invoice_date' => $thisMonth->toDateString(), 'notes' => 'Ref. 0354/AST.INV/V/2026 — awaiting TT remittance.'],
            [
                ...array_map(fn (JobOrderItem $item) => ['jobOrderItemId' => $item->id], $jo3Items),
                ['jobOrderItemId' => null, 'description' => 'Contract Prompt-Settlement Rebate', 'amount' => '-150.00'],
            ],
            $users['finance']->name,
        );
        $inv3 = $lifecycle->issue($inv3, $users['finance']);
        // Pembayaran parsial 50% pada invoice berstatus sent agar balance_due tampil
        $inv3Half = BigDecimal::of($inv3->load('lines')->total)->dividedBy(2, 2, RoundingMode::HalfUp);
        InvoicePayment::create([
            'invoice_id' => $inv3->id,
            'payment_date' => $thisMonth->toDateString(),
            'amount' => Money::format($inv3Half),
            'bank_account_id' => $usdBankId,
            'reference' => 'TT-OCBC-TAHA-DP50',
            'notes' => '50% partial settlement; balance due upon final TT confirmation.',
            'recorded_by' => $users['finance']->id,
        ]);

        // [Tahap 4] JO #4: TB 1000-07 / Macdow 5 (Out) (departed, bulan ini, IDR) — Draft Proforma (ref 0376)
        $jo4 = $this->createJobOrder($vessels['tb1000'], $vessels['macdow5'], $clients['macdow'], $users['ops'], $users['ops2'], [
            'status' => 'departed',
            'currency' => 'IDR',
            'call_type' => 'out',
            'subject' => 'TB 1000-07 / Macdow 5 (Out)',
            'eta' => $thisMonth->copy()->subDays(2)->toDateString(),
            'etd' => $thisMonth->toDateString(),
            'ata' => $thisMonth->copy()->subDays(2)->setTime(11, 0),
            'atd' => $thisMonth->copy()->setTime(15, 0),
            'location' => 'PT. McConnell Dowell Yard -> PT. ASL Shipyard',
            'superintendent' => 'Account Department',
            'notes' => 'Proforma TB 1000-07 / Macdow 5 (Out) — IDR template (shifting, towing job offset, outward clearance).',
        ]);
        $jo4Items = $this->addItems($jo4, $catalog, $users, $thisMonth->toDateString(), [
            ['port_dues', JobOrderItemSource::Contract, '10.000', '1452.00', '18500000.00', null, null, null, null, null, 'inline', '21126600.00', false, PriceSource::GeneralPrice, null, null, 0, ['periods' => 10, 'gt' => '1455', 'rate_per_gt' => '1452'], '1,455 GT x IDR 1,452 x 10 period (10d)', 'Portdues MACDOW 5 (dock days excluded)'],
            ['pilotage', JobOrderItemSource::Contract, '2.000', '488.00', '4200000.00', null, null, null, null, null, 'inline', '4800000.00', true, PriceSource::Manual, 'Minimum IDR 2,400,000/trip x 2 trips', null, 0, null, '(IDR 1,399,200 + 488 x 1,455 GT -> Min IDR 2,400,000/trip) x 2 trip', 'Pilotage Departure McConnell Dowell & Arrival ASL Shipyard'],
            ['pob_prem', JobOrderItemSource::Contract, '1.000', '7750000.00', null, null, null, null, null, null, 'inline', '7750000.00', false, PriceSource::GeneralPrice, null, null, 0, null, null, 'Pilot On Board Premium for arrival and departure'],
            ['shift_permit', JobOrderItemSource::ByRequest, '2.000', null, '6800000.00', null, null, null, null, null, 'inline', '7750000.00', true, PriceSource::Manual, 'MACDOW 5 + TB 1000-07 @ IDR 3,875,000', null, 0, null, null, 'Apply shifting permit PT. McConnell Dowell to PT. ASL Shipyard (MACDOW 5 & TB 1000-07)'],
            ['escort_tug', JobOrderItemSource::ByRequest, '1.000', null, '42000000.00', null, null, null, null, null, 'inline', '46695000.00', true, PriceSource::Manual, '7.83 hrs x IDR 16.5M = 129.195M minus 82.5M already invoiced to ASL Shipyard', null, 0, null, null, 'TOWING JOB NUSANTARA ABADI 1 (IDR 129,195,000 - IDR 82,500,000 ASL Shipyard offset)'],
            ['ciqp', JobOrderItemSource::Contract, '1.000', '11250000.00', null, null, null, null, null, null, 'inline', '11250000.00', false, PriceSource::GeneralPrice, null, null, 0, null, null, 'Outward clearance for Customs Immigration Quarantine and Port'],
            ['agency_fee', JobOrderItemSource::Contract, '4.000', '11000000.00', null, null, null, null, null, null, 'inline', '44000000.00', false, PriceSource::GeneralPrice, null, null, 0, null, null, '4 Months Agency Fee (IDR 11,000,000.00/month after discount)'],
            ['lightdues', JobOrderItemSource::Contract, '4.000', '503.00', '2500000.00', null, null, null, null, null, 'inline', '2927460.00', false, PriceSource::GeneralPrice, null, null, 0, ['periods' => 4, 'gt' => '1455', 'rate_per_gt' => '503'], '1,455 GT x IDR 503 x 4 period (30d)', 'Lightdues MACDOW 5'],
            ['vts', JobOrderItemSource::Contract, '1.000', '295840.00', null, null, null, null, null, null, 'inline', '295840.00', false, PriceSource::GeneralPrice, null, null, 0, ['gt' => '1455', 'trade_type' => 'domestic'], '1,455 GT (1 - 5,000 GT, Domestic): IDR 295,840.00 x 1', 'Vessel Traffic Service'],
            // Satu item awaiting_cost agar status item belum lengkap terlihat di Job Sheet
            ['hospital', JobOrderItemSource::ByRequest, '1.000', null, null, 'IDR', null, null, '18.00', null, 'inline', null, false, PriceSource::GeneralPrice, null, null, 0, null, null, 'Pending clinic receipt for crew standby medical check'],
        ]);
        $drafts->create(
            $jo4,
            ['type' => 'proforma', 'invoice_date' => $thisMonth->toDateString(), 'notes' => 'Proforma Invoice draft for TB 1000-07 / Macdow 5 (Out).'],
            array_map(fn (JobOrderItem $item) => ['jobOrderItemId' => $item->id], array_slice($jo4Items, 0, 9)),
            $users['finance']->name,
        );

        // [Tahap 5] JO #5: YEW CHOON 7 / YEW CHOON MARINE 12 (departed, bulan ini, USD) — Uninvoiced
        $jo5 = $this->createJobOrder($vessels['yewchoon7'], $vessels['yewchoon12'], $clients['yewchoon'], $users['pr'], $users['ops'], [
            'status' => 'departed',
            'currency' => 'USD',
            'call_type' => 'in',
            'subject' => 'YEW CHOON 7, YEW CHOON MARINE 12 (In)',
            'eta' => $thisMonth->copy()->subDays(1)->toDateString(),
            'etd' => $thisMonth->toDateString(),
            'ata' => $thisMonth->copy()->subDays(1)->setTime(7, 45),
            'atd' => $thisMonth->copy()->setTime(21, 15),
            'location' => 'Batam Shipyard',
            'superintendent' => 'Mr. Beng Ai/Kew',
            'notes' => 'Ref. YEW CHOON proforma template — ready in Job Sheet for Finance billing.',
        ]);
        $jo5Port = $pricing->compute(ServicePricingType::GtBlockRate, [
            'currency' => 'USD', 'gt' => '298',
            'config' => $catalog['items']['port_dues']->formula_config,
            'params' => ['days' => 10, 'gt' => '298'],
        ]);
        $jo5Pilot = $pricing->compute(ServicePricingType::FixedPlusGtMin, [
            'currency' => 'USD', 'gt' => '2879', 'qty' => '1.000',
            'config' => $catalog['items']['pilotage']->formula_config,
            'params' => ['trips' => 1, 'gt' => '2879'],
        ]);
        $jo5Escort = $pricing->compute(ServicePricingType::TieredGtHourly, [
            'currency' => 'USD', 'gt' => '2581', 'trade_type' => 'foreign', 'exchange_rate' => '14000',
            'config' => $catalog['items']['escort_tug']->formula_config,
            'params' => ['gt' => '2581', 'hours' => '2.17', 'ways' => '1', 'exchange_rate' => '14000'],
        ]);
        $this->addItems($jo5, $catalog, $users, $thisMonth->toDateString(), [
            ['ciqp', JobOrderItemSource::Contract, '1.000', '1450.00', null, null, null, null, null, null, 'inline', '1450.00', false, PriceSource::ClientPrice, null, null, 0, null, null, 'Inward/Outward clearance for CIQP'],
            ['agency_fee', JobOrderItemSource::Contract, '1.000', '1000.00', null, null, null, null, null, null, 'inline', '1000.00', false, PriceSource::ClientPrice, null, null, 0, null, null, 'Agency Fee'],
            ['port_dues', JobOrderItemSource::Contract, '1.000', '0.11', '28.00', null, null, null, null, null, 'inline', $jo5Port['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, ['days' => 10, 'gt' => '298'], $jo5Port['formula_text'], 'Portdues YEW CHOON 7'],
            ['pilotage', JobOrderItemSource::Contract, '1.000', '0.037', '185.00', null, null, null, null, null, 'inline', $jo5Pilot['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, ['trips' => 1, 'gt' => '2879'], $jo5Pilot['formula_text'], 'Pilotage for vessel Arrival (298 + 2,581 GT)'],
            ['escort_tug', JobOrderItemSource::Contract, '2.170', null, '460.00', 'IDR', '7317500.40', '14000.000000', null, null, 'inline', $jo5Escort['billing_amount'], false, PriceSource::GeneralPrice, null, null, 0, ['gt' => '2581', 'hours' => '2.17', 'exchange_rate' => '14000'], $jo5Escort['formula_text'], 'Escort Tug for vessel on Arrival'],
            ['pob_prem', JobOrderItemSource::Contract, '1.000', '500.00', null, null, null, null, null, null, 'inline', '500.00', false, PriceSource::GeneralPrice, null, null, 0, null, null, 'Pilot On Board Premium for arrival and departure'],
            ['pkka', JobOrderItemSource::Contract, '3.000', '280.00', null, null, null, null, null, null, 'inline', '840.00', false, PriceSource::ClientPrice, null, null, 0, null, null, 'Apply PKKA (YEW CHOON 7 Arr/Dep + YEW CHOON MARINE 12 Arr)'],
        ]);

        // [Tahap 6] JO #6: Ongoing (USD) — Kapal sedang aktif sandar di Batam
        $jo6 = $this->createJobOrder($vessels['keyfield'], null, $clients['keyfield'], $users['ops2'], $users['ops'], [
            'status' => 'ongoing',
            'currency' => 'USD',
            'call_type' => 'in_out',
            'subject' => 'KEYFIELD JOYFUL (In & Out)',
            'eta' => $nowWib->copy()->subDays(1)->toDateString(),
            'etd' => $nowWib->copy()->addDays(4)->toDateString(),
            'ata' => $nowWib->copy()->subDays(1)->setTime(14, 20),
            'atd' => null,
            'location' => 'Tanjung Uncang Shipyard',
            'superintendent' => 'Mr. Ab Haqz Bin Ab Rahim',
            'notes' => 'Follow-on drydock & crew sign-on attendance currently in progress.',
        ]);
        $this->addFollowUps($jo6, [
            [$nowWib->copy()->subDays(1), 'Inward CIQP & pilotage arrival completed at Tanjung Uncang.'],
            [$nowWib, 'Arranged airport transfer and C13 VISA onboarding for 2 relief engineers.'],
        ]);
        $this->addCrew($jo6, [
            ['Muhammad Fazli Bin Rahman', 'on_signer', 'Malaysia', 'A59283712', 'Relief Chief Engineer (C13 Visa)'],
            ['Tan Wei Ming', 'on_signer', 'Singapore', 'K3849201E', 'Relief 2nd Engineer (C13 Visa)'],
            ['Zarul Zamir Bin Abdul Halil', 'on_signer', 'Malaysia', 'A60192834', 'Relief Electro-Technical Officer'],
        ]);
        $this->addItems($jo6, $catalog, $users, $nowWib->toDateString(), [
            ['agency_fee', JobOrderItemSource::Contract, '1.000', '900.00', null, null, null, null, null, null, 'inline', '900.00', false, PriceSource::GeneralPrice, null, null, 0, null, null, 'Current month agency attendance fee'],
            ['trans_air_yard_4', JobOrderItemSource::ByRequest, '1.000', '40.00', null, null, null, null, null, null, 'inline', '40.00', false, PriceSource::GeneralPrice, null, 'Relief Engineer Team (2 crew)', 0, null, null, 'Batam Airport to Shipyard transfer (2 crew)'],
        ]);

        // [Tahap 7] JO #7: Enquiry (USD) — Prospek kedatangan minggu depan
        $jo7 = $this->createJobOrder($vessels['mercury5'], $vessels['pb11'], $clients['mercury'], $users['pr'], $users['ops2'], [
            'status' => 'enquiry',
            'currency' => 'USD',
            'call_type' => 'in_out',
            'subject' => 'Mercury 5 / PB-11 (In & Out)',
            'eta' => $nowWib->copy()->addDays(6)->toDateString(),
            'etd' => $nowWib->copy()->addDays(11)->toDateString(),
            'ata' => null,
            'atd' => null,
            'location' => 'Sekupang Anchorage',
            'superintendent' => 'Mr. Masaki Yokoyama',
            'notes' => 'Owner requested PDA & escort tug estimation for return tow call.',
        ]);
        $this->addFollowUps($jo7, [
            [$nowWib->copy()->subDays(2), 'Sent General Quotation & preliminary PDA estimate to Mercury Five.'],
            [$nowWib, 'Confirmed Sekupang anchorage berth availability.'],
        ]);

        // [Tahap 8] JO #8: Lost (bulan lalu, USD) — Enquiry batal
        $jo8 = $this->createJobOrder($vessels['taha'], null, $clients['jasamerin'], $users['pr'], $users['ops'], [
            'status' => 'lost',
            'currency' => 'USD',
            'call_type' => 'in_out',
            'subject' => 'MV TAHA ASSAFA (In & Out)',
            'eta' => $lastMonth->toDateString(),
            'etd' => $lastMonth->copy()->addDays(3)->toDateString(),
            'ata' => null,
            'atd' => null,
            'location' => 'Batam Anchorage',
            'superintendent' => 'Mr Shaharudin Zainin',
            'notes' => 'Drydocking slot deferred to Q4; vessel sailed straight to Kemaman.',
        ]);
        $this->addFollowUps($jo8, [
            [$lastMonth->copy()->subDays(2), 'Client advised docking deferred; enquiry marked lost.'],
        ]);

        // [Tahap 9] JO #9: Appointed (USD) — Penunjukan resmi kapal sebelum kedatangan
        $jo9 = $this->createJobOrder($vessels['yewchoon7'], $vessels['yewchoon12'], $clients['yewchoon'], $users['pr'], $users['ops2'], [
            'status' => 'appointed',
            'appointed_at' => $nowWib->copy()->subHours(6),
            'currency' => 'USD',
            'call_type' => 'in_out',
            'subject' => 'YEW CHOON 7, YEW CHOON MARINE 12 (In & Out)',
            'eta' => $nowWib->copy()->addDays(2)->toDateString(),
            'etd' => $nowWib->copy()->addDays(7)->toDateString(),
            'ata' => null,
            'atd' => null,
            'location' => 'Batam Anchorage',
            'superintendent' => 'Mr. Beng Ai/Kew',
            'notes' => 'Client formally appointed PT. AST; crew formalities and arrival clearance queued.',
        ]);
        $this->addFollowUps($jo9, [
            [$nowWib, 'Received formal agency appointment letter; PKKA & crew sign-on documentation initiated.'],
        ]);
        $this->addCrew($jo9, [
            ['Lim Kok Seng', 'on_signer', 'Singapore', 'K9102837F', 'Tug Master joining at Batam'],
            ['Herianto Situmorang', 'on_signer', 'Indonesia', 'C7819203', 'Chief Officer joining at Batam'],
        ]);
    }

    // ============================================================================
    // 6. HELPER PEMBUATAN ENTITAS TRANSAKSIONAL (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Membuat satu Job Order beserta kapal utama/sekunder, PIC, dan snapshot nama.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function createJobOrder(
        AgencyVessel $vessel,
        ?AgencyVessel $secondaryVessel,
        Client $client,
        User $marketingPic,
        User $opsPic,
        array $attributes,
    ): JobOrder {
        $jobOrder = new JobOrder(array_merge([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => $vessel->name,
            'secondary_vessel_id' => $secondaryVessel?->id,
            'secondary_vessel_name' => $secondaryVessel?->name,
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
     * Menambahkan daftar roster kru (`job_order_crew`) secara berurutan pada Job Order.
     *
     * @param  list<array{0: string, 1: string, 2: ?string, 3: ?string, 4: ?string}>  $entries
     */
    private function addCrew(JobOrder $jobOrder, array $entries): void
    {
        foreach (array_values($entries) as $index => [$name, $roleType, $nationality, $passportNo, $notes]) {
            JobOrderCrew::create([
                'job_order_id' => $jobOrder->id,
                'name' => $name,
                'role_type' => $roleType,
                'nationality' => $nationality,
                'passport_no' => $passportNo,
                'notes' => $notes,
                'sort_order' => $index,
            ]);
        }
    }

    /**
     * Menambahkan item job sheet ke sebuah Job Order lengkap dengan metadata Fase 3 dan `sort_order`.
     *
     * @param  array{categories: array<string, InvoiceLineCategory>, items: array<string, ServiceItem>}  $catalog
     * @param  array{admin: User, ops: User, finance: User, pr: User, ops2: User}  $users
     * @param  list<array{0: string, 1: JobOrderItemSource, 2: string, 3: ?string, 4: ?string, 5: ?string, 6: ?string, 7: ?string, 8: ?string, 9: ?string, 10: string, 11: ?string, 12: bool, 13: PriceSource, 14: ?string, 15: ?string, 16: int, 17: ?array<string, mixed>, 18: ?string, 19: string}>  $rows
     * @return list<JobOrderItem>
     */
    private function addItems(JobOrder $jobOrder, array $catalog, array $users, string $serviceDate, array $rows): array
    {
        $created = [];

        foreach (array_values($rows) as $index => [
            $itemKey, $source, $qty, $unitPrice, $cost, $costCurrency, $costOriginal, $exchangeRate,
            $feePct, $discountPct, $handlingMode, $billingAmount, $overridden, $priceSource,
            $overrideReason, $crewName, $dockDaysExcluded, $formulaParams, $formulaText, $description,
        ]) {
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
                'cost_currency' => $costCurrency,
                'cost_original' => $costOriginal,
                'exchange_rate' => $exchangeRate,
                'fee_pct' => $feePct,
                'discount_pct' => $discountPct,
                'handling_fee_mode' => $handlingMode,
                'crew_name' => $crewName,
                'dock_days_excluded' => $dockDaysExcluded,
                'formula_params' => $formulaParams,
                'formula_text' => $formulaText,
                'sort_order' => $index,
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
}
