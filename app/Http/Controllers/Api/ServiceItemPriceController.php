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
 * ============================================================================
 * Class ServiceItemPriceController
 * ============================================================================
 * Deskripsi: Controller tarif bertanggal untuk item katalog layanan (tarif
 *            khusus klien atau tarif umum dengan `client_id = NULL`, per mata uang
 *            dan periode inklusif tanpa tumpang tindih). `fee_pct` disembunyikan
 *            bagi pemanggil tanpa kapabilitas `costs.view`.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `index()`   : Menampilkan tarif umum terlebih dahulu, lalu urut nama klien,
 *                  mata uang, dan tanggal mulai terbaru.
 * 2. `store()`   : Kunci baris `ServiceItem`, validasi payload & cek overlap tanggal, simpan.
 * 3. `update()`  : Kunci baris `ServiceItem`, refresh model harga, validasi parsial & cek overlap.
 * 4. `destroy()` : Hapus baris harga katalog.
 * ============================================================================
 */
class ServiceItemPriceController extends Controller
{
    use ChecksCostVisibility;

    // ============================================================================
    // 1. KONSTANTA PAYLOAD & RENTANG TANGGAL (CONSTANTS)
    // ============================================================================

    /** Daftar kunci payload camelCase yang diterima pada create/update harga. */
    private const KEYS = ['clientId', 'currency', 'unitPrice', 'feePct', 'discountPct', 'validFrom', 'validTo', 'notes'];

    /** Batas tanggal minimal dan maksimal yang valid di PostgreSQL (menghindari 22008). */
    private const EARLIEST = '1900-01-01';

    private const LATEST = '2999-12-31';

    // ============================================================================
    // 2. ENDPOINT DAFTAR & CRUD HARGA KATALOG (HTTP HANDLERS)
    // ============================================================================

    /**
     * Menampilkan seluruh tarif item katalog (tarif umum terlebih dahulu, lalu per klien).
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  ServiceItem  $item  Item katalog target
     * @return JsonResponse Daftar tarif item (`fee_pct` disembunyikan tanpa `costs.view`)
     */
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

    /**
     * Menambahkan tarif bertanggal baru untuk item katalog secara serial terhadap penulis lain.
     *
     * @param  Request  $request  Payload camelCase harga baru
     * @param  ServiceItem  $item  Item katalog induk
     * @return JsonResponse Respons JSON `{ data: ... }` (201 Created)
     */
    public function store(Request $request, ServiceItem $item): JsonResponse
    {
        $price = DB::transaction(function () use ($request, $item) {
            // [Tahap 1] Kunci baris ServiceItem agar pengecekan tumpang tindih periode serial
            // The row lock serialises every writer of this item's price list, so two requests cannot both pass the
            // overlap check and then both insert. Everything the validation reads about the item is read after it.
            $locked = ServiceItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            // [Tahap 2] Validasi payload dan pastikan periode tidak beririsan
            $data = $this->validatePayload($request, $locked);
            $this->assertNoOverlap($locked, $data);

            // [Tahap 3] Simpan baris tarif baru
            $price = new ServiceItemPrice($data + ['service_item_id' => $locked->id]);
            $price->created_by = $request->user()?->name;
            $price->save();

            return $price;
        });

        return response()->json(['data' => $this->present($price, $request)], 201);
    }

    /**
     * Memperbarui tarif katalog secara parsial di bawah kunci baris `ServiceItem`.
     *
     * @param  Request  $request  Payload pembaruan camelCase
     * @param  ServiceItemPrice  $price  Baris harga target
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function update(Request $request, ServiceItemPrice $price): JsonResponse
    {
        $price = DB::transaction(function () use ($request, $price) {
            // [Tahap 1] Kunci item induk lalu refresh model harga sebelum validasi
            $locked = ServiceItem::whereKey($price->service_item_id)->lockForUpdate()->firstOrFail();
            $price->refresh(); // it may have changed (or gone) while this request waited for the lock

            // [Tahap 2] Validasi state akhir dan pastikan periode baru tidak tumpang tindih
            $data = $this->validatePayload($request, $locked, $price);
            $this->assertNoOverlap($locked, $data, $price->id);

            // [Tahap 3] Simpan perubahan tarif
            $price->updated_by = $request->user()?->name;
            $price->update($data);

            return $price;
        });

        return response()->json(['data' => $this->present($price, $request)]);
    }

    /**
     * Menghapus satu baris harga katalog.
     *
     * @param  ServiceItemPrice  $price  Baris harga target
     * @return Response 204 No Content
     */
    public function destroy(ServiceItemPrice $price): Response
    {
        $price->delete();

        return response()->noContent();
    }

