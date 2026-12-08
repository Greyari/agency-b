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
 * ============================================================================
 * Class JobOrderItemController
 * ============================================================================
 * Deskripsi: Controller lembar kerja (job sheet) job order: setiap item pekerjaan
 *            atau biaya vendor yang dikerjakan agensi. Harga awal diambil sebagai
 *            snapshot dari `CatalogPricing::quote()` pada tanggal layanan; kelompok
 *            field WORK (`jobitems.create`) dan PRICE (`jobitems.price`) dipisahkan
 *            secara tegas (keputusan D3), sedangkan `cost` dan `fee_pct` disembunyikan
 *            bagi pemanggil tanpa kapabilitas `costs.view`.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `index()`   : Mengembalikan seluruh item job sheet + ringkasan `meta` (`billing_total`,
 *                  `awaiting_count`, dan `cost_total` khusus `costs.view`).
 * 2. `store()`   : Cek izin kelompok field (`assertGroups`), kunci job order & shared-lock
 *                  item katalog, ambil kutipan harga, hitung tagihan via `applyPrices()`.
 * 3. `update()`  : Cek izin kelompok field, kunci item, terapkan perubahan harga & guard
 *                  agar `billing_amount` tidak turun di bawah nilai tertagih.
 * 4. `destroy()` : Tolak hapus jika sudah masuk invoice; hapus lampiran + audit, lalu
 *                  hapus file fisik setelah commit via `AttachmentStorage::deleteUnlessReferenced()`.
 * ============================================================================
 */
class JobOrderItemController extends Controller
{
    use ChecksCostVisibility;

    // ============================================================================
    // 1. KONSTANTA GRUP FIELD, RELASI & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Field kelompok pekerjaan (butuh kapabilitas `jobitems.create`). */
    private const WORK_KEYS = ['description', 'categoryId', 'source', 'serviceDate', 'qty'];

    /** Field kelompok harga & biaya (butuh kapabilitas `jobitems.price`). */
    private const PRICE_KEYS = ['unitPrice', 'cost', 'feePct', 'billingAmount', 'priceOverrideReason'];

    /** Batas tanggal valid untuk PostgreSQL (menghindari error 22008). */
    private const EARLIEST = '1900-01-01';

    private const LATEST = '2999-12-31';

    /** Relasi eager-load standar untuk penyajian item job sheet. */
    private const RELATIONS = ['category:id,name', 'serviceItem:id,code,name,pricing_type,unit', 'attachments', 'requestedBy:id,name'];

    /**
     * Inisialisasi controller job sheet item.
     *
     * @param  JobSheetPricing  $pricing  Aritmetika desimal tagihan item
     * @param  CatalogPricing  $catalog  Resolusi harga katalog per tanggal/klien
     * @param  PermissionRegistry  $permissions  Evaluator izin grup field D3
     * @param  InvoiceBilling  $billing  Penghitung nominal sudah tertagih
     */
    public function __construct(
        private readonly JobSheetPricing $pricing,
        private readonly CatalogPricing $catalog,
        private readonly PermissionRegistry $permissions,
        private readonly InvoiceBilling $billing,
    ) {}

    // ============================================================================
    // 2. ENDPOINT DAFTAR & CRUD ITEM JOB SHEET (HTTP HANDLERS)
    // ============================================================================

    /**
     * Menampilkan seluruh item job sheet milik job order beserta total ringkasan `meta`.
     * `GET job-orders/{jobOrder}/items`.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  JobOrder  $jobOrder  Job order target
     * @return JsonResponse Respons JSON `{ data, meta }`
     */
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

