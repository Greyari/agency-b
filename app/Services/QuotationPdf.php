<?php

namespace App\Services;

use App\Enums\ServicePricingType;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\JobOrder;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * ============================================================================
 * Class QuotationPdf
 * ============================================================================
 * Deskripsi: Layanan penyusun data General Quotation langsung dari katalog
 *            layanan aktif (`ServiceItem` + `ServiceItemPrice` umum) dan
 *            tabel tarif BP Batam (`MaritimeTariff`), sekaligus renderer PDF
 *            resmi PT. Awak Samudera Transportasi.
 *
 * ALUR KERJA (QUOTATION FLOW):
 * 1. `data()`     : Mengelompokkan item katalog aktif ke Section I (Agency &
 *                   Harbour), Section II (Port & Handling Services), dan
 *                   Section III (Formula & BP Batam Escort Tug Schedule), plus
 *                   syarat pembayaran 50%/50% dan kontak resmi AST.
 * 2. `html()`     : Merender Blade view `pdf.quotation`.
 * 3. `download()` : Mengompilasi PDF A4 dengan DomPDF tanpa akses remote.
 * ============================================================================
 */
final class QuotationPdf
{
    // ============================================================================
    // 1. KONSTANTA SYARAT PEMBAYARAN, KONTAK AST & KONSTRUKTOR (CONSTANTS)
    // ============================================================================

    /** Syarat pembayaran resmi PT. AST sesuai dokumen General Quotation. */
    private const PAYMENT_TERMS = [
        '50% Advance / Down Payment prior to vessel arrival based on Proforma Invoice.',
        '50% Balance Payment within 14 (fourteen) days after vessel departure against Final Invoice and supporting official receipts.',
        'All bank transfer charges / remittance fees are to be borne by the Principal / Remitter.',
        'Port Authority & Pilotage charges are billed based on actual vessel GRT / LOA and official Port Authority receipts (PELINDO / BP Batam).',
    ];

    /** Daftar kontak resmi PT. Awak Samudera Transportasi per divisi. */
    private const CONTACT_PERSONS = [
        [
            'division' => 'Operation Manager',
            'contacts' => [
                ['name' => 'Mr. Audrie Kosasih', 'phone' => '+62 811 7722 697'],
            ],
        ],
        [
            'division' => 'Shipping Coordinator',
            'contacts' => [
                ['name' => 'Mr. Benediktus', 'phone' => '+62 811 7000 878'],
                ['name' => 'Mr. Andri Ferianza', 'phone' => '+62 823-8930-9603'],
            ],
        ],
        [
            'division' => 'Public Relation & Marketing',
            'contacts' => [
                ['name' => 'Ms. Dhaivina Dhiavah Izzazi', 'phone' => '+62 822-8823-9930'],
                ['name' => 'Ms. Nelcy Agnesia', 'phone' => '+62 853-7680-0096'],
                ['name' => 'Ms. Irayanti', 'phone' => '+62 812 7061 0234'],
            ],
        ],
    ];

    private static ?string $logoUriCache = null;

    public function __construct(private readonly CompanyProfile $profile) {}

    // ============================================================================
    // 2. DATA BUILDER, RENDER HTML & UNDUHAN PDF (PUBLIC API)
    // ============================================================================

