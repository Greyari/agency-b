<?php

namespace App\Services;

use App\Enums\ServicePricingType;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Which catalog price applies to an item for a client, in a currency, on a day, and where it came from.
 * Knows nothing about HTTP: the quote endpoint and the Job Sheet (B5) both call it.
 *
 * Rows considered: this item, this currency, a period that covers the day (inclusive both ends, a missing end is
 * open-ended). A client row counts only when a client is given; the general row (no client) always counts.
 *
 * Sources: `client_price` (the client's own row), `general_price` (the general row, or for a cost-plus item the
 * item's own default fee, which is a catalog value too), `manual` (nothing applies: Finance types it in).
 */
class CatalogPricing
{
    /**
     * @return array{source: string, unit_price: string|null, fee_pct: string|null}
     */
    public function quote(ServiceItem $item, ?string $clientId, string $currency, CarbonInterface|string $date): array
    {
        $manual = ['source' => 'manual', 'unit_price' => null, 'fee_pct' => null];

        if ($item->pricing_type === ServicePricingType::AdHoc) {
            return $manual;
        }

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

        $clientRow = $clientId === null ? null : $rows->first(fn (ServiceItemPrice $row) => $row->client_id === $clientId);
        $generalRow = $rows->first(fn (ServiceItemPrice $row) => $row->client_id === null);

        if ($item->pricing_type === ServicePricingType::FixedUnit) {
            $row = $clientRow ?? $generalRow;

            return $row === null ? $manual : [
                'source' => $row === $clientRow ? 'client_price' : 'general_price',
                'unit_price' => $row->unit_price,
                'fee_pct' => null,
            ];
        }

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
}
