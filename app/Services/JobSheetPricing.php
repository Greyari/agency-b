<?php

namespace App\Services;

use App\Enums\ServicePricingType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * ============================================================================
 * Class JobSheetPricing
 * ============================================================================
 * Deskripsi: Aritmetika murni item job sheet berbasis string desimal `Brick\Math`
 *            (tanpa model, request, DB, maupun float) dengan pembulatan tunggal
 *            `HalfUp` ke dua angka desimal.
 *
 * RUMUS PENETAPAN HARGA (PRICING FORMULAS):
 * 1. `fixed_unit`        : `qty x unit_price`
 * 2. `cost_plus_percent` : `cost x (1 + fee_pct / 100)`
 * 3. `ad_hoc` / lainnya  : `null` (nominal tagihan diisi manual oleh pengguna)
 * ============================================================================
 */
class JobSheetPricing
{
    // ============================================================================
    // 1. KONSTANTA BATAS KOLOM (CONSTANTS)
    // ============================================================================

    /** Nilai maksimum yang dapat ditampung kolom `decimal(15,2)`. */
    public const MAX_AMOUNT = '9999999999999.99';

    // ============================================================================
    // 2. PERHITUNGAN & VALIDASI DESIMAL (PUBLIC API)
    // ============================================================================

    /**
     * Menghitung nilai tagihan item atau `null` bila belum siap dihitung / bersifat ad-hoc.
     * Pemanggil wajib memeriksa `exceedsCeiling()` sebelum menyimpan ke database.
     *
     * @param  ServicePricingType|null  $type  Tipe penetapan harga katalog
     * @param  string|null  $qty  Kuantitas
     * @param  string|null  $unitPrice  Harga satuan
     * @param  string|null  $cost  Biaya vendor
     * @param  string|null  $feePct  Persentase fee
     * @return string|null Nominal terhitung (`decimal(15,2)`) atau `null`
     */
    public function computedBilling(?ServicePricingType $type, ?string $qty, ?string $unitPrice, ?string $cost, ?string $feePct): ?string
    {
        return match ($type) {
            ServicePricingType::FixedUnit => $this->fixed($qty, $unitPrice),
            ServicePricingType::CostPlusPercent => $this->costPlus($cost, $feePct),
            default => null,
        };
    }

    /**
     * Memeriksa apakah nilai nominal melebihi kapasitas kolom `decimal(15,2)`.
     *
     * @param  string|null  $amount  String nominal desimal
     * @return bool True jika melebihi `MAX_AMOUNT`
     */
    public function exceedsCeiling(?string $amount): bool
    {
        return $amount !== null && BigDecimal::of($amount)->isGreaterThan(self::MAX_AMOUNT);
    }

    /**
     * Membandingkan kesetaraan numerik dua string desimal terlepas dari nol trailing (`10`, `10.00`).
     *
     * @param  string|null  $a  Angka pertama
     * @param  string|null  $b  Angka kedua
     * @return bool True jika bernilai sama (atau keduanya null)
     */
    public function sameNumber(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return BigDecimal::of($a)->isEqualTo($b);
    }

    // ============================================================================
    // 3. HELPER RUMUS PER TIPE (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Menghitung tagihan `fixed_unit` (`qty * unitPrice`).
     *
     * @param  string|null  $qty  Kuantitas
     * @param  string|null  $unitPrice  Harga satuan
     * @return string|null Hasil terbulatkan dua desimal
     */
    private function fixed(?string $qty, ?string $unitPrice): ?string
    {
        if ($qty === null || $unitPrice === null) {
            return null;
        }

        return (string) BigDecimal::of($qty)->multipliedBy($unitPrice)->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * Menghitung tagihan `cost_plus_percent` (`cost * (1 + feePct / 100)`).
     *
     * @param  string|null  $cost  Biaya vendor
     * @param  string|null  $feePct  Persentase fee
     * @return string|null Hasil terbulatkan dua desimal
     */
    private function costPlus(?string $cost, ?string $feePct): ?string
    {
        if ($cost === null || $feePct === null) {
            return null;
        }

        // Dividing by 100 always terminates, so the factor is exact; the single rounding happens at the end.
        $factor = BigDecimal::of($feePct)->dividedByExact(100)->plus(1);

        return (string) BigDecimal::of($cost)->multipliedBy($factor)->toScale(2, RoundingMode::HalfUp);
    }
}
