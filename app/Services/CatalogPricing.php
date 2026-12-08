<?php

namespace App\Services;

use App\Enums\ServicePricingType;
use App\Models\Client;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * ============================================================================
 * Class CatalogPricing
 * ============================================================================
 * Deskripsi: Layanan domain murni (bebas HTTP) untuk menentukan tarif katalog
 *            yang berlaku bagi suatu item, klien, mata uang, dan tanggal tertentu.
 *            Digunakan bersama oleh endpoint quote dan Job Sheet (`JobOrderItemController`).
 *
 * ALUR KERJA (PRICE RESOLUTION FLOW):
 * 1. Item bertipe `AdHoc` langsung mengembalikan sumber `'manual'` (tanpa daftar harga).
 * 2. Ambil seluruh `ServiceItemPrice` untuk item & mata uang yang periode berlakunya
 *    mencakup `$date` (`valid_from <= day` dan `valid_to IS NULL OR valid_to >= day`)
 *    menggunakan `whereDate()` demi akurasi lintas PostgreSQL/SQLite.
 * 3. Untuk `FixedUnit` / formula maritim: prioritaskan baris khusus klien (`client_price`),
 *    lalu baris umum (`general_price`), atau `formula_config` / `'manual'`.
 * 4. Untuk `CostPlusPercent`: prioritaskan `fee_pct` klien -> `fee_pct` umum ->
 *    `default_fee_pct` item.
 * ============================================================================
 */
class CatalogPricing
{
    /**
     * Menghitung kutipan tarif/fee berlaku beserta sumber harganya (`client_price`, `general_price`, `manual`).
     *
     * @param  ServiceItem  $item  Item katalog layanan
     * @param  string|null  $clientId  UUID klien (atau null untuk tarif umum saja)
     * @param  string  $currency  Kode mata uang (`USD`, `SGD`, `IDR`)
     * @param  CarbonInterface|string  $date  Tanggal layanan berlaku
     * @return array{source: string, unit_price: string|null, fee_pct: string|null} Hasil resolusi harga
     */
    public function quote(ServiceItem $item, ?string $clientId, string $currency, CarbonInterface|string $date): array
    {
        $manual = ['source' => 'manual', 'unit_price' => null, 'fee_pct' => null];

        // [Tahap 1] Item ad-hoc tidak memiliki daftar harga katalog
        if ($item->pricing_type === ServicePricingType::AdHoc) {
            return $manual;
        }

        // [Tahap 2] Muat baris tarif klien & tarif umum yang masih aktif pada tanggal layanan
        [$clientRow, $generalRow] = $this->matchingRows($item, $clientId, $currency, $date);

        // [Tahap 3] Resolusi harga untuk FixedUnit & tipe formula maritim (klien -> umum -> formula_config/manual)
        if ($item->pricing_type === ServicePricingType::FixedUnit || $item->pricing_type->isFormula()) {
            $row = $clientRow ?? $generalRow;

            if ($row !== null) {
                return [
                    'source' => $row === $clientRow ? 'client_price' : 'general_price',
                    'unit_price' => $row->unit_price,
                    'fee_pct' => null,
                ];
            }

            if ($item->pricing_type->isFormula()) {
                $config = $item->formula_config ?? [];
                $defaultRate = $config['rate_per_gt'] ?? $config['var_rate'] ?? null;

                return [
                    'source' => 'general_price',
                    'unit_price' => $defaultRate !== null ? (string) $defaultRate : null,
                    'fee_pct' => null,
                ];
            }

            return $manual;
        }

        // [Tahap 4] Resolusi fee untuk CostPlusPercent (klien -> umum -> default item)
        // Cost-plus: the first fee that is set wins, client row, then general row, then the item's default.
        $fee = $clientRow?->fee_pct ?? $generalRow?->fee_pct ?? $item->default_fee_pct;

        if ($fee === null) {
            return $manual; // cannot happen through the API (a cost-plus item always has a default fee)
        }

        return [
            'source' => $clientRow?->fee_pct !== null ? 'client_price' : 'general_price',
            'unit_price' => null,
            'fee_pct' => $fee,
        ];
    }

    /**
     * Mengembalikan persentase diskon default yang berlaku untuk item, klien, mata uang, dan tanggal layanan
     * (`service_item_prices.discount_pct` -> `clients.default_discount_pct` untuk item non-ad-hoc/non-cost-plus).
     *
     * @param  ServiceItem  $item  Item katalog layanan
     * @param  string|null  $clientId  UUID klien
     * @param  string  $currency  Kode mata uang
     * @param  CarbonInterface|string  $date  Tanggal layanan
     * @return string|null Persentase diskon atau `null`
     */
    public function discountPct(ServiceItem $item, ?string $clientId, string $currency, CarbonInterface|string $date): ?string
    {
        if ($item->pricing_type === ServicePricingType::AdHoc) {
            return null;
        }

        [$clientRow, $generalRow] = $this->matchingRows($item, $clientId, $currency, $date);
        $priceDiscount = ($clientRow ?? $generalRow)?->discount_pct;

        if ($priceDiscount !== null) {
            return $priceDiscount;
        }

        if ($clientId === null || $item->pricing_type === ServicePricingType::CostPlusPercent) {
            return null;
        }

        return Client::find($clientId)?->default_discount_pct;
    }

    /**
     * Memuat pasangan `[clientRow, generalRow]` yang aktif pada `$date`.
     *
     * @return array{0: ServiceItemPrice|null, 1: ServiceItemPrice|null}
     */
    private function matchingRows(ServiceItem $item, ?string $clientId, string $currency, CarbonInterface|string $date): array
    {
        $day = ($date instanceof CarbonInterface ? $date : Carbon::parse($date))->format('Y-m-d');

        $rows = ServiceItemPrice::query()
            ->where('service_item_id', $item->id)
            ->where('currency', $currency)
            ->where(fn ($q) => $q->whereNull('client_id')->when($clientId !== null, fn ($q) => $q->orWhere('client_id', $clientId)))
            // whereDate on both ends: see ServiceItemPrice. A value stored with a time part would lose its boundary day on SQLite under a raw comparison.
            ->whereDate('valid_from', '<=', $day)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $day))
            ->orderByDesc('valid_from')
            ->orderBy('id')
            ->get();

        return [
            $clientId === null ? null : $rows->first(fn (ServiceItemPrice $row) => $row->client_id === $clientId),
            $rows->first(fn (ServiceItemPrice $row) => $row->client_id === null),
        ];
    }
}