    /**
     * Menyusun payload terstruktur untuk pratinjau JSON (`GET /quotation/preview`)
     * dan template PDF (`GET /quotation/pdf`).
     *
     * @param  string  $currency  Mata uang utama kuotasi (`USD`, `SGD`, `IDR`)
     * @param  string|null  $clientId  UUID klien opsional untuk header `To:` & diskon khusus
     * @param  string|null  $date  Tanggal terbit kuotasi opsional (`Y-m-d`)
     * @return array<string, mixed> Data lengkap kuotasi
     */
    public function data(string $currency = 'USD', ?string $clientId = null, ?string $date = null): array
    {
        $quoteDate = filled($date) ? Carbon::parse($date) : Carbon::now(DocumentNumbers::TIMEZONE);
        $client = $clientId !== null ? Client::find($clientId) : null;
        $company = array_filter($this->profile->get(), 'filled');

        $items = ServiceItem::query()
            ->with([
                'category:id,name',
                'prices' => fn ($q) => $q
                    ->where('currency', $currency)
                    ->where(fn ($inner) => $inner->whereNull('client_id')->when($clientId !== null, fn ($c) => $c->orWhere('client_id', $clientId)))
                    ->whereDate('valid_from', '<=', $quoteDate->toDateString())
                    ->where(fn ($inner) => $inner->whereNull('valid_to')->orWhereDate('valid_to', '>=', $quoteDate->toDateString()))
                    ->orderByDesc('valid_from')
                    ->orderBy('id'),
            ])
            ->where('is_active', true)
            ->orderBy('code')
            ->orderBy('name')
            ->get();

        [$sectionOne, $sectionTwo, $sectionThree] = $this->partitionSections($items, $currency, $client);

        $bankAccount = BankAccount::where('currency', $currency)->where('is_default', true)->where('is_active', true)->first();

        return [
            'logo' => $this->logoDataUri(),
            'title' => 'GENERAL QUOTATION',
            'date' => $quoteDate->format('dS M Y'),
            'date_iso' => $quoteDate->toDateString(),
            'currency' => $currency,
            'company' => $company,
            'client' => $client === null ? null : InvoiceSnapshot::client(new JobOrder(['owner_name' => $client->name]), $client),
            'sections' => [
                ['key' => 'I', 'title' => 'SECTION I : AGENCY FEE & CLEARANCE SERVICES', 'items' => $sectionOne],
                ['key' => 'II', 'title' => 'SECTION II : PORT OPERATIONS, TRANSPORT & CREW HANDLING', 'items' => $sectionTwo],
                ['key' => 'III', 'title' => 'SECTION III : MARITIME PORT AUTHORITY & TOWAGE TARIFFS', 'items' => $sectionThree],
            ],
            'escort_tug_tiers' => MaritimeTariff::ESCORT_TUG_TIERS,
            'vts_tiers' => MaritimeTariff::VTS_TIERS,
            'payment_terms' => self::PAYMENT_TERMS,
            'bank' => $bankAccount === null ? null : InvoiceSnapshot::bank($bankAccount),
            'contact_persons' => self::CONTACT_PERSONS,
        ];
    }

    /**
     * Merender HTML dokumen General Quotation.
     */
    public function html(string $currency = 'USD', ?string $clientId = null, ?string $date = null): string
    {
        return view('pdf.quotation', $this->data($currency, $clientId, $date))->render();
    }

    /**
     * Mengompilasi dan mengembalikan respons unduhan PDF General Quotation A4.
     */
    public function download(string $currency = 'USD', ?string $clientId = null, ?string $date = null): Response
    {
        return Pdf::loadHTML($this->html($currency, $clientId, $date))
            ->setPaper('a4')
            ->setOption('isFontSubsettingEnabled', true)
            ->setOption('isRemoteEnabled', false)
            ->setOption('isJavascriptEnabled', false)
            ->download('AST-General-Quotation.pdf');
    }

