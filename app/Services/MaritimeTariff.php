<?php

namespace App\Services;

use App\Enums\ServicePricingType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * ============================================================================
 * Class MaritimeTariff
 * ============================================================================
 * Deskripsi: Sumber kebenaran tunggal untuk tabel tarif maritim resmi
 *            (BP Batam Escort Tug 8-tier, VTS 3-band, Pilotage, Portdues, Lightdues)
 *            serta kalkulator rumus `BigDecimal` dan pembentuk teks rumus (`formula_text`)
 *            pada job sheet dan modul General Quotation.
 *
 * RUMUS MARITIM (TANPA FLOAT):
 * 1. `gt_block_rate`    : `GT * rate_per_gt * ceil(max(1, days - dock_days_excluded) / period_days)`
 * 2. `fixed_plus_gt_min`: `max(min_per_trip, fixed_fee + var_rate * GT) * trips`
 * 3. `tiered_gt_flat`   : `tier_rate(GT, trade_type) * qty` (konversi FX bila beda mata uang)
 * 4. `tiered_gt_hourly` : `(fixed_idr + var_idr * GT) * max(min_hours * ways, hours) * tug_count / fx`
 * ============================================================================
 */
final class MaritimeTariff
{
    // ============================================================================
    // 1. TABEL TARIF RESMI BP BATAM & VTS (OFFICIAL TARIFF TABLES)
    // ============================================================================

    /**
     * Tabel resmi 8 tingkat tarif Escort / Assist Tug BP Batam (satuan IDR/jam).
     * Sumber: General Quotation PT. Awak Samudera Transportasi (20 June 2025).
     *
     * @var list<array{min_gt: int, max_gt: int|null, label: string, foreign_fixed: string, foreign_var: string, domestic_fixed: string, domestic_var: string}>
     */
    public const ESCORT_TUG_TIERS = [
        ['min_gt' => 0, 'max_gt' => 3500, 'label' => '0 – 3,500 GT', 'foreign_fixed' => '3062400', 'foreign_var' => '120', 'domestic_fixed' => '481500', 'domestic_var' => '10'],
        ['min_gt' => 3501, 'max_gt' => 8000, 'label' => '3,501 – 8,000 GT', 'foreign_fixed' => '7431600', 'foreign_var' => '120', 'domestic_fixed' => '750000', 'domestic_var' => '10'],
        ['min_gt' => 8001, 'max_gt' => 14000, 'label' => '8,001 – 14,000 GT', 'foreign_fixed' => '11233200', 'foreign_var' => '120', 'domestic_fixed' => '1166000', 'domestic_var' => '10'],
        ['min_gt' => 14001, 'max_gt' => 18000, 'label' => '14,001 – 18,000 GT', 'foreign_fixed' => '14902800', 'foreign_var' => '120', 'domestic_fixed' => '1577500', 'domestic_var' => '10'],
        ['min_gt' => 18001, 'max_gt' => 26000, 'label' => '18,001 – 26,000 GT', 'foreign_fixed' => '23047200', 'foreign_var' => '120', 'domestic_fixed' => '2333000', 'domestic_var' => '10'],
        ['min_gt' => 26001, 'max_gt' => 40000, 'label' => '26,001 – 40,000 GT', 'foreign_fixed' => '24486000', 'foreign_var' => '120', 'domestic_fixed' => '2660500', 'domestic_var' => '10'],
        ['min_gt' => 40001, 'max_gt' => 75000, 'label' => '40,001 – 75,000 GT', 'foreign_fixed' => '25786400', 'foreign_var' => '120', 'domestic_fixed' => '3031000', 'domestic_var' => '10'],
        ['min_gt' => 75001, 'max_gt' => null, 'label' => '> 75,000 GT', 'foreign_fixed' => '30927600', 'foreign_var' => '120', 'domestic_fixed' => '3616500', 'domestic_var' => '10'],
    ];

    /**
     * Tabel 3 tingkat tarif VTS (Vessel Traffic Service) Batam per call/trip.
     *
     * @var list<array{min_gt: int, max_gt: int|null, label: string, foreign_rate: string, domestic_rate: string}>
     */
    public const VTS_TIERS = [
        ['min_gt' => 300, 'max_gt' => 3500, 'label' => '300 – 3,500 GT', 'foreign_rate' => '45.00', 'domestic_rate' => '150000.00'],
        ['min_gt' => 3501, 'max_gt' => 10000, 'label' => '3,501 – 10,000 GT', 'foreign_rate' => '60.00', 'domestic_rate' => '200000.00'],
        ['min_gt' => 10001, 'max_gt' => null, 'label' => '> 10,000 GT', 'foreign_rate' => '75.00', 'domestic_rate' => '250000.00'],
    ];

