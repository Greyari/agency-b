<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ChecksCostVisibility;
use App\Enums\ServicePricingType;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The dated prices of a catalog item: one client's, or the general price (no client), per currency, each for an
 * inclusive period. Two periods of the same item, client and currency may not overlap.
 *
 * Same conventions as ServiceItemController: camelCase payload and 422 keys, snake_case responses, partial PUT,
 * `fee_pct` only for a caller with `costs.view`.
 */
class ServiceItemPriceController extends Controller
{
    use ChecksCostVisibility;

    /** The payload keys a request may carry. */
    private const KEYS = ['clientId', 'currency', 'unitPrice', 'feePct', 'validFrom', 'validTo', 'notes'];

    /** Dates outside this window are refused: PostgreSQL has no year 0 (22008) and a year 10000 is a typo. */
    private const EARLIEST = '1900-01-01';

    private const LATEST = '2999-12-31';

    /** General price first, then by client name, currency and newest start. */
    public function index(Request $request, ServiceItem $item): JsonResponse
    {
        $canSeeCosts = $this->canSeeCosts($request);

        $prices = $item->prices()
            ->with('client:id,name')
            ->orderByRaw('client_id IS NOT NULL')
            ->orderBy(Client::withTrashed()->select('name')->whereColumn('clients.id', 'service_item_prices.client_id'))
            ->orderBy('currency')
            ->orderByDesc('valid_from')
            ->orderBy('id')
            ->get()
            ->each(fn (ServiceItemPrice $price) => $this->withoutCosts($price, $canSeeCosts));

        return response()->json(['data' => $prices]);
    }

    public function store(Request $request, ServiceItem $item): JsonResponse
    {
        $price = DB::transaction(function () use ($request, $item) {
            // The row lock serialises every writer of this item's price list, so two requests cannot both pass the
            // overlap check and then both insert. Everything the validation reads about the item is read after it.
            $locked = ServiceItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            $data = $this->validatePayload($request, $locked);
            $this->assertNoOverlap($locked, $data);

            $price = new ServiceItemPrice($data + ['service_item_id' => $locked->id]);
            $price->created_by = $request->user()?->name;
            $price->save();

            return $price;
        });

        return response()->json(['data' => $this->present($price, $request)], 201);
    }

    public function update(Request $request, ServiceItemPrice $price): JsonResponse
    {
        $price = DB::transaction(function () use ($request, $price) {
            $locked = ServiceItem::whereKey($price->service_item_id)->lockForUpdate()->firstOrFail();
            $price->refresh(); // it may have changed (or gone) while this request waited for the lock

            $data = $this->validatePayload($request, $locked, $price);
            $this->assertNoOverlap($locked, $data, $price->id);

            $price->updated_by = $request->user()?->name;
            $price->update($data);

            return $price;
        });

        return response()->json(['data' => $this->present($price, $request)]);
    }

    public function destroy(ServiceItemPrice $price): Response
    {
        $price->delete();

        return response()->noContent();
    }

    private function present(ServiceItemPrice $price, Request $request): ServiceItemPrice
    {
        $price->refresh()->load('client:id,name');

        return $this->withoutCosts($price, $this->canSeeCosts($request));
    }

    private function withoutCosts(ServiceItemPrice $price, bool $canSeeCosts): ServiceItemPrice
    {
        return $canSeeCosts ? $price : $price->makeHidden('fee_pct');
    }

    /**
     * Validates what the price will be AFTER this request (an absent key keeps the current value, an explicit null or
     * '' clears it), against the rules of the item's pricing type.
     *
     * @return array<string, mixed> column => value
     */
    private function validatePayload(Request $request, ServiceItem $item, ?ServiceItemPrice $current = null): array
    {
        if ($item->pricing_type === ServicePricingType::AdHoc) {
            throw ValidationException::withMessages(['item' => ['Ad-hoc items have no price list.']]);
        }

        $input = $request->all();

        $candidate = $current === null ? [] : [
            'clientId' => $current->client_id,
            'currency' => $current->currency,
            'unitPrice' => $current->unit_price,
            'feePct' => $current->fee_pct,
            'validFrom' => $current->valid_from->format('Y-m-d'),
            'validTo' => $current->valid_to?->format('Y-m-d'),
            'notes' => $current->notes,
        ];

        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $input)) {
                $candidate[$key] = $this->clean($input[$key]);
            }
        }

        $rules = [
            // `uuid` before `exists`: on PostgreSQL an `exists` query with a malformed id is a 500, not "does not exist".
            'clientId' => ['bail', 'nullable', 'uuid', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'currency' => ['required', Rule::in(Invoice::CURRENCIES)],
            'validFrom' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:'.self::EARLIEST, 'before_or_equal:'.self::LATEST],
            'validTo' => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:validFrom', 'before_or_equal:'.self::LATEST],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];

        // Ceilings keep PostgreSQL from raising 22003 (numeric field overflow) on decimal(15,2) / decimal(5,2); at most two
        // decimals keep the databases agreeing (PostgreSQL rounds a third one on write, SQLite stores it verbatim).
        if ($item->pricing_type === ServicePricingType::FixedUnit) {
            $rules['unitPrice'] = ['bail', 'required', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'];
            $rules['feePct'] = ['bail', 'nullable', 'prohibited'];
        } else {
            $rules['unitPrice'] = ['bail', 'nullable', 'prohibited'];
            $rules['feePct'] = ['bail', 'nullable', 'numeric', 'min:0', 'max:999.99', 'decimal:0,2'];
        }

        $validated = Validator::make($candidate, $rules, [
            'unitPrice.required' => 'A fixed-unit item needs a unit price.',
            'unitPrice.prohibited' => 'A cost-plus item has a fee percentage, not a unit price.',
            'feePct.prohibited' => 'A fixed-unit item has a unit price, not a fee percentage.',
            'validTo.after_or_equal' => 'The end of the period may not be before its start.',
        ])->validate();

        return [
            'client_id' => $validated['clientId'] ?? null,
            'currency' => $validated['currency'],
            'unit_price' => $validated['unitPrice'] ?? null,
            'fee_pct' => $validated['feePct'] ?? null,
            'valid_from' => $validated['validFrom'],
            'valid_to' => $validated['validTo'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ];
    }

    /**
     * Refuses a period that shares a day with another price of the same item, client (NULL matches only NULL) and
     * currency. Both ends are inclusive and a missing end is open-ended. Must run under the item's row lock.
     *
     * @param  array<string, mixed>  $data  columns, as validatePayload() returns them
     */
    private function assertNoOverlap(ServiceItem $item, array $data, ?string $ignoreId = null): void
    {
        $overlaps = ServiceItemPrice::query()
            ->where('service_item_id', $item->id)
            ->where('currency', $data['currency'])
            ->when(
                $data['client_id'] === null,
                fn ($q) => $q->whereNull('client_id'),
                fn ($q) => $q->where('client_id', $data['client_id']),
            )
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            // other.start <= new.end (always true when the new period is open-ended) ...
            ->when($data['valid_to'] !== null, fn ($q) => $q->whereDate('valid_from', '<=', $data['valid_to']))
            // ... and other.end >= new.start (always true when the other is open-ended). whereDate on both, because it also
            // copes with a value stored with a time part: see ServiceItemPrice.
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $data['valid_from']))
            ->exists();

        if ($overlaps) {
            throw ValidationException::withMessages([
                'validFrom' => ['A price for this item, client and currency already covers part of this period.'],
            ]);
        }
    }

    /** Strings are trimmed and '' is null. Anything else is left for validation to refuse. */
    private function clean(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
