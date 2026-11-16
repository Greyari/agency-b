<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ChecksCostVisibility;
use App\Concerns\ParsesLookupParams;
use App\Enums\ServicePricingType;
use App\Http\Controllers\Controller;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\ServiceItem;
use App\Services\CatalogPricing;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The service catalog: what the agency sells and how each item is priced. Everyone signed in reads it; writing needs
 * `catalog.manage`, and the default fee of a cost-plus item needs `costs.view` to be seen.
 *
 * Payload keys are camelCase (like ClientController) and so are the keys of a 422; responses are snake_case model
 * attributes. PUT is a partial update.
 */
class ServiceItemController extends Controller
{
    use ChecksCostVisibility, ParsesLookupParams;

    /** The payload keys a request may carry. */
    private const KEYS = ['categoryId', 'code', 'name', 'pricingType', 'unit', 'defaultFeePct', 'isActive'];

    /**
     * No paging parameters → the whole list as `{data}` (the Catalog page). `perPage`/`page` → a paginator, which
     * is what the searchable dropdowns use. `ids` returns exactly those rows (activeOnly does not apply) so a
     * dropdown can label a saved value that is not on its current page.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'categoryId' => ['bail', 'nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:255'],
            'ids.*' => ['string'],
        ]);

        $query = ServiceItem::query()->with('category:id,name')->withCount('prices');

        if (($ids = $this->idList($request)) !== null) {
            // PostgreSQL fails the whole query on a malformed uuid (22P02) instead of matching nothing.
            $query->whereIn('id', array_values(array_filter($ids, fn (string $id) => Str::isUuid($id))));
        } elseif ($request->boolean('activeOnly')) {
            $query->where('is_active', true);
        }

        if ($categoryId = $request->input('categoryId')) {
            $query->where('category_id', $categoryId);
        }

        if ($search = $request->input('search')) {
            $query->where(fn ($q) => $q
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('code', "%{$search}%"));
        }

        // `id` as a tiebreaker keeps page boundaries stable when two items share a name.
        $query->orderBy('name')->orderBy('id');

        $canSeeCosts = $this->canSeeCosts($request);

        if ($this->wantsPaging($request)) {
            $page = $query->paginate($this->perPage($request));
            $page->getCollection()->each(fn (ServiceItem $item) => $this->withoutCosts($item, $canSeeCosts));

            return response()->json($page);
        }

        return response()->json(['data' => $query->get()->each(fn (ServiceItem $item) => $this->withoutCosts($item, $canSeeCosts))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request);

        try {
            $item = new ServiceItem($data);
            $item->created_by = $request->user()?->name;
            $item->save();
        } catch (UniqueConstraintViolationException) {
            // Two requests with the same new code passed the unique rule together; the index decided.
            throw ValidationException::withMessages(['code' => ['An item with this code already exists.']]);
        }

        return response()->json(['data' => $this->present($item, $request)], 201);
    }

    /**
     * Inside a transaction that locks the item row first, like adding a price does (ServiceItemPriceController): the
     * "no type change once it has prices" rule and a price being added at the same moment must not both pass.
     */
    public function update(Request $request, ServiceItem $item): JsonResponse
    {
        $item = DB::transaction(function () use ($request, $item) {
            $locked = ServiceItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            $data = $this->validatePayload($request, $locked);

            $locked->updated_by = $request->user()?->name;
            $locked->update($data);

            return $locked;
        });

        return response()->json(['data' => $this->present($item, $request)]);
    }

    /**
     * An item goes with its prices; each one is deleted through Eloquent so it leaves its own audit row. One already used
     * on a job sheet stays (its rows point at it and are billing history): it is deactivated instead. Adding a job sheet
     * item takes a shared lock on this row, so the check below cannot miss an item that is being added.
     */
    public function destroy(ServiceItem $item): Response|JsonResponse
    {
        return DB::transaction(function () use ($item) {
            $locked = ServiceItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            if (JobOrderItem::where('service_item_id', $locked->id)->exists()) {
                return response()->json(['message' => 'This item is used on a job sheet; deactivate it instead.'], 422);
            }

            $locked->prices()->get()->each->delete();
            $locked->delete();

            return response()->noContent();
        });
    }

    /**
     * GET service-items/{item}/price-quote?job_order_id=&service_date= — the price the item has for that job
     * order's client and currency on that day, and where it comes from.
     */
    public function priceQuote(Request $request, ServiceItem $item, CatalogPricing $pricing): JsonResponse
    {
        $data = $request->validate([
            'job_order_id' => ['bail', 'required', 'uuid', Rule::exists('job_orders', 'id')->whereNull('deleted_at')],
            'service_date' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'],
        ]);

        $jobOrder = JobOrder::findOrFail($data['job_order_id']);
        $quote = $pricing->quote($item, $jobOrder->owner_id, $jobOrder->currency, $data['service_date']);

        $row = [
            'pricing_type' => $item->pricing_type->value,
            'unit' => $item->unit,
            'currency' => $jobOrder->currency,
            'service_date' => $data['service_date'],
            ...$quote,
        ];

        if (! $this->canSeeCosts($request)) {
            unset($row['fee_pct']);
        }

        return response()->json(['data' => $row]);
    }