    // ============================================================================
    // 2. DISPATCH PERHITUNGAN RUMUS MARITIM (PUBLIC API)
    // ============================================================================

    /**
     * Menghitung nominal tagihan dan teks penjelasan rumus untuk 4 tipe tarif maritim.
     *
     * @param  ServicePricingType  $type  Tipe tarif maritim
     * @param  array<string, mixed>  $context  Konteks item (`currency`, `gt`, `trade_type`, `qty`, `unit_price`, `discount_pct`, `dock_days_excluded`, `exchange_rate`, `config`, `params`)
     * @return array{billing_amount: string|null, formula_text: string|null} Hasil perhitungan & teks rumus
     */
    public function calculate(ServicePricingType $type, array $context): array
    {
        return match ($type) {
            ServicePricingType::GtBlockRate => $this->gtBlockRate($context),
            ServicePricingType::FixedPlusGtMin => $this->fixedPlusGtMin($context),
            ServicePricingType::TieredGtFlat => $this->tieredGtFlat($context),
            ServicePricingType::TieredGtHourly => $this->tieredGtHourly($context),
            ServicePricingType::CustomFormula => $this->customFormula($context),
            default => ['billing_amount' => null, 'formula_text' => null],
        };
    }

    // ============================================================================
    // 3. IMPLEMENTASI EMPAT RUMUS TARIF MARITIM (FORMULA ENGINES)
    // ============================================================================

    /**
     * Rumus `gt_block_rate`: Portdues (per 10 hari, mendukung `dock_days_excluded`) dan Lightdues (per 30 hari).
     *
     * @param  array<string, mixed>  $ctx
     * @return array{billing_amount: string|null, formula_text: string|null}
     */
    private function gtBlockRate(array $ctx): array
    {
        $config = $ctx['config'] ?? [];
        $params = $ctx['params'] ?? [];
        $gt = $this->decimalOrNull($params['gt'] ?? $ctx['gt'] ?? null);
        $rate = $this->decimalOrNull($params['rate_per_gt'] ?? $config['rate_per_gt'] ?? $ctx['unit_price'] ?? null);

        if ($gt === null || $rate === null) {
            return ['billing_amount' => null, 'formula_text' => null];
        }

        $periodDays = max(1, (int) ($params['period_days'] ?? $config['period_days'] ?? 10));
        $dockExcluded = max(0, (int) ($ctx['dock_days_excluded'] ?? $params['dock_days_excluded'] ?? 0));
        $currency = (string) ($ctx['currency'] ?? 'USD');

        if (isset($params['days']) && is_numeric($params['days'])) {
            $rawDays = max(1, (int) ceil((float) $params['days']));
            $billableDays = max(1, $rawDays - $dockExcluded);
            $periods = (string) max(1, (int) ceil($billableDays / $periodDays));
        } elseif (isset($params['periods']) && is_numeric($params['periods'])) {
            $periods = (string) $params['periods'];
        } else {
            $periods = (string) ($ctx['qty'] ?? '1');
        }

        $multiplierPct = $this->resolveMultiplier($params, $config);
        $raw = $gt->multipliedBy($rate)->multipliedBy($periods)->multipliedBy($multiplierPct->dividedByExact(100));
        $discountPct = $this->decimalOrNull($ctx['discount_pct'] ?? null);
        $deduction = $this->resolveDeduction($params);
        $amount = $this->finalize($raw, $discountPct, $deduction);

        $formula = sprintf(
            '%s x %s GR (Gross Ton) x %s %s x %s%% (%dd)%s%s%s',
            $this->trimDecimals($periods, 3),
            $this->fmtNumber($gt),
            $currency,
            $this->trimDecimals((string) $rate, 3),
            $this->trimDecimals((string) $multiplierPct, 2),
            $periodDays,
            $dockExcluded > 0 ? " (excl. {$dockExcluded} dock days)" : '',
            $this->discountSuffix($discountPct),
            $this->deductionSuffix($currency, $deduction, $params['deduction_note'] ?? null),
        );

        return ['billing_amount' => $amount, 'formula_text' => $formula];
    }

