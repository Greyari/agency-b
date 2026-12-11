<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ChecksCostVisibility;
use App\Concerns\ParsesLookupParams;
use App\Enums\ServicePricingType;
use App\Http\Controllers\Controller;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Services\CatalogPricing;
use App\Services\JobSheetPricing;
use Brick\Math\BigDecimal;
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
 * ============================================================================
 * Class ServiceItemController
 * ============================================================================
 * Deskripsi: Controller katalog layanan (`service_items`): daftar layanan yang
 *            dijual agensi beserta skema penetapan harganya (`ServicePricingType`).
 *            Semua role terautentikasi dapat membaca; penulisan membutuhkan
 *            `catalog.manage`, dan `default_fee_pct` pada item cost-plus hanya
 *            ditampilkan kepada pemegang kapabilitas `costs.view`.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `index()`      : Mengembalikan daftar utuh, resolusi `ids` aman-UUID, atau paginator.
 * 2. `store()`      : Validasi payload camelCase & keunikan kode (dengan catch race index).
 * 3. `update()`     : Kunci baris item (`lockForUpdate`), cegah ubah `code`, cegah ubah
 *                     `pricingType` bila sudah memiliki harga atau dipakai di job sheet.
 * 4. `destroy()`    : Tolak hapus (422) jika dipakai di job sheet; selain itu hapus item + harganya.
 * 5. `priceQuote()` : Hitung kutipan tarif untuk job order & tanggal tertentu via `CatalogPricing`.
 * ============================================================================
 */
class ServiceItemController extends Controller
{
    use ChecksCostVisibility, ParsesLookupParams;

    // ============================================================================
    // 1. KONSTANTA PAYLOAD (CONSTANTS)
    // ============================================================================

    /** Daftar kunci payload camelCase yang diizinkan pada request create/update. */
    private const KEYS = ['categoryId', 'quotationSection', 'code', 'name', 'pricingType', 'unit', 'defaultFeePct', 'formulaConfig', 'isActive'];

    // ============================================================================
    // 2. ENDPOINT KATALOG & KUTIPAN HARGA (HTTP HANDLERS)
    // ============================================================================

