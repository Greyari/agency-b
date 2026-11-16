<?php

namespace App\Services;

use App\Enums\ServicePricingType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The arithmetic of a job-sheet item, from plain values: no model, no request, no database. Money never touches a float:
 * every value arrives as a decimal string, is multiplied exactly and rounded once, half up, to the cent.
 *
 * Brick\Math is a dependency of laravel/framework (bcmath is not enabled on every machine the suite runs on).
 */
class JobSheetPricing
{
    /** The largest amount a decimal(15,2) column holds. */
    public const MAX_AMOUNT = '9999999999999.99';

    /**
     * What the item bills, or null when it cannot be computed (yet): a fixed-unit item without a unit price, a cost-plus
     * item without its cost or fee, and every ad-hoc or catalog-less item, whose amount a person types.
     *
     *   fixed_unit        qty x unit price
     *   cost_plus_percent cost x (1 + fee / 100)
     *
     * The result may exceed MAX_AMOUNT; whoever stores it checks (see exceedsCeiling()).
     */
    public function computedBilling(?ServicePricingType $type, ?string $qty, ?string $unitPrice, ?string $cost, ?string $feePct): ?string
    {
        return match ($type) {
            ServicePricingType::FixedUnit => $this->fixed($qty, $unitPrice),
            ServicePricingType::CostPlusPercent => $this->costPlus($cost, $feePct),
            default => null,
        };
    }

    /** Whether an amount is too large for the column. A null amount is not. */
    public function exceedsCeiling(?string $amount): bool
    {
        return $amount !== null && BigDecimal::of($amount)->isGreaterThan(self::MAX_AMOUNT);
    }

    /** Two decimal strings are the same number whatever their spelling (`10`, `10.0`, `10.00`). Null equals only null. */
    public function sameNumber(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return BigDecimal::of($a)->isEqualTo($b);
    }

    private function fixed(?string $qty, ?string $unitPrice): ?string
    {
        if ($qty === null || $unitPrice === null) {
            return null;
        }

        return (string) BigDecimal::of($qty)->multipliedBy($unitPrice)->toScale(2, RoundingMode::HalfUp);
    }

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
