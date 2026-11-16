<?php

namespace App\Enums;

/**
 * Where an item's price (or, for a cost-plus item, its fee) came from. `client_price` and `general_price` are the two
 * catalog lookups (CatalogPricing); `manual` is typed by a person, whether because the catalog had nothing or because it
 * was overridden with a reason.
 */
enum PriceSource: string
{
    case ClientPrice = 'client_price';
    case GeneralPrice = 'general_price';
    case Manual = 'manual';
}