    /**
     * Rumus `fixed_plus_gt_min`: Pilotage (`max(min_per_trip * trips, (fixed * trips + var * GR * trips) * multiplier_pct / 100)`).
     *
     * @param  array<string, mixed>  $ctx
     * @return array{billing_amount: string|null, formula_text: string|null}
     */
    private function fixedPlusGtMin(array $ctx): array
    {
        $config = $ctx['config'] ?? [];
        $params = $ctx['params'] ?? [];
        $gt = $this->decimalOrNull($params['gt'] ?? $ctx['gt'] ?? null);

        if ($gt === null) {
            return ['billing_amount' => null, 'formula_text' => null];
        }

        $currency = (string) ($ctx['currency'] ?? 'USD');
        $fixed = $this->decimalOrNull($params['fixed_fee'] ?? $config['fixed_fee'] ?? '227.00') ?? BigDecimal::zero();
        $var = $this->decimalOrNull($params['var_rate'] ?? $config['var_rate'] ?? $ctx['unit_price'] ?? '0.045') ?? BigDecimal::zero();
        $minTrip = $this->decimalOrNull($params['min_per_trip'] ?? $config['min_per_trip'] ?? '520.00') ?? BigDecimal::zero();
        $trips = $this->decimalOrNull($params['trips'] ?? $ctx['qty'] ?? '1') ?? BigDecimal::one();

        $multiplierPct = $this->resolveMultiplier($params, $config);
        $multFactor = $multiplierPct->dividedByExact(100);
        $calculatedTotal = $trips->multipliedBy($fixed->plus($var->multipliedBy($gt)))->multipliedBy($multFactor);
        $floorTotal = $minTrip->multipliedBy($trips);
        $usedMin = $floorTotal->isGreaterThan($calculatedTotal);
        $effectiveTotal = $usedMin ? $floorTotal : $calculatedTotal;

        $discountPct = $this->decimalOrNull($ctx['discount_pct'] ?? null);
        $deduction = $this->resolveDeduction($params);
        $amount = $this->finalize($effectiveTotal, $discountPct, $deduction);

        $multStr = $this->trimDecimals((string) $multiplierPct, 2);
        $tripsStr = $this->trimDecimals((string) $trips, 3);

        $formula = sprintf(
            'Fixed Tariff : %s x %s %s x %s%% + Variable Tariff : %s x %s GR (Gross Ton) x %s x %s%%%s%s%s',
            $tripsStr,
            $currency,
            $this->fmtMoney($fixed),
            $multStr,
            $tripsStr,
            $this->fmtNumber($gt),
            $this->trimDecimals((string) $var, 4),
            $multStr,
            $usedMin ? sprintf(' (Min %s %s/trip)', $currency, $this->fmtMoney($minTrip)) : '',
            $this->discountSuffix($discountPct),
            $this->deductionSuffix($currency, $deduction, $params['deduction_note'] ?? null),
        );

        return ['billing_amount' => $amount, 'formula_text' => $formula];
    }