    // ============================================================================
    // 3. HELPER PRESENTASI, VALIDASI & DETEKSI OVERLAP (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memuat ulang relasi klien dan menyembunyikan `fee_pct` bila tanpa `costs.view`.
     *
     * @param  ServiceItemPrice  $price  Model tarif
     * @param  Request  $request  Payload HTTP masuk
     * @return ServiceItemPrice Model siap serialisasi
     */
    private function present(ServiceItemPrice $price, Request $request): ServiceItemPrice
    {
        $price->refresh()->load('client:id,name');

        return $this->withoutCosts($price, $this->canSeeCosts($request));
    }

    /**
     * Menyembunyikan `fee_pct` bagi pemanggil tanpa kapabilitas `costs.view`.
     *
     * @param  ServiceItemPrice  $price  Model tarif
     * @param  bool  $canSeeCosts  Hak lihat biaya
     * @return ServiceItemPrice Model dengan visibilitas disesuaikan
     */
    private function withoutCosts(ServiceItemPrice $price, bool $canSeeCosts): ServiceItemPrice
    {
        return $canSeeCosts ? $price : $price->makeHidden('fee_pct');
    }

    /**
     * Memvalidasi state akhir baris harga sesuai tipe penetapan harga item induk.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  ServiceItem  $item  Item katalog induk
     * @param  ServiceItemPrice|null  $current  Baris harga saat ini (saat update)
     * @return array<string, mixed> Atribut snake_case siap simpan
     *
     * @throws ValidationException Jika item ad-hoc atau input harga/periode tidak valid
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
            'discountPct' => $current->discount_pct,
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
            'discountPct' => ['bail', 'nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'validFrom' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:'.self::EARLIEST, 'before_or_equal:'.self::LATEST],
            'validTo' => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:validFrom', 'before_or_equal:'.self::LATEST],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];

        // Ceilings keep PostgreSQL from raising 22003 (numeric field overflow) on decimal(15,2) / decimal(5,2); at most two
        // decimals keep the databases agreeing (PostgreSQL rounds a third one on write, SQLite stores it verbatim).
        if ($item->pricing_type === ServicePricingType::FixedUnit) {
            $rules['unitPrice'] = ['bail', 'required', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'];
            $rules['feePct'] = ['bail', 'nullable', 'prohibited'];
        } elseif ($item->pricing_type->isFormula()) {
            $rules['unitPrice'] = ['bail', 'nullable', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'];
            $rules['feePct'] = ['bail', 'nullable', 'prohibited'];
        } else {
            $rules['unitPrice'] = ['bail', 'nullable', 'prohibited'];
            $rules['feePct'] = ['bail', 'nullable', 'numeric', 'min:0', 'max:999.99', 'decimal:0,2'];
        }

        $validated = Validator::make($candidate, $rules, [
            'unitPrice.required' => 'A fixed-unit item needs a unit price.',
            'unitPrice.prohibited' => 'A cost-plus item has a fee percentage, not a unit price.',
            'feePct.prohibited' => 'Only a cost-plus item has a fee percentage.',
            'validTo.after_or_equal' => 'The end of the period may not be before its start.',
        ])->validate();

        return [
            'client_id' => $validated['clientId'] ?? null,
            'currency' => $validated['currency'],
            'unit_price' => $validated['unitPrice'] ?? null,
            'fee_pct' => $validated['feePct'] ?? null,
            'discount_pct' => $validated['discountPct'] ?? null,
            'valid_from' => $validated['validFrom'],
            'valid_to' => $validated['validTo'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ];
    }

    /**
     * Menolak periode yang beririsan (inklusif) dengan tarif lain untuk item, klien
     * (NULL hanya cocok dengan NULL), dan mata uang yang sama. Wajib dipanggil di bawah
     * kunci baris item induk.
     *
     * @param  ServiceItem  $item  Item katalog induk
     * @param  array<string, mixed>  $data  Atribut kolom dari `validatePayload()`
     * @param  string|null  $ignoreId  UUID baris tarif saat ini (saat update)
     *
     * @throws ValidationException Jika periode tumpang tindih dengan tarif lain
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
}
