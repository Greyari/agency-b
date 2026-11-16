<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ChecksCostVisibility;
use App\Enums\JobOrderItemSource;
use App\Enums\PriceSource;
use App\Enums\ServicePricingType;
use App\Http\Controllers\Controller;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\ServiceItem;
use App\Models\User;
use App\Services\CatalogPricing;
use App\Services\InvoiceBilling;
use App\Services\JobSheetPricing;
use App\Services\PermissionRegistry;
use App\Support\AttachmentStorage;
use App\Support\Audit;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The job sheet of a job order: what the agency does or buys for the call, one row per item.
 *
 * An item is priced once, when it is added (CatalogPricing::quote at the service date, in the job order's currency): the
 * price is a snapshot, and neither a later catalog change nor a new service date moves it. How it computes comes from its
 * live catalog item's pricing type; an item without a catalog item behaves like an ad-hoc one (a person types the amount).
 *
 * Two groups of fields, two capabilities (decision D3): the WORK fields need `jobitems.create`, the PRICE fields need
 * `jobitems.price`. A request that carries a key of a group the caller does not hold is refused with 403 and saves nothing;
 * a key is "carried" even when its value is null. Cost and fee are left out of every answer for a caller without `costs.view`.
 *
 * Payload keys are camelCase (as in ServiceItemController) and so are the keys of a 422; responses are snake_case.
 * PUT is partial: an absent key keeps its value, an explicit null clears it where clearing is allowed.
 */
class JobOrderItemController extends Controller
{
    use ChecksCostVisibility;

    /** The work fields: what was done, for whom and when. Need `jobitems.create`. */
    private const WORK_KEYS = ['description', 'categoryId', 'source', 'serviceDate', 'qty'];

    /** The price fields: what it cost and what it bills. Need `jobitems.price`. */
    private const PRICE_KEYS = ['unitPrice', 'cost', 'feePct', 'billingAmount', 'priceOverrideReason'];

    /** Dates outside this window are refused: PostgreSQL has no year 0 (22008) and a year 10000 is a typo. */
    private const EARLIEST = '1900-01-01';

    private const LATEST = '2999-12-31';

    private const RELATIONS = ['category:id,name', 'serviceItem:id,code,name,pricing_type,unit', 'attachments', 'requestedBy:id,name'];

    public function __construct(
        private readonly JobSheetPricing $pricing,
        private readonly CatalogPricing $catalog,
        private readonly PermissionRegistry $permissions,
        private readonly InvoiceBilling $billing,
    ) {}

    /** GET job-orders/{jobOrder}/items — the whole sheet (no paging: a job order has a handful of items) and its totals. */
    public function index(Request $request, JobOrder $jobOrder): JsonResponse
    {
        $canSeeCosts = $this->canSeeCosts($request);

        $items = $jobOrder->items()
            ->with(self::RELATIONS)
            ->orderBy('service_date')->orderBy('created_at')->orderBy('id')
            ->get();

        $billing = BigDecimal::zero();
        $cost = BigDecimal::zero();
        $awaiting = 0;

        foreach ($items as $item) {
            $billing = $item->billing_amount === null ? $billing : $billing->plus($item->billing_amount);
            $cost = $item->cost === null ? $cost : $cost->plus($item->cost);
            $awaiting += $item->pricing_status === 'ready' ? 0 : 1;
        }

        $meta = ['billing_total' => (string) $billing->toScale(2), 'awaiting_count' => $awaiting];

        if ($canSeeCosts) {
            $meta['cost_total'] = (string) $cost->toScale(2);
        }

        return response()->json([
            'data' => $items->map(fn (JobOrderItem $item) => $this->present($item, $canSeeCosts, $request->user()))->all(),
            'meta' => $meta,
        ]);
    }

    public function store(Request $request, JobOrder $jobOrder): JsonResponse
    {
        $input = $request->all();
        $this->assertGroups($request, $input);

        $validated = $this->validated($this->candidate($input, ['serviceItemId', ...self::WORK_KEYS, ...self::PRICE_KEYS]), creating: true);
        $user = $request->user();

        $item = DB::transaction(function () use ($jobOrder, $validated, $user) {
            // The job order row first: its currency prices this item, and changing the currency or deleting the job order
            // takes the same lock, so neither can slip in between the quote and the insert.
            $order = JobOrder::whereKey($jobOrder->id)->lockForUpdate()->firstOrFail();

            // Shared, not exclusive: items of the same catalog item are added side by side, but the item cannot be changed or
            // deleted (which takes the exclusive lock) while one is being added against it.
            $catalogItem = $this->lockedCatalogItem($validated['serviceItemId'] ?? null);

            $type = $this->behaviour($catalogItem);
            $quote = $catalogItem === null
                ? ['source' => PriceSource::Manual->value, 'unit_price' => null, 'fee_pct' => null]
                : $this->catalog->quote($catalogItem, $order->owner_id, $order->currency, $validated['serviceDate']);

            $state = [
                'qty' => $this->decimal($validated['qty'] ?? 1, 3),
                'unit_price' => $quote['unit_price'],
                'cost' => null,
                'fee_pct' => $quote['fee_pct'],
                'billing_amount' => null,
                'billing_overridden' => false,
                'price_source' => $quote['source'],
                'price_override_reason' => null,
            ];
            $state = $this->applyPrices($type, $state, $this->priceInput($validated));

            $item = new JobOrderItem([
                ...$state,
                'job_order_id' => $order->id,
                'service_item_id' => $catalogItem?->id,
                'category_id' => $validated['categoryId'] ?? $catalogItem->category_id,
                'description' => $validated['description'] ?? $catalogItem->name,
                'source' => $validated['source'],
                'service_date' => $validated['serviceDate'],
                'requested_by' => $user?->id,
                'created_by' => $user?->id,
            ]);
            $item->save();

            return $item;
        });

        return response()->json(['data' => $this->present($item, $this->canSeeCosts($request), $request->user())], 201);
    }

    /**
     * Partial update. The item row is locked first (B6 bills against it, and two edits must not both read the same
     * state), then validated and recomputed against what it holds now.
     */
    public function update(Request $request, JobOrderItem $jobOrderItem): JsonResponse
    {
        $input = $request->all();
        $this->assertGroups($request, $input);

        $item = DB::transaction(function () use ($input, $jobOrderItem) {
            $locked = JobOrderItem::whereKey($jobOrderItem->id)->lockForUpdate()->firstOrFail();
            // Never changes once the item exists: the catalog item of an item with a job sheet cannot change type (D2).
            $catalogItem = $locked->service_item_id === null ? null : ServiceItem::find($locked->service_item_id);

            if (array_key_exists('serviceItemId', $input) && ($this->clean($input['serviceItemId']) !== $locked->service_item_id)) {
                throw $this->invalid('serviceItemId', 'The catalog item of a job sheet item cannot change; delete the item and add it again.');
            }

            $validated = $this->validated($this->candidate($input, [...self::WORK_KEYS, ...self::PRICE_KEYS]), creating: false);

            $state = [
                'qty' => array_key_exists('qty', $validated) ? $this->decimal($validated['qty'], 3) : $locked->qty,
                'unit_price' => $locked->unit_price,
                'cost' => $locked->cost,
                'fee_pct' => $locked->fee_pct,
                'billing_amount' => $locked->billing_amount,
                'billing_overridden' => (bool) $locked->billing_overridden,
                'price_source' => $locked->price_source->value,
                'price_override_reason' => $locked->price_override_reason,
            ];
            $state = $this->applyPrices($this->behaviour($catalogItem), $state, $this->priceInput($validated));

            $locked->fill([
                ...$state,
                ...array_filter([
                    'description' => $validated['description'] ?? null,
                    'category_id' => $validated['categoryId'] ?? null,
                    'source' => $validated['source'] ?? null,
                    'service_date' => $validated['serviceDate'] ?? null,
                ], fn ($value) => $value !== null),
            ]);

            // Billed against the amount the row would now hold, typed or recomputed: whichever field lowered it, the amount is what
            // cannot sink below the bill (spec §5.2). Raising it is free: the difference is unbilled and the lines do not move.
            $billed = $this->billing->billedByItem([$locked->id])[$locked->id];

            if ($billed->isPositive()) {
                if ($locked->billing_amount === null || Money::of($locked->billing_amount)->isLessThan($billed)) {
                    throw $this->invalid('billingAmount', 'This item is billed for '.Money::format($billed).'. Take that off the invoice first: revise it if it has gone out.');
                }

                // Profit per category pairs the line's category with the item's: moving one side splits them.
                if ($locked->isDirty('category_id')) {
                    throw $this->invalid('categoryId', 'The category cannot change once the item is on an invoice.');
                }
            }

            $locked->save();

            return $locked;
        });

        return response()->json(['data' => $this->present($item, $this->canSeeCosts($request), $request->user())]);
    }

    /**
     * The item, its receipts' rows and (after the commit) their files go. A file another record still points at stays.
     * An item that was ever on an invoice stays: a void version is history and still names it (spec §4.3).
     */
    public function destroy(Request $request, JobOrderItem $jobOrderItem): Response
    {
        $paths = DB::transaction(function () use ($request, $jobOrderItem) {
            $locked = JobOrderItem::whereKey($jobOrderItem->id)->lockForUpdate()->firstOrFail();

            if (InvoiceLine::where('job_order_item_id', $locked->id)->exists()) {
                throw $this->invalid('jobOrderItem', 'This item is on an invoice; it cannot be deleted.');
            }

            $paths = [];

            // One by one, so each file that leaves the system is on the trail.
            foreach ($locked->attachments()->get() as $attachment) {
                $paths[] = $attachment->file_path;
                $attachment->delete();
                Audit::record(Audit::DATA, 'attachment.deleted', 'Deleted a job sheet attachment', $attachment, $attachment->auditProperties(), $request->user());
            }

            $locked->delete();

            return $paths;
        });

        foreach (array_unique($paths) as $path) {
            AttachmentStorage::deleteUnlessReferenced($path);
        }

        return response()->noContent();
    }

    /* ── access ────────────────────────────────────────────────────────────── */

    /**
     * D3. A caller who holds neither group has no business here at all; one who holds a group may send its keys, and a key
     * of the other group is a 403 (naming the group) before anything is read or saved.
     *
     * @param  array<string, mixed>  $input
     */
    private function assertGroups(Request $request, array $input): void
    {
        $role = $request->user()?->role;
        $canWork = $this->permissions->allows($role, 'jobitems.create');
        $canPrice = $this->permissions->allows($role, 'jobitems.price');

        if (! $canWork && ! $canPrice) {
            abort(403, 'You do not have permission to perform this action.');
        }

        $sentWork = array_values(array_intersect(self::WORK_KEYS, array_keys($input)));
        $sentPrice = array_values(array_intersect(self::PRICE_KEYS, array_keys($input)));

        if ($sentWork !== [] && ! $canWork) {
            abort(403, 'You may not change the work fields of a job sheet item ('.implode(', ', $sentWork).').');
        }

        if ($sentPrice !== [] && ! $canPrice) {
            abort(403, 'You may not enter or change the price fields of a job sheet item ('.implode(', ', $sentPrice).').');
        }
    }

    /* ── input ─────────────────────────────────────────────────────────────── */

    /**
     * The keys of `$allowed` the request carries, cleaned. Anything else in the body is ignored.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private function candidate(array $input, array $allowed): array
    {
        $candidate = [];

        foreach ($allowed as $key) {
            if (array_key_exists($key, $input)) {
                $candidate[$key] = $this->clean($input[$key]);
            }
        }

        return $candidate;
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

    /**
     * Validates the keys present (all of them on create, where a missing required key fails). Ceilings keep PostgreSQL from
     * raising 22003 (numeric field overflow); at most two decimals (three for qty) keep the databases agreeing, because
     * PostgreSQL rounds a further decimal on write and SQLite stores it verbatim.
     *
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function validated(array $candidate, bool $creating): array
    {
        $hasCatalog = $creating && ($candidate['serviceItemId'] ?? null) !== null;
        $money = ['bail', 'nullable', 'numeric', 'min:0', 'max:'.JobSheetPricing::MAX_AMOUNT, 'decimal:0,2'];
        // On create a catalog item supplies the description and the category; without one they are required. On update a
        // sent key must carry a value.
        $defaulted = $creating && $hasCatalog ? 'nullable' : 'required';

        $rules = [
            'serviceItemId' => ['bail', 'nullable', 'uuid', 'exists:service_items,id'],
            'description' => [$defaulted, 'string', 'max:1000'],
            'categoryId' => ['bail', $defaulted, 'uuid', 'exists:invoice_line_categories,id'],
            'source' => ['required', Rule::enum(JobOrderItemSource::class)],
            'serviceDate' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:'.self::EARLIEST, 'before_or_equal:'.self::LATEST],
            'qty' => ['bail', $creating ? 'nullable' : 'required', 'numeric', 'min:0.001', 'max:999999999.999', 'decimal:0,3'],
            'unitPrice' => $money,
            'cost' => $money,
            'feePct' => ['bail', 'nullable', 'numeric', 'min:0', 'max:999.99', 'decimal:0,2'],
            'billingAmount' => $money,
            'priceOverrideReason' => ['nullable', 'string', 'max:500'],
        ];

        return Validator::make($candidate, $creating ? $rules : Arr::only($rules, array_keys($candidate)))->validate();
    }

    /**
     * The price keys of a validated payload, as decimal strings (the reason as a trimmed string).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, ?string>
     */
    private function priceInput(array $validated): array
    {
        $input = [];

        foreach (self::PRICE_KEYS as $key) {
            if (array_key_exists($key, $validated)) {
                $input[$key] = $key === 'priceOverrideReason' ? $validated[$key] : $this->decimal($validated[$key], 2);
            }
        }

        return $input;
    }

    /** A validated number as an exact decimal string with `$scale` places. Never passes through a float calculation. */
    private function decimal(mixed $value, int $scale): ?string
    {
        return $value === null ? null : (string) BigDecimal::of((string) $value)->toScale($scale);
    }

    /** The catalog item an item is added against, locked against change, or null for a free-form item. */
    private function lockedCatalogItem(?string $id): ?ServiceItem
    {
        if ($id === null) {
            return null;
        }

        $item = ServiceItem::whereKey($id)->sharedLock()->first();

        if ($item === null) {
            throw $this->invalid('serviceItemId', 'The selected catalog item does not exist.');
        }

        if (! $item->is_active) {
            throw $this->invalid('serviceItemId', 'This catalog item is inactive; choose an active one.');
        }

        return $item;
    }

    /** D2: the pricing behaviour of an item; no catalog item behaves like an ad-hoc one. */
    private function behaviour(?ServiceItem $catalogItem): ServicePricingType
    {
        return $catalogItem?->pricing_type ?? ServicePricingType::AdHoc;
    }

    /* ── the rules of changing a price ─────────────────────────────────────── */

    /**
     * Applies the price keys of a request to the state an item holds (decisions D4 to D9) and returns the state after it.
     *
     * Overriding is a change a person must explain (K-22): a different unit price (fixed-unit) or fee (cost-plus) than the
     * catalog gave, or a bill amount different from the computed one, needs `priceOverrideReason`. A changed unit price or
     * fee turns `price_source` to manual, which also ends the need for a reason on the next change. While `billing_overridden`
     * the amount was typed and no other change recomputes it, except clearing what it was typed against (the cost of a
     * cost-plus item, the unit price of a fixed-unit one): that ends the override and the amount waits again.
     *
     * @param  array<string, mixed>  $state  qty, unit_price, cost, fee_pct, billing_amount, billing_overridden, price_source, price_override_reason
     * @param  array<string, ?string>  $input  the price keys the request carries, normalised
     * @return array<string, mixed>
     */
    private function applyPrices(ServicePricingType $type, array $state, array $input): array
    {
        $needsReason = false;
        $manual = PriceSource::Manual->value;

        if (array_key_exists('unitPrice', $input)) {
            if ($input['unitPrice'] !== null && $type === ServicePricingType::CostPlusPercent) {
                throw $this->invalid('unitPrice', 'A cost-plus item has a fee percentage, not a unit price.');
            }

            if ($type === ServicePricingType::FixedUnit && $state['price_source'] !== $manual && ! $this->pricing->sameNumber($input['unitPrice'], $state['unit_price'])) {
                $needsReason = true;
                $state['price_source'] = $manual;
            }

            $state['unit_price'] = $input['unitPrice'];
        }

        if (array_key_exists('feePct', $input)) {
            if ($type !== ServicePricingType::CostPlusPercent) {
                if ($input['feePct'] !== null) {
                    throw $this->invalid('feePct', 'Only a cost-plus item has a fee percentage.');
                }
                // Nothing to clear on an item that has no fee.
            } else {
                if ($input['feePct'] === null) {
                    throw $this->invalid('feePct', 'A cost-plus item needs a fee percentage.');
                }

                if ($state['price_source'] !== $manual && ! $this->pricing->sameNumber($input['feePct'], $state['fee_pct'])) {
                    $needsReason = true;
                    $state['price_source'] = $manual;
                }

                $state['fee_pct'] = $input['feePct'];
            }
        }

        if (array_key_exists('cost', $input)) {
            $state['cost'] = $input['cost'];
        }

        $computable = $type !== ServicePricingType::AdHoc;

        if (array_key_exists('billingAmount', $input)) {
            $typed = $input['billingAmount'];

            if (! $computable) {
                // A person types every amount of an ad-hoc item: that is not an override.
                $state['billing_amount'] = $typed;
            } elseif ($typed === null) {
                $state['billing_overridden'] = false; // back to the computed amount, below
            } else {
                if ($type === ServicePricingType::FixedUnit && $state['unit_price'] === null) {
                    throw $this->invalid('billingAmount', 'Enter the unit price first.');
                }

                if ($type === ServicePricingType::CostPlusPercent && $state['cost'] === null) {
                    throw $this->invalid('billingAmount', 'Enter the cost first.');
                }

                if ($this->pricing->sameNumber($typed, $this->computed($type, $state))) {
                    $state['billing_overridden'] = false; // the computed amount typed again is no override
                } else {
                    // Sending the amount that is already the typed one again is not a new override.
                    $needsReason = $needsReason || ! ($state['billing_overridden'] && $this->pricing->sameNumber($typed, $state['billing_amount']));
                    $state['billing_overridden'] = true;
                    $state['billing_amount'] = $typed;
                }
            }
        }

        // D7 in reverse: a typed amount needs the cost (cost-plus) or the unit price (fixed-unit) it was typed against, so it
        // cannot outlive it. Clearing that base ends the override, and the amount goes back to "not known yet" below. The
        // reason on file stays, so the history of why it was overridden is not lost.
        if ($computable && $state['billing_overridden'] && $this->lacksBase($type, $state)) {
            $state['billing_overridden'] = false;
        }

        if ($computable && ! $state['billing_overridden']) {
            $computed = $this->computed($type, $state);

            if ($this->pricing->exceedsCeiling($computed)) {
                throw $this->invalid('billingAmount', 'The amount to bill would be larger than '.JobSheetPricing::MAX_AMOUNT.'; check the quantity, unit price or cost.');
            }

            $state['billing_amount'] = $computed;
        }

        // A blank reason is "no reason": it neither satisfies a required one nor erases the one on file.
        $reason = $input['priceOverrideReason'] ?? null;

        if ($needsReason && $reason === null) {
            throw $this->invalid('priceOverrideReason', 'Give the reason for changing the price.');
        }

        if ($reason !== null) {
            $state['price_override_reason'] = $reason;
        }

        return $state;
    }

    /**
     * Whether the value a typed amount depends on is missing: the cost of a cost-plus item, the unit price of a fixed-unit one.
     *
     * @param  array<string, mixed>  $state
     */
    private function lacksBase(ServicePricingType $type, array $state): bool
    {
        return match ($type) {
            ServicePricingType::CostPlusPercent => $state['cost'] === null,
            ServicePricingType::FixedUnit => $state['unit_price'] === null,
            default => false,
        };
    }

    /**
     * What the item would bill from the state it has now.
     *
     * @param  array<string, mixed>  $state
     */
    private function computed(ServicePricingType $type, array $state): ?string
    {
        return $this->pricing->computedBilling($type, $state['qty'], $state['unit_price'], $state['cost'], $state['fee_pct']);
    }

    private function invalid(string $key, string $message): ValidationException
    {
        return ValidationException::withMessages([$key => [$message]]);
    }

    /* ── output ────────────────────────────────────────────────────────────── */

    /**
     * The row as the list shows it. Cost and fee are left out (not nulled) for a caller without `costs.view`, and the
     * relations are narrowed to what the SPA needs: the category, the catalog item, the requester's name and the files' names.
     *
     * @return array<string, mixed>
     */
    private function present(JobOrderItem $item, bool $canSeeCosts, ?User $user): array
    {
        $item->loadMissing(self::RELATIONS);

        $requestedByName = $item->requestedBy?->name;
        // The relation serialises as `requested_by`, which would overwrite the foreign key of the same name.
        $item->unsetRelation('requestedBy');
        $item->serviceItem?->setVisible(['id', 'code', 'name', 'pricing_type', 'unit']);

        if (! $canSeeCosts) {
            $item->makeHidden(['cost', 'fee_pct']);
        }

        $row = $item->toArray();
        $row['requested_by_name'] = $requestedByName;
        // Told to the SPA per file, by the rule the download endpoint enforces, so no button is offered that would be refused.
        $row['attachments'] = $item->attachments->map(fn ($attachment) => $attachment->summary($attachment->openableBy($user, $canSeeCosts)))->all();

        return $row;
    }
}