    /**
     * Rumus `tiered_gt_flat`: VTS Fee 3 band (`foreign` USD atau `domestic` IDR -> konversi FX bila perlu).
     *
     * @param  array<string, mixed>  $ctx
     * @return array{billing_amount: string|null, formula_text: string|null}
     */
    private function tieredGtFlat(array $ctx): array
    {
        $config = $ctx['config'] ?? [];
        $params = $ctx['params'] ?? [];
        $gt = $this->decimalOrNull($params['gt'] ?? $ctx['gt'] ?? null);

        if ($gt === null) {
            return ['billing_amount' => null, 'formula_text' => null];
        }

        $trade = ($params['trade_type'] ?? $ctx['trade_type'] ?? 'foreign') === 'domestic' ? 'domestic' : 'foreign';
        $tiers = is_array($config['tiers'] ?? null) && $config['tiers'] !== [] ? $config['tiers'] : self::VTS_TIERS;
        $tier = $this->pickTier($tiers, $gt);

        if ($tier === null) {
            return ['billing_amount' => null, 'formula_text' => null];
        }

        $rawRate = $params['rate'] ?? ($trade === 'domestic'
            ? ($tier['domestic_rate'] ?? $tier['rate'] ?? $tier['foreign_rate'] ?? null)
            : ($tier['foreign_rate'] ?? $tier['rate'] ?? null));
        $rate = $this->decimalOrNull($rawRate);

        if ($rate === null) {
            return ['billing_amount' => null, 'formula_text' => null];
        }

        $tariffCurrency = (string) ($config['tariff_currency'] ?? ($trade === 'domestic' && isset($tier['domestic_rate']) ? 'IDR' : 'USD'));
        $currency = (string) ($ctx['currency'] ?? 'USD');
        $qty = $this->decimalOrNull($ctx['qty'] ?? '1') ?? BigDecimal::one();
        $multiplierPct = $this->resolveMultiplier($params, $config);
        $total = $rate->multipliedBy($qty)->multipliedBy($multiplierPct->dividedByExact(100));
        $fx = null;

        if ($tariffCurrency !== $currency) {
            $fx = $this->decimalOrNull($params['exchange_rate'] ?? $ctx['exchange_rate'] ?? $config['exchange_rate'] ?? null);

            if ($fx === null || ! $fx->isPositive()) {
                return ['billing_amount' => null, 'formula_text' => null];
            }

            $total = $total->dividedBy($fx, 6, RoundingMode::HalfUp);
        }

        $discountPct = $this->decimalOrNull($ctx['discount_pct'] ?? null);
        $deduction = $this->resolveDeduction($params);
        $amount = $this->finalize($total, $discountPct, $deduction);
        $tierLabel = (string) ($tier['label'] ?? '');
        $fxPart = $fx !== null ? ' / '.$this->fmtNumber($fx) : '';

        $formula = sprintf(
            '%s GR (Gross Ton) (%s, %s): %s %s x %s x %s%%%s%s%s',
            $this->fmtNumber($gt),
            $tierLabel,
            ucfirst($trade),
            $tariffCurrency,
            $this->fmtMoney($rate),
            $this->trimDecimals((string) $qty, 3),
            $this->trimDecimals((string) $multiplierPct, 2),
            $fxPart,
            $this->discountSuffix($discountPct),
            $this->deductionSuffix($currency, $deduction, $params['deduction_note'] ?? null),
        );

        return ['billing_amount' => $amount, 'formula_text' => $formula];
    }