    /**
     * Menambahkan item baru ke job sheet dengan snapshot harga katalog awal.
     *
     * @param  Request  $request  Payload camelCase item baru
     * @param  JobOrder  $jobOrder  Job order induk
     * @return JsonResponse Respons JSON `{ data: ... }` (201 Created)
     */
    public function store(Request $request, JobOrder $jobOrder): JsonResponse
    {
        // [Tahap 1] Periksa otorisasi grup field (WORK vs PRICE) dan validasi masukan
        $input = $request->all();
        $this->assertGroups($request, $input);

        $validated = $this->validated($this->candidate($input, ['serviceItemId', ...self::WORK_KEYS, ...self::PRICE_KEYS]), creating: true);
        $user = $request->user();

        // [Tahap 2] Kunci job order & shared-lock item katalog, ambil quote, lalu hitung & simpan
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
     * Memperbarui item job sheet secara parsial (mengunci item terlebih dahulu agar
     * perhitungan ulang harga dan batas tertagih aman dari race condition).
     *
     * @param  Request  $request  Payload pembaruan camelCase
     * @param  JobOrderItem  $jobOrderItem  Item job sheet target
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function update(Request $request, JobOrderItem $jobOrderItem): JsonResponse
    {
        // [Tahap 1] Periksa otorisasi grup field yang dikirim pada request
        $input = $request->all();
        $this->assertGroups($request, $input);

        // [Tahap 2] Kunci baris item, hitung harga baru, dan jaga batas anti under-billing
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
     * Menghapus item job sheet beserta seluruh lampiran dan berkas fisiknya setelah
     * memastikan item belum pernah masuk ke invoice mana pun (termasuk `void`).
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  JobOrderItem  $jobOrderItem  Item job sheet target
     * @return Response 204 No Content
     */
    public function destroy(Request $request, JobOrderItem $jobOrderItem): Response
    {
        // [Tahap 1] Kunci item, tolak jika terhubung ke invoice, hapus lampiran + catat audit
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

        // [Tahap 2] Hapus berkas fisik dari disk setelah transaksi DB commit
        foreach (array_unique($paths) as $path) {
            AttachmentStorage::deleteUnlessReferenced($path);
        }

        return response()->noContent();
    }

    // ============================================================================
    // 3. OTORISASI GRUP FIELD & VALIDASI INPUT (ACCESS & INPUT HELPERS)
    // ============================================================================

    /**
     * Menegakkan keputusan D3: pemanggil wajib memiliki izin grup WORK (`jobitems.create`)
     * atau PRICE (`jobitems.price`) sesuai kunci yang dikirimkan pada payload.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  array<string, mixed>  $input  Body request mentah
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

    /**
     * Mengekstrak dan membersihkan hanya kunci yang diizinkan dari body request.
     *
     * @param  array<string, mixed>  $input  Body request mentah
     * @param  list<string>  $allowed  Daftar kunci yang diizinkan
     * @return array<string, mixed> Payload terbersihkan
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

    /**
     * Mengetrim string dan mengubah string kosong menjadi `null`.
     *
     * @param  mixed  $value  Nilai input mentah
     * @return mixed Nilai terbersihkan
     */
    private function clean(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Memvalidasi kunci payload yang hadir dengan batas skala desimal ketat
     * agar PostgreSQL dan SQLite sepakat.
     *
     * @param  array<string, mixed>  $candidate  Payload terbersihkan
     * @param  bool  $creating  True pada POST store, false pada PUT update
     * @return array<string, mixed> Payload tervalidasi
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
     * Mengambil field harga dari payload tervalidasi sebagai string desimal skala 2.
     *
     * @param  array<string, mixed>  $validated  Payload tervalidasi
     * @return array<string, ?string> Peta kunci harga -> string desimal/alasan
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

    /**
     * Mengonversi nilai angka ke string desimal `BigDecimal` berskala tetap tanpa float.
     *
     * @param  mixed  $value  Nilai angka/string
     * @param  int  $scale  Jumlah angka di belakang koma
     * @return string|null String desimal atau `null`
     */
    private function decimal(mixed $value, int $scale): ?string
    {
        return $value === null ? null : (string) BigDecimal::of((string) $value)->toScale($scale);
    }

    /**
     * Mengambil item katalog dengan `sharedLock()` dan memastikannya ada serta aktif.
     *
     * @param  string|null  $id  UUID item katalog atau null untuk item bebas
     * @return ServiceItem|null Model item katalog terkunci atau `null`
     */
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

    /**
     * Menentukan tipe perilaku penetapan harga item (item tanpa katalog diperlakukan sebagai `AdHoc`).
     *
     * @param  ServiceItem|null  $catalogItem  Item katalog terkait
     * @return ServicePricingType Tipe perhitungan harga item
     */
    private function behaviour(?ServiceItem $catalogItem): ServicePricingType
    {
        return $catalogItem?->pricing_type ?? ServicePricingType::AdHoc;
    }

    // ============================================================================
    // 4. LOGIKA PERUBAHAN & OVERRIDE HARGA (PRICING ENGINE)
    // ============================================================================

    /**
     * Menerapkan perubahan field harga ke state item (keputusan D4-D9), termasuk aturan
     * alasan wajib saat override (`K-22`), transisi `price_source` ke `manual`,
     * pembatalan override bila dasar (`cost`/`unit_price`) dihapus, serta hitung ulang otomatis.
     *
     * @param  ServicePricingType  $type  Tipe perhitungan item
     * @param  array<string, mixed>  $state  State harga item sebelum perubahan
     * @param  array<string, ?string>  $input  Input harga ternormalisasi dari request
     * @return array<string, mixed> State harga akhir siap simpan
     */
    private function applyPrices(ServicePricingType $type, array $state, array $input): array
    {
        $needsReason = false;
        $manual = PriceSource::Manual->value;

        // [Tahap 1] Terapkan perubahan unitPrice (untuk fixed_unit / ad_hoc) dan tandai override manual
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

        // [Tahap 2] Terapkan perubahan feePct (khusus cost_plus_percent) dan tandai override manual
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

        // [Tahap 3] Simpan cost dan evaluasi apakah billingAmount diketik manual atau dihitung ulang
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

        // [Tahap 4] Akhiri override bila dasar perhitungan dihapus dan hitung ulang nilai bila non-override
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

        // [Tahap 5] Wajibkan alasan override apabila terjadi perubahan harga katalog/komputasi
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
     * Memeriksa apakah dasar perhitungan tagihan (`cost` atau `unit_price`) kosong.
     *
     * @param  ServicePricingType  $type  Tipe harga item
     * @param  array<string, mixed>  $state  State item
     * @return bool True jika dasar tidak tersedia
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
     * Menghitung nilai tagihan dari state harga item saat ini.
     *
     * @param  ServicePricingType  $type  Tipe harga item
     * @param  array<string, mixed>  $state  State item
     * @return string|null Nominal terhitung atau `null`
     */
    private function computed(ServicePricingType $type, array $state): ?string
    {
        return $this->pricing->computedBilling($type, $state['qty'], $state['unit_price'], $state['cost'], $state['fee_pct']);
    }

    /**
     * Membentuk `ValidationException` untuk satu kunci field.
     *
     * @param  string  $key  Kunci field validasi
     * @param  string  $message  Pesan kesalahan
     * @return ValidationException Exception siap lempar
     */
    private function invalid(string $key, string $message): ValidationException
    {
        return ValidationException::withMessages([$key => [$message]]);
    }

    // ============================================================================
    // 5. PRESENTASI OUTPUT AMAN BIAYA (PRESENTATION)
    // ============================================================================

    /**
     * Menyusun representasi JSON item job sheet dengan menyembunyikan `cost` dan `fee_pct`
     * bagi pemanggil tanpa `costs.view`, serta menyertakan flag `can_download` per lampiran.
     *
     * @param  JobOrderItem  $item  Model item job sheet
     * @param  bool  $canSeeCosts  Hak lihat biaya
     * @param  User|null  $user  Pengguna pemanggil
     * @return array<string, mixed> Payload item untuk SPA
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