    /** The row as the list shows it: category, price count, and no default fee for a caller without costs.view. */
    private function present(ServiceItem $item, Request $request): ServiceItem
    {
        $item->refresh()->load('category:id,name')->loadCount('prices');

        return $this->withoutCosts($item, $this->canSeeCosts($request));
    }

    private function withoutCosts(ServiceItem $item, bool $canSeeCosts): ServiceItem
    {
        return $canSeeCosts ? $item : $item->makeHidden('default_fee_pct');
    }

    /**
     * Validates what the item will be AFTER this request, so the rules (a cost-plus item needs its fee, a fee on any
     * other type is refused) hold for a partial PUT as well: an absent key keeps the current value, an explicit null
     * (or '') clears it, and validation decides whether clearing is allowed.
     *
     * @return array<string, mixed> column => value
     */
    private function validatePayload(Request $request, ?ServiceItem $current = null): array
    {
        $input = $request->all();

        $candidate = $current === null ? ['isActive' => true] : [
            'categoryId' => $current->category_id,
            'code' => $current->code,
            'name' => $current->name,
            'pricingType' => $current->pricing_type->value,
            'unit' => $current->unit,
            'defaultFeePct' => $current->default_fee_pct,
            'isActive' => $current->is_active,
        ];

        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $input)) {
                $candidate[$key] = $this->clean($key, $input[$key]);
            }
        }

        // Moving away from cost-plus clears the fee even though the form (which hides the field) did not send it.
        if ($current !== null
            && ! array_key_exists('defaultFeePct', $input)
            && ($candidate['pricingType'] ?? null) !== ServicePricingType::CostPlusPercent->value) {
            $candidate['defaultFeePct'] = null;
        }

        if ($current !== null && $candidate['code'] !== $current->code) {
            throw ValidationException::withMessages(['code' => ['The code cannot change.']]);
        }

        $costPlus = ($candidate['pricingType'] ?? null) === ServicePricingType::CostPlusPercent->value;

        $validated = Validator::make($candidate, [
            'categoryId' => ['bail', 'required', 'uuid', 'exists:invoice_line_categories,id'],
            'code' => ['bail', 'required', 'string', 'max:50', 'regex:/^[A-Z0-9][A-Z0-9._-]*$/', Rule::unique('service_items', 'code')->ignore($current?->id)],
            'name' => ['required', 'string', 'max:255'],
            'pricingType' => ['bail', 'required', Rule::enum(ServicePricingType::class)],
            'unit' => ['nullable', 'string', 'max:50'],
            'defaultFeePct' => $costPlus
                ? ['bail', 'required', 'numeric', 'min:0', 'max:999.99', 'decimal:0,2']
                : ['bail', 'nullable', 'prohibited'],
            'isActive' => ['required', 'boolean'],
        ], [
            'code.regex' => 'The code may use A-Z, 0-9, dot, underscore and hyphen, and must start with a letter or a digit.',
            'code.unique' => 'An item with this code already exists.',
            'defaultFeePct.required' => 'A cost-plus item needs a default fee percentage.',
            'defaultFeePct.prohibited' => 'Only a cost-plus item has a default fee percentage.',
        ])->validate();

        if ($current !== null
            && $validated['pricingType'] !== $current->pricing_type->value
            && $current->prices()->exists()) {
            throw ValidationException::withMessages(['pricingType' => ['The pricing type cannot change once the item has prices.']]);
        }

        // A job sheet item computes by the live type of its catalog item (B5), so the type is fixed once one uses it.
        if ($current !== null
            && $validated['pricingType'] !== $current->pricing_type->value
            && JobOrderItem::where('service_item_id', $current->id)->exists()) {
            throw ValidationException::withMessages(['pricingType' => ['The pricing type cannot change once the item is used on a job sheet.']]);
        }

        return [
            'category_id' => $validated['categoryId'],
            'code' => $validated['code'],
            'name' => $validated['name'],
            'pricing_type' => $validated['pricingType'],
            'unit' => $validated['unit'] ?? null,
            'default_fee_pct' => $costPlus ? $validated['defaultFeePct'] : null,
            'is_active' => in_array($validated['isActive'], [true, 1, '1'], true),
        ];
    }

    /** Strings are trimmed, '' is null, and a code is upper-cased. Anything else is left for validation to refuse. */
    private function clean(string $key, mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return $key === 'code' ? strtoupper($value) : $value;
    }
}