    // ============================================================================
    // 3. HELPER PENGELOMPOKAN SEKSI & FORMAT TARIF (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Mengelompokkan item katalog aktif ke Section I, Section II, dan Section III.
     *
     * @param  iterable<int, ServiceItem>  $items
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>}
     */
    private function partitionSections(iterable $items, string $currency, ?Client $client): array
    {
        $sectionOne = [];
        $sectionTwo = [];
        $sectionThree = [];

        foreach ($items as $item) {
            $entry = $this->formatItem($item, $currency, $client);
            $category = mb_strtolower((string) $item->category?->name);
            $code = mb_strtoupper((string) $item->code);

            if ($item->pricing_type->isFormula() || str_contains($category, 'port authority') || str_contains($category, 'harbour')) {
                $sectionThree[] = $entry;
            } elseif (
                str_contains($category, 'agency')
                || str_contains($category, 'clearance')
                || str_starts_with($code, 'AGY')
                || str_starts_with($code, 'CLR')
            ) {
                $sectionOne[] = $entry;
            } else {
                $sectionTwo[] = $entry;
            }
        }

        return [$sectionOne, $sectionTwo, $sectionThree];
    }

    /**
     * Memformat satu item katalog menjadi baris kuotasi tanpa membocorkan biaya internal.
     *
     * @return array<string, mixed>
     */
    private function formatItem(ServiceItem $item, string $currency, ?Client $client): array
    {
        $clientPrice = $client !== null ? $item->prices->first(fn (ServiceItemPrice $p) => $p->client_id === $client->id) : null;
        $generalPrice = $item->prices->first(fn (ServiceItemPrice $p) => $p->client_id === null);
        $priceRow = $clientPrice ?? $generalPrice;
        $config = $item->formula_config ?? [];

        $tariffLabel = match ($item->pricing_type) {
            ServicePricingType::FixedUnit => $priceRow?->unit_price !== null
                ? "{$currency} ".number_format((float) $priceRow->unit_price, 2, '.', ',').($item->unit ? " / {$item->unit}" : '')
                : 'Upon Request',
            ServicePricingType::CostPlusPercent => $this->handlingLabel($priceRow?->fee_pct ?? $item->default_fee_pct),
            ServicePricingType::GtBlockRate => $this->gtBlockLabel($config, $priceRow?->unit_price, $currency),
            ServicePricingType::FixedPlusGtMin => $this->fixedPlusGtLabel($config, $currency),
            ServicePricingType::TieredGtFlat => '3-Band GT Tariff (USD 45.00 – 75.00 / Domestic IDR)',
            ServicePricingType::TieredGtHourly => 'BP Batam 8-Tier Schedule (min 2.17 hrs/way)',
            ServicePricingType::AdHoc => 'At Cost / Upon Request',
        };

        $discount = $priceRow?->discount_pct ?? ($item->pricing_type !== ServicePricingType::CostPlusPercent ? $client?->default_discount_pct : null);

        if ($discount !== null && (float) $discount > 0) {
            $tariffLabel .= ' (after disc. '.rtrim(rtrim((string) $discount, '0'), '.').'%)';
        }

        return [
            'code' => $item->code,
            'name' => $item->name,
            'category' => $item->category?->name,
            'pricing_type' => $item->pricing_type->value,
            'unit' => $item->unit,
            'tariff' => $tariffLabel,
            'notes' => $priceRow?->notes,
        ];
    }

    private function handlingLabel(?string $feePct): string
    {
        if ($feePct === null) {
            return 'Actual Receipt + Agent Handling Fee';
        }

        $clean = rtrim(rtrim((string) $feePct, '0'), '.');

        return "Actual Receipt + {$clean}% Handling Fee";
    }

    private function gtBlockLabel(array $config, ?string $priceOverride, string $currency): string
    {
        $rate = $priceOverride ?? ($config['rate_per_gt'] ?? null);
        $days = (int) ($config['period_days'] ?? 10);

        return $rate !== null
            ? "{$currency} ".rtrim(rtrim((string) $rate, '0'), '.')." / GT / {$days} days"
            : "Per GT / {$days} days";
    }

    private function fixedPlusGtLabel(array $config, string $currency): string
    {
        $fixed = $config['fixed_fee'] ?? '227.00';
        $var = $config['var_rate'] ?? '0.045';
        $min = $config['min_per_trip'] ?? '520.00';

        return "{$currency} {$fixed} + {$var}/GT (min {$currency} {$min}/trip)";
    }

    private function logoDataUri(): ?string
    {
        if (self::$logoUriCache !== null) {
            return self::$logoUriCache;
        }

        $path = public_path('images/ast-logo.png');

        if (! is_file($path)) {
            return null;
        }

        $bytes = file_get_contents($path);

        return $bytes === false ? null : (self::$logoUriCache = 'data:image/png;base64,'.base64_encode($bytes));
    }
}
