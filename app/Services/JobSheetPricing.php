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
 *            `HalfUp` ke dua angka desimal. Mendukung seluruh skema `ServicePricingType`,
 *            konversi biaya mata uang asing (`cost_original / exchange_rate`), dan
 *            potongan diskon per item (`discount_pct`).
 *
 * RUMUS PENETAPAN HARGA (PRICING FORMULAS):
 * 1. `fixed_unit`        : `qty x unit_price x (1 - discount_pct / 100)`
 * 2. `cost_plus_percent` : `cost x (1 + fee_pct / 100) x (1 - discount_pct / 100)`
 * 3. `gt_block_rate`     : Delegasi ke `MaritimeTariff` (Portdues 10d / Lightdues 30d)
 * 4. `fixed_plus_gt_min` : Delegasi ke `MaritimeTariff` (Pilotage)
 * 5. `tiered_gt_flat`    : Delegasi ke `MaritimeTariff` (VTS)
 * 6. `tiered_gt_hourly`  : Delegasi ke `MaritimeTariff` (BP Batam Escort Tug)
 * 7. `ad_hoc`            : `null` (nominal tagihan diisi manual oleh pengguna)
 * ============================================================================
 */
class JobSheetPricing
{
    // ============================================================================
    // 1. KONSTANTA BATAS KOLOM & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Nilai maksimum yang dapat ditampung kolom `decimal(15,2)`. */
    public const MAX_AMOUNT = '9999999999999.99';

    public function __construct(private readonly MaritimeTariff $tariff = new MaritimeTariff) {}

    // ============================================================================
    // 2. PERHITUNGAN LENGKAP, FX BIAYA & VALIDASI DESIMAL (PUBLIC API)
    // ============================================================================

    /**
     * Menghitung nominal tagihan dasar (`fixed_unit` atau `cost_plus_percent`) dengan dukungan
     * diskon opsional, atau `null` bila belum siap dihitung / bersifat ad-hoc.
     *
     * @param  ServicePricingType|null  $type  Tipe penetapan harga katalog
     * @param  string|null  $qty  Kuantitas
     * @param  string|null  $unitPrice  Harga satuan
     * @param  string|null  $cost  Biaya vendor
     * @param  string|null  $feePct  Persentase fee
     * @param  string|null  $discountPct  Persentase diskon per item
     * @return string|null Nominal terhitung (`decimal(15,2)`) atau `null`
     */
    public function computedBilling(
        ?ServicePricingType $type,
        ?string $qty,
        ?string $unitPrice,
        ?string $cost,
        ?string $feePct,
        ?string $discountPct = null,
    ): ?string {
        return match ($type) {
            ServicePricingType::FixedUnit => $this->fixed($qty, $unitPrice, $discountPct),
            ServicePricingType::CostPlusPercent => $this->costPlus($cost, $feePct, $discountPct),
            default => null,
        };
    }