    /**
     * Rumus `tiered_gt_hourly`: Escort / Assist Tug BP Batam 8-tier (min `2.17 hrs/way`, IDR -> konversi FX).
     *
     * @param  array<string, mixed>  $ctx
     * @return array{billing_amount: string|null, formula_text: string|null}
     */
    private function tieredGtHourly(array $ctx): array
    {
        $config = $ctx['config'] ?? [];
        $params = $ctx['params'] ?? [];
        $gt = $this->decimalOrNull($params['gt'] ?? $ctx['gt'] ?? null);

        if ($gt === null) {
            return ['billing_amount' => null, 'formula_text' => null];
        }

        $trade = ($params['trade_type'] ?? $ctx['trade_type'] ?? 'foreign') === 'domestic' ? 'domestic' : 'foreign';
        $tiers = is_array($config['tiers'] ?? null) && $config['tiers'] !== [] ? $config['tiers'] : self::ESCORT_TUG_TIERS;
        $tier = $this->pickTier($tiers, $gt);

        if ($tier === null) {
            return ['billing_amount' => null, 'formula_text' => null];
        }

        $fixed = $this->decimalOrNull($trade === 'domestic' ? ($tier['domestic_fixed'] ?? '0') : ($tier['foreign_fixed'] ?? '0')) ?? BigDecimal::zero();
        $var = $this->decimalOrNull($trade === 'domestic' ? ($tier['domestic_var'] ?? '0') : ($tier['foreign_var'] ?? '0')) ?? BigDecimal::zero();
        $ways = $this->decimalOrNull($params['ways'] ?? $config['default_ways'] ?? '1') ?? BigDecimal::one();
        $tugCount = $this->decimalOrNull($params['tug_count'] ?? '1') ?? BigDecimal::one();
        $minPerWay = $this->decimalOrNull($params['min_hours_per_way'] ?? $config['min_hours_per_way'] ?? '2.17') ?? BigDecimal::of('2.17');

        $minHours = $minPerWay->multipliedBy($ways);
        $actualHours = $this->decimalOrNull($params['hours'] ?? $ctx['qty'] ?? (string) $minHours) ?? $minHours;
        $billableHours = $actualHours->isLessThan($minHours) ? $minHours : $actualHours;

        $multiplierPct = $this->resolveMultiplier($params, $config);
        $hourlyIdr = $fixed->plus($var->multipliedBy($gt));
        $total = $hourlyIdr->multipliedBy($billableHours)->multipliedBy($tugCount)->multipliedBy($multiplierPct->dividedByExact(100));

        $tariffCurrency = (string) ($config['tariff_currency'] ?? 'IDR');
        $currency = (string) ($ctx['currency'] ?? 'USD');
        $fx = null;

        if ($tariffCurrency !== $currency) {
            $fx = $this->decimalOrNull($params['exchange_rate'] ?? $ctx['exchange_rate'] ?? $config['exchange_rate'] ?? null);

            if ($fx === null || ! $fx->isPositive()) {
                return ['billing_amount' => null, 'formula_text' => null];
            }

            $total = $total->dividedBy($fx, 6, RoundingMode::HalfUp);
        }

        $discountPct = $this->decimalOrNull($ctx['discount_pct'] ?? null);
        $deduction = $this->resolveDeduction($params);
        $amount = $this->finalize($total, $discountPct, $deduction);

        $formula = sprintf(
            '(%s %s + %s x %s GR (Gross Ton)) x %s hrs x %s%%%s%s%s%s',
            $tariffCurrency,
            $this->fmtNumber($fixed),
            $this->trimDecimals((string) $var, 2),
            $this->fmtNumber($gt),
            $this->trimDecimals((string) $billableHours, 2),
            $this->trimDecimals((string) $multiplierPct, 2),
            $tugCount->isGreaterThan(1) ? ' x '.$this->trimDecimals((string) $tugCount, 0).' tugs' : '',
            $fx !== null ? ' / '.$this->fmtNumber($fx) : '',
            $this->discountSuffix($discountPct),
            $this->deductionSuffix($currency, $deduction, $params['deduction_note'] ?? null),
        );

        return ['billing_amount' => $amount, 'formula_text' => $formula];
    }

    /**
     * Rumus bebas (`custom_formula`): mengevaluasi ekspresi matematika aman
     * (tanpa `eval`) menggunakan variabel kapal (`GT`, `hari`/`days`, `trip`/`trips`,
     * `jam`/`hours`, `qty`, `loa`).
     *
     * @param  array<string, mixed>  $ctx
     * @return array{billing_amount: string|null, formula_text: string|null}
     */
    private function customFormula(array $ctx): array
    {
        $config = $ctx['config'] ?? [];
        $params = $ctx['params'] ?? [];
        $expression = is_string($config['expression'] ?? null) ? trim($config['expression']) : '';

        if ($expression === '') {
            return ['billing_amount' => null, 'formula_text' => null];
        }

        $gt = (float) ($params['gt'] ?? $ctx['gt'] ?? 0);
        $days = (float) ($params['days'] ?? 1);
        $trips = (float) ($params['trips'] ?? $ctx['qty'] ?? 1);
        $hours = (float) ($params['hours'] ?? 1);
        $qty = (float) ($ctx['qty'] ?? 1);
        $loa = (float) ($params['loa'] ?? 0);

        $vars = [
            'gt' => $gt,
            'gr' => $gt,
            'hari' => $days,
            'days' => $days,
            'trip' => $trips,
            'trips' => $trips,
            'jam' => $hours,
            'hours' => $hours,
            'qty' => $qty,
            'loa' => $loa,
        ];

        $evaluated = $this->evaluateSafeExpression($expression, $vars);
        if ($evaluated === null || ! is_finite($evaluated) || $evaluated < 0) {
            return ['billing_amount' => null, 'formula_text' => $expression];
        }

        $currency = (string) ($ctx['currency'] ?? 'USD');
        $raw = BigDecimal::of(number_format($evaluated, 6, '.', ''));
        $discountPct = $this->decimalOrNull($ctx['discount_pct'] ?? null);
        $deduction = $this->resolveDeduction($params);
        $amount = $this->finalize($raw, $discountPct, $deduction);

        $formula = sprintf(
            '%s = %s %s%s%s',
            $expression,
            $currency,
            $amount,
            $this->discountSuffix($discountPct),
            $this->deductionSuffix($currency, $deduction, $params['deduction_note'] ?? null),
        );

        return ['billing_amount' => $amount, 'formula_text' => $formula];
    }

