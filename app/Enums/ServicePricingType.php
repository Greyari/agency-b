<?php

namespace App\Enums;

/**
 * How a catalog item is priced. An enum in code, not a table: each type has its own arithmetic (B5 bills it),
 * so a new type is a code change anyway.
 */
enum ServicePricingType: string
{
    /** quantity x unit price. */
    case FixedUnit = 'fixed_unit';

    /** vendor cost x (1 + fee %). */
    case CostPlusPercent = 'cost_plus_percent';

    /** Finance types the billable amount by hand. No price list. */
    case AdHoc = 'ad_hoc';
}