    /**
     * Menghitung tagihan item sekaligus menghasilkan teks rumus (`formula_text`) untuk seluruh
     * tipe harga termasuk 4 rumus tarif maritim.
     *
     * @param  ServicePricingType  $type  Tipe harga item
     * @param  array<string, mixed>  $context  Konteks item lengkap
     * @return array{billing_amount: string|null, formula_text: string|null} Nominal & teks rumus
     */
    public function compute(ServicePricingType $type, array $context): array
    {
        if ($type->isFormula()) {
            return $this->tariff->calculate($type, $context);
        }

        $discountPct = $context['discount_pct'] ?? null;
        $params = is_array($context['params'] ?? null) ? $context['params'] : [];
        $deductionRaw = $params['deduction_amount'] ?? null;
        $deductionNote = is_string($params['deduction_note'] ?? null) ? trim($params['deduction_note']) : '';
        $currency = (string) ($context['currency'] ?? 'USD');

        if ($type === ServicePricingType::FixedUnit) {
            $billing = $this->fixed($context['qty'] ?? null, $context['unit_price'] ?? null, $discountPct);
            $formula = null;

            if ($billing !== null && $discountPct !== null && BigDecimal::of($discountPct)->isPositive()) {
                $formula = sprintf(
                    '%s x %s %s (after disc. %s%%)',
                    rtrim(rtrim((string) ($context['qty'] ?? '1'), '0'), '.'),
                    $currency,
                    number_format((float) $context['unit_price'], 2, '.', ','),
                    rtrim(rtrim((string) $discountPct, '0'), '.'),
                );
            }

            if ($billing !== null && $deductionRaw !== null && is_numeric($deductionRaw) && BigDecimal::of((string) $deductionRaw)->isPositive()) {
                $deduction = BigDecimal::of((string) $deductionRaw)->toScale(2, RoundingMode::HalfUp);
                $net = BigDecimal::of($billing)->minus($deduction);
                $billing = (string) ($net->isNegative() ? BigDecimal::zero()->toScale(2) : $net);
                $formula = trim(($formula ? $formula.' ' : '').sprintf(
                    '- %s %s (%s)',
                    $currency,
                    number_format((float) (string) $deduction, 2, '.', ','),
                    $deductionNote !== '' ? $deductionNote : 'deduction',
                ));
            }

            return ['billing_amount' => $billing, 'formula_text' => $formula];
        }

        if ($type === ServicePricingType::CostPlusPercent) {
            $billing = $this->costPlus($context['cost'] ?? null, $context['fee_pct'] ?? null, $discountPct);
            $formula = null;

            $costOriginal = $context['cost_original'] ?? null;
            $costCurrency = $context['cost_currency'] ?? null;
            $exchangeRate = $context['exchange_rate'] ?? null;

            if ($costOriginal !== null && $costCurrency !== null && $costCurrency !== $currency && $exchangeRate !== null && BigDecimal::of($exchangeRate)->isPositive() && ($context['cost'] ?? null) !== null) {
                $formula = sprintf(
                    '%s %s / %s = %s %s',
                    $costCurrency,
                    number_format((float) $costOriginal, 2, '.', ','),
                    rtrim(rtrim((string) $exchangeRate, '0'), '.'),
                    $currency,
                    number_format((float) $context['cost'], 2, '.', ','),
                );
            }

            if ($billing !== null && $deductionRaw !== null && is_numeric($deductionRaw) && BigDecimal::of((string) $deductionRaw)->isPositive()) {
                $deduction = BigDecimal::of((string) $deductionRaw)->toScale(2, RoundingMode::HalfUp);
                $net = BigDecimal::of($billing)->minus($deduction);
                $billing = (string) ($net->isNegative() ? BigDecimal::zero()->toScale(2) : $net);
                $formula = trim(($formula ? $formula.' ' : '').sprintf(
                    '- %s %s (%s)',
                    $currency,
                    number_format((float) (string) $deduction, 2, '.', ','),
                    $deductionNote !== '' ? $deductionNote : 'deduction',
                ));
            }

            return ['billing_amount' => $billing, 'formula_text' => $formula];
        }

        return ['billing_amount' => null, 'formula_text' => null];
    }

    /**
     * Mengonversi biaya vendor mata uang asal (`cost_original`) ke mata uang job order (`cost`)
     * dengan membagi kurs `exchange_rate` menggunakan pembulatan `HalfUp` dua desimal.
     *
     * @param  string|null  $costOriginal  Biaya dalam mata uang asal
     * @param  string|null  $costCurrency  Mata uang asal (`IDR`, `SGD`, `USD`)
     * @param  string  $targetCurrency  Mata uang job order
     * @param  string|null  $exchangeRate  Kurs konversi (`costOriginal / exchangeRate`)
     * @return string|null Biaya terkonversi skala 2 atau `null`
     */
    public function convertCost(?string $costOriginal, ?string $costCurrency, string $targetCurrency, ?string $exchangeRate): ?string
    {
        if ($costOriginal === null) {
            return null;
        }

        if ($costCurrency === null || $costCurrency === $targetCurrency) {
            return (string) BigDecimal::of($costOriginal)->toScale(2, RoundingMode::HalfUp);
        }

        if ($exchangeRate === null || ! BigDecimal::of($exchangeRate)->isPositive()) {
            return null;
        }

        return (string) BigDecimal::of($costOriginal)->dividedBy($exchangeRate, 2, RoundingMode::HalfUp);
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
    // 3. HELPER RUMUS DASAR (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Menghitung tagihan `fixed_unit` (`qty * unitPrice * (1 - discountPct / 100)`).
     */
    private function fixed(?string $qty, ?string $unitPrice, ?string $discountPct = null): ?string
    {
        if ($qty === null || $unitPrice === null) {
            return null;
        }

        $raw = BigDecimal::of($qty)->multipliedBy($unitPrice);

        return (string) $this->withDiscount($raw, $discountPct)->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * Menghitung tagihan `cost_plus_percent` (`cost * (1 + feePct / 100) * (1 - discountPct / 100)`).
     */
    private function costPlus(?string $cost, ?string $feePct, ?string $discountPct = null): ?string
    {
        if ($cost === null || $feePct === null) {
            return null;
        }

        // Dividing by 100 always terminates, so the factor is exact; the single rounding happens at the end.
        $factor = BigDecimal::of($feePct)->dividedByExact(100)->plus(1);
        $raw = BigDecimal::of($cost)->multipliedBy($factor);

        return (string) $this->withDiscount($raw, $discountPct)->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * Menerapkan faktor diskon `(1 - discount_pct / 100)` pada nominal mentah `BigDecimal`.
     */
    private function withDiscount(BigDecimal $raw, ?string $discountPct): BigDecimal
    {
        if ($discountPct === null || ! BigDecimal::of($discountPct)->isPositive()) {
            return $raw;
        }

        return $raw->multipliedBy(BigDecimal::one()->minus(BigDecimal::of($discountPct)->dividedByExact(100)));
    }
}