    /**
     * Menampilkan daftar item katalog (daftar utuh, lookup `ids`, atau paginasi).
     *
     * @param  Request  $request  Filter (`categoryId`, `search`, `ids`, `activeOnly`, `perPage`, `page`)
     * @return JsonResponse Daftar atau paginator item katalog (tanpa `default_fee_pct` bila tanpa `costs.view`)
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'categoryId' => ['bail', 'nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:255'],
            'ids.*' => ['string'],
        ]);

        $query = ServiceItem::query()->with('category:id,name')->withCount('prices');

        if ($request->boolean('includePrices')) {
            $query->with([
                'prices' => fn ($q) => $q
                    ->with('client:id,name')
                    ->orderByRaw('client_id IS NOT NULL')
                    ->orderBy('currency')
                    ->orderByDesc('valid_from')
                    ->orderBy('id'),
            ]);
        }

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

    /**
     * Menyimpan item katalog layanan baru.
     *
     * @param  Request  $request  Payload camelCase item baru
     * @return JsonResponse Respons JSON `{ data: ... }` (201 Created)
     *
     * @throws ValidationException Jika kode item sudah terdaftar
     */
    public function store(Request $request): JsonResponse
    {
        // [Tahap 1] Validasi payload dan pastikan kode uppercase unik
        $data = $this->validatePayload($request);

        // [Tahap 2] Simpan item baru sambil menangkap race unique constraint PostgreSQL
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
     * Memperbarui item katalog secara parsial di dalam transaksi ber-lock baris item
     * (konsisten dengan `ServiceItemPriceController` agar aturan perubahan tipe harga atomik).
     *
     * @param  Request  $request  Payload pembaruan camelCase
     * @param  ServiceItem  $item  Model item katalog target
     * @return JsonResponse Respons JSON `{ data: ... }`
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
     * Menghapus item katalog beserta seluruh daftar harganya jika belum pernah
     * dipakai di job sheet (selain itu kembalikan 422 agar dinonaktifkan saja).
     *
     * @param  ServiceItem  $item  Model item katalog target
     * @return Response|JsonResponse 204 No Content atau 422 jika sudah dipakai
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
     * Menghitung kutipan tarif item untuk klien, mata uang, dan tanggal layanan job order.
     * `GET service-items/{item}/price-quote?job_order_id=&service_date=`.
     *
     * @param  Request  $request  Parameter `job_order_id` & `service_date`
     * @param  ServiceItem  $item  Item katalog target
     * @param  CatalogPricing  $pricing  Layanan resolusi tarif katalog
     * @return JsonResponse Kutipan harga (`fee_pct` disembunyikan bila tanpa `costs.view`)
     */
    public function priceQuote(Request $request, ServiceItem $item, CatalogPricing $pricing, JobSheetPricing $sheetPricing): JsonResponse
    {
        // [Tahap 1] Normalisasi camelCase/snake_case dan validasi parameter kutipan
        if (! $request->filled('job_order_id') && $request->filled('jobOrderId')) {
            $request->merge(['job_order_id' => $request->query('jobOrderId')]);
        }
        if (! $request->filled('service_date') && $request->filled('serviceDate')) {
            $request->merge(['service_date' => $request->query('serviceDate')]);
        }

        $data = $request->validate([
            'job_order_id' => ['bail', 'required', 'uuid', Rule::exists('job_orders', 'id')->whereNull('deleted_at')],
            'service_date' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'],
            'multiplierPct' => ['nullable', 'numeric', 'min:0', 'max:1000', 'decimal:0,2'],
            'deductionAmount' => ['nullable', 'numeric', 'min:0', 'max:'.JobSheetPricing::MAX_AMOUNT, 'decimal:0,2'],
            'deductionNote' => ['nullable', 'string', 'max:255'],
        ]);

        // [Tahap 2] Hitung tarif berlaku melalui CatalogPricing dan sembunyikan fee_pct jika perlu
        $jobOrder = JobOrder::with(['vessel', 'secondaryVessel'])->findOrFail($data['job_order_id']);
        $quote = $pricing->quote($item, $jobOrder->owner_id, $jobOrder->currency, $data['service_date']);
        $discountPct = $pricing->discountPct($item, $jobOrder->owner_id, $jobOrder->currency, $data['service_date']);

        $row = [
            'pricing_type' => $item->pricing_type->value,
            'unit' => $item->unit,
            'currency' => $jobOrder->currency,
            'service_date' => $data['service_date'],
            ...$quote,
        ];

        if ($discountPct !== null) {
            $row['discount_pct'] = $discountPct;
        }

        if ($item->pricing_type->isFormula()) {
            $resolvedGt = $this->resolveJobOrderGt($jobOrder, $item->formula_config ?? []);
            $tradeType = $request->query('tradeType', $jobOrder->vessel?->trade_type ?? 'foreign');
            $calc = $sheetPricing->compute($item->pricing_type, [
                'currency' => $jobOrder->currency,
                'qty' => $request->query('qty', '1'),
                'unit_price' => $quote['unit_price'],
                'discount_pct' => $request->query('discountPct', $discountPct),
                'dock_days_excluded' => (int) $request->query('dockDaysExcluded', '0'),
                'exchange_rate' => $request->query('exchangeRate'),
                'gt' => $request->query('gt', $resolvedGt),
                'trade_type' => $tradeType,
                'config' => $item->formula_config ?? [],
                'params' => array_filter([
                    'days' => $request->query('days'),
                    'periods' => $request->query('periods'),
                    'trips' => $request->query('trips'),
                    'hours' => $request->query('hours'),
                    'ways' => $request->query('ways'),
                    'tug_count' => $request->query('tugCount'),
                    'multiplier_pct' => $data['multiplierPct'] ?? null,
                    'deduction_amount' => $data['deductionAmount'] ?? null,
                    'deduction_note' => $data['deductionNote'] ?? null,
                ], fn ($v) => $v !== null && $v !== ''),
            ]);

            $row['resolved_gt'] = $resolvedGt;
            $row['trade_type'] = $tradeType;
            $row['billing_amount'] = $calc['billing_amount'];
            $row['formula_text'] = $calc['formula_text'];
        }

        if (! $this->canSeeCosts($request)) {
            unset($row['fee_pct']);
        }

        return response()->json(['data' => $row]);
    }

    // ============================================================================
    // 3. HELPER PRESENTASI & VALIDASI PAYLOAD (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memuat relasi kategori & hitungan harga lalu menyembunyikan `default_fee_pct` bila perlu.
     *
     * @param  ServiceItem  $item  Model item katalog
     * @param  Request  $request  Payload HTTP masuk
     * @return ServiceItem Model siap serialisasi
     */
    private function present(ServiceItem $item, Request $request): ServiceItem
    {
        $item->refresh()->load('category:id,name')->loadCount('prices');

        return $this->withoutCosts($item, $this->canSeeCosts($request));
    }

    /**
     * Menyembunyikan `default_fee_pct` untuk pemanggil tanpa kapabilitas `costs.view`.
     *
     * @param  ServiceItem  $item  Model item katalog
     * @param  bool  $canSeeCosts  Hak akses lihat biaya
     * @return ServiceItem Model dengan visibilitas field disesuaikan
     */
    private function withoutCosts(ServiceItem $item, bool $canSeeCosts): ServiceItem
    {
        if (! $canSeeCosts) {
            $item->makeHidden('default_fee_pct');
            if ($item->relationLoaded('prices')) {
                $item->prices->each(fn (ServiceItemPrice $price) => $price->makeHidden('fee_pct'));
            }
        }

        return $item;
    }

    /**
     * Memvalidasi state akhir item setelah request diterapkan (mendukung partial PUT).
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  ServiceItem|null  $current  Model saat ini (saat update)
     * @return array<string, mixed> Atribut snake_case siap simpan
     *
     * @throws ValidationException Jika melanggar aturan kode, fee, atau penguncian tipe harga
     */
    private function validatePayload(Request $request, ?ServiceItem $current = null): array
    {
        // [Tahap 1] Gabungkan nilai eksisting dengan field yang dikirim request
        $input = $request->all();

        $candidate = $current === null ? ['isActive' => true, 'quotationSection' => 'I'] : [
            'categoryId' => $current->category_id,
            'quotationSection' => $current->quotation_section ?? 'I',
            'code' => $current->code,
            'name' => $current->name,
            'pricingType' => $current->pricing_type->value,
            'unit' => $current->unit,
            'defaultFeePct' => $current->default_fee_pct,
            'formulaConfig' => $current->formula_config,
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

        // [Tahap 2] Validasi aturan kolom sesuai pricingType target
        $costPlus = ($candidate['pricingType'] ?? null) === ServicePricingType::CostPlusPercent->value;

        $validated = Validator::make($candidate, [
            'categoryId' => ['bail', 'required', 'uuid', 'exists:invoice_line_categories,id'],
            'quotationSection' => ['sometimes', 'required', Rule::in(ServiceItem::QUOTATION_SECTIONS)],
            'code' => ['bail', 'required', 'string', 'max:50', 'regex:/^[A-Z0-9][A-Z0-9._-]*$/', Rule::unique('service_items', 'code')->ignore($current?->id)],
            'name' => ['required', 'string', 'max:255'],
            'pricingType' => ['bail', 'required', Rule::enum(ServicePricingType::class)],
            'unit' => ['nullable', 'string', 'max:50'],
            'defaultFeePct' => $costPlus
                ? ['bail', 'required', 'numeric', 'min:0', 'max:999.99', 'decimal:0,2']
                : ['bail', 'nullable', 'prohibited'],
            'formulaConfig' => ['nullable', 'array'],
            'isActive' => ['required', 'boolean'],
        ], [
            'code.regex' => 'The code may use A-Z, 0-9, dot, underscore and hyphen, and must start with a letter or a digit.',
            'code.unique' => 'An item with this code already exists.',
            'defaultFeePct.required' => 'A cost-plus item needs a default fee percentage.',
            'defaultFeePct.prohibited' => 'Only a cost-plus item has a default fee percentage.',
        ])->validate();

        // Validasi sub-kunci opsional secara terpisah agar sub-kunci formula lain (rate_per_gt, period_days, dll.) tidak terhapus oleh Laravel Validator.
        if (is_array($validated['formulaConfig'] ?? null)) {
            Validator::make(['formulaConfig' => $validated['formulaConfig']], [
                'formulaConfig.multiplier_pct' => ['nullable', 'numeric', 'min:0', 'max:1000', 'decimal:0,2'],
            ])->validate();
        }

        // [Tahap 3] Tolak perubahan pricingType jika sudah memiliki daftar harga atau baris job sheet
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
            'quotation_section' => $validated['quotationSection'] ?? 'I',
            'code' => $validated['code'],
            'name' => $validated['name'],
            'pricing_type' => $validated['pricingType'],
            'unit' => $validated['unit'] ?? null,
            'default_fee_pct' => $costPlus ? $validated['defaultFeePct'] : null,
            'formula_config' => $validated['formulaConfig'] ?? null,
            'is_active' => in_array($validated['isActive'], [true, 1, '1'], true),
        ];
    }

    /**
     * Menghitung GRT numerik gabungan kapal utama + tongkang untuk pratinjau rumus maritim.
     *
     * @param  array<string, mixed>  $config
     */
    private function resolveJobOrderGt(JobOrder $jobOrder, array $config): ?string
    {
        $primary = $jobOrder->vessel?->effectiveGrtNumeric();
        $secondary = $jobOrder->secondaryVessel?->effectiveGrtNumeric();
        $combine = ($config['combine_tug_barge'] ?? true) !== false;

        if ($primary !== null) {
            return $combine && $secondary !== null
                ? (string) BigDecimal::of($primary)->plus($secondary)->toScale(2)
                : (string) $primary;
        }

        return $secondary !== null ? (string) $secondary : null;
    }

    /**
     * Mengetrim string, mengubah string kosong menjadi null, dan mengkapitalisasi kode.
     *
     * @param  string  $key  Nama kunci payload
     * @param  mixed  $value  Nilai mentah
     * @return mixed Nilai terbersihkan
     */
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