    /**
     * Parser aritmetika recursive-descent aman (tanpa `eval`) untuk `+ - * / ( )`,
     * angka desimal, variabel, serta fungsi `ceil`, `floor`, `round`, `max`, `min`.
     *
     * @param  array<string, float>  $vars
     */
    private function evaluateSafeExpression(string $expr, array $vars): ?float
    {
        $normalized = str_replace(['×', '÷', ','], ['*', '/', ','], $expr);
        preg_match_all('/\d+(?:\.\d+)?|[a-zA-Z_][a-zA-Z0-9_]*|[+\-*\/(),]|\S/', $normalized, $matches);
        $tokens = $matches[0] ?? [];
        if ($tokens === []) {
            return null;
        }

        $pos = 0;
        $count = count($tokens);

        $parseExpr = null;
        $parseTerm = null;
        $parseFactor = null;

        $parseFactor = function () use (&$pos, $count, $tokens, $vars, &$parseExpr, &$parseFactor): ?float {
            if ($pos >= $count) {
                return null;
            }

            $tok = $tokens[$pos];

            if ($tok === '+') {
                $pos++;

                return $parseFactor();
            }

            if ($tok === '-') {
                $pos++;
                $val = $parseFactor();

                return $val === null ? null : -$val;
            }

            if ($tok === '(') {
                $pos++;
                $val = $parseExpr();
                if ($val === null || $pos >= $count || $tokens[$pos] !== ')') {
                    return null;
                }
                $pos++;

                return $val;
            }

            if (is_numeric($tok)) {
                $pos++;

                return (float) $tok;
            }

            if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $tok) === 1) {
                $name = strtolower($tok);
                $pos++;

                if ($pos < $count && $tokens[$pos] === '(') {
                    $pos++;
                    $args = [];
                    if ($pos < $count && $tokens[$pos] !== ')') {
                        while (true) {
                            $arg = $parseExpr();
                            if ($arg === null) {
                                return null;
                            }
                            $args[] = $arg;
                            if ($pos < $count && $tokens[$pos] === ',') {
                                $pos++;

                                continue;
                            }
                            break;
                        }
                    }
                    if ($pos >= $count || $tokens[$pos] !== ')') {
                        return null;
                    }
                    $pos++;

                    return match ($name) {
                        'ceil' => count($args) === 1 ? ceil($args[0]) : null,
                        'floor' => count($args) === 1 ? floor($args[0]) : null,
                        'round' => count($args) === 1 ? round($args[0]) : null,
                        'max' => count($args) >= 2 ? max($args) : null,
                        'min' => count($args) >= 2 ? min($args) : null,
                        default => null,
                    };
                }

                return array_key_exists($name, $vars) ? $vars[$name] : null;
            }

            return null;
        };

        $parseTerm = function () use (&$pos, $count, $tokens, &$parseFactor): ?float {
            $left = $parseFactor();
            if ($left === null) {
                return null;
            }

            while ($pos < $count && ($tokens[$pos] === '*' || $tokens[$pos] === '/')) {
                $op = $tokens[$pos++];
                $right = $parseFactor();
                if ($right === null) {
                    return null;
                }
                if ($op === '*') {
                    $left *= $right;
                } else {
                    if ($right == 0.0) {
                        return null;
                    }
                    $left /= $right;
                }
            }

            return $left;
        };

        $parseExpr = function () use (&$pos, $count, $tokens, &$parseTerm): ?float {
            $left = $parseTerm();
            if ($left === null) {
                return null;
            }

            while ($pos < $count && ($tokens[$pos] === '+' || $tokens[$pos] === '-')) {
                $op = $tokens[$pos++];
                $right = $parseTerm();
                if ($right === null) {
                    return null;
                }
                $left = $op === '+' ? $left + $right : $left - $right;
            }

            return $left;
        };

        $result = $parseExpr();

        return $pos === $count ? $result : null;
    }

    // ============================================================================
    // 4. HELPER BAND TARIF, DISKON & PEMFORMATAN TEKS (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memilih band tarif pertama yang `max_gt`-nya mencakup `$gt`.
     *
     * @param  array<int, array<string, mixed>>  $tiers
     * @return array<string, mixed>|null
     */
    private function pickTier(array $tiers, BigDecimal $gt): ?array
    {
        foreach ($tiers as $tier) {
            $max = $tier['max_gt'] ?? null;

            if ($max === null || $gt->isLessThanOrEqualTo((string) $max)) {
                return $tier;
            }
        }

        return $tiers[array_key_last($tiers)] ?? null;
    }

    /**
     * Menerapkan diskon persentase (bila > 0) serta potongan pihak ketiga (`deduction_amount`),
     * lalu membulatkan ke skala 2 `HalfUp` dengan batas minimum `0.00`.
     */
    private function finalize(BigDecimal $raw, ?BigDecimal $discountPct, ?BigDecimal $deduction = null): string
    {
        $net = ($discountPct !== null && $discountPct->isPositive())
            ? $raw->multipliedBy(BigDecimal::one()->minus($discountPct->dividedByExact(100)))
            : $raw;

        $rounded = $net->toScale(2, RoundingMode::HalfUp);

        if ($deduction !== null && $deduction->isPositive()) {
            $rounded = $rounded->minus($deduction)->toScale(2, RoundingMode::HalfUp);

            if ($rounded->isNegative()) {
                $rounded = BigDecimal::zero()->toScale(2);
            }
        }

        return (string) $rounded;
    }

    /**
     * Resolusi persentase pengali (`multiplier_pct`, bawaan 100%, batas 0..1000).
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $config
     */
    private function resolveMultiplier(array $params, array $config): BigDecimal
    {
        $raw = $params['multiplier_pct'] ?? $config['multiplier_pct'] ?? '100';
        $val = $this->decimalOrNull($raw) ?? BigDecimal::of('100');

        if ($val->isNegative()) {
            return BigDecimal::zero();
        }

        if ($val->isGreaterThan('1000')) {
            return BigDecimal::of('1000');
        }

        return $val;
    }

    /**
     * Resolusi potongan pihak ketiga opsional (`deduction_amount >= 0`).
     *
     * @param  array<string, mixed>  $params
     */
    private function resolveDeduction(array $params): ?BigDecimal
    {
        $val = $this->decimalOrNull($params['deduction_amount'] ?? null);

        return ($val !== null && $val->isPositive()) ? $val : null;
    }

    private function deductionSuffix(string $currency, ?BigDecimal $deduction, mixed $note): string
    {
        if ($deduction === null || ! $deduction->isPositive()) {
            return '';
        }

        $reason = is_string($note) && trim($note) !== '' ? trim($note) : 'deduction';

        return sprintf(' - %s %s (%s)', $currency, $this->fmtMoney($deduction), $reason);
    }

    private function decimalOrNull(mixed $value): ?BigDecimal
    {
        if ($value === null || $value === '') {
            return null;
        }

        return BigDecimal::of((string) $value);
    }

    private function discountSuffix(?BigDecimal $discountPct): string
    {
        if ($discountPct === null || ! $discountPct->isPositive()) {
            return '';
        }

        return ' (after disc. '.$this->trimDecimals((string) $discountPct, 2).'%)';
    }

    private function fmtMoney(BigDecimal $value): string
    {
        return number_format((float) (string) $value->toScale(2, RoundingMode::HalfUp), 2, '.', ',');
    }

    private function fmtNumber(BigDecimal $value): string
    {
        $scale0 = $value->toScale(2, RoundingMode::HalfUp);
        $raw = (string) $scale0;

        if (str_ends_with($raw, '.00')) {
            return number_format((float) $raw, 0, '.', ',');
        }

        return $this->trimDecimals(number_format((float) $raw, 2, '.', ','), 2);
    }

    private function trimDecimals(string $value, int $maxScale): string
    {
        if (! str_contains($value, '.')) {
            return $value;
        }

        $rounded = (string) BigDecimal::of(str_replace(',', '', $value))->toScale($maxScale, RoundingMode::HalfUp);

        if (str_contains($value, ',')) {
            $parts = explode('.', $rounded);
            $int = number_format((int) $parts[0]);
            $dec = isset($parts[1]) ? rtrim($parts[1], '0') : '';

            return $dec === '' ? $int : "{$int}.{$dec}";
        }

        return rtrim(rtrim($rounded, '0'), '.');
    }
}
