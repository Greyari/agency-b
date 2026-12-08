<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ParsesLookupParams;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\JobOrder;
use App\Models\ServiceItemPrice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * Class ClientController
 * ============================================================================
 * Deskripsi: Controller direktori klien/principal lokal Agency (data dimiliki
 *            sepenuhnya secara lokal tanpa sistem registri eksternal).
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `index()`   : Mendukung mode daftar penuh (`{ data }`), resolusi `ids`, atau
 *                  paginasi untuk dropdown pencarian (`ParsesLookupParams`).
 * 2. `store()`   : Validasi payload + cek duplikasi nama case-insensitive, lalu simpan.
 * 3. `update()`  : Perbarui data klien serta selaraskan snapshot `job_orders.owner_name`
 *                  bila nama klien berubah.
 * 4. `destroy()` : Tolak hapus (422) jika memiliki job order aktif atau tarif katalog.
 * ============================================================================
 */
class ClientController extends Controller
{
    use ParsesLookupParams;

    // ============================================================================
    // 1. ENDPOINT DAFTAR & CRUD KLIEN (HTTP HANDLERS)
    // ============================================================================

    /**
     * Menampilkan daftar klien (daftar utuh, lookup `ids`, atau paginasi).
     *
     * @param  Request  $request  Parameter filter (`ids`, `activeOnly`, `search`, `perPage`, `page`)
     * @return JsonResponse Respons JSON daftar klien atau paginator
     */
    public function index(Request $request): JsonResponse
    {
        $query = Client::query();

        if (($ids = $this->idList($request)) !== null) {
            $query->whereIn('id', $ids);
        } elseif ($request->boolean('activeOnly')) {
            $query->where('is_active', true);
        }

        if ($search = $request->input('search')) {
            $query->where(fn ($q) => $q
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('legal_name', "%{$search}%")
                ->orWhereLike('contact_name', "%{$search}%"));
        }

        // `id` as a tiebreaker keeps page boundaries stable when two clients share a name.
        $query->orderBy('name')->orderBy('id');

        if ($this->wantsPaging($request)) {
            return response()->json($query->paginate($this->perPage($request)));
        }

        return response()->json(['data' => $query->get()]);
    }

    /**
     * Membuat klien baru setelah memvalidasi keunikan nama case-insensitive.
     *
     * @param  Request  $request  Payload camelCase klien
     * @return JsonResponse Respons JSON `{ data: ... }` (201 Created)
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request);

        $client = Client::create($data);
        $client->created_by = $request->user()?->name;
        $client->save();

        return response()->json(['data' => $client], 201);
    }

    /**
     * Memperbarui data klien dan menyinkronkan snapshot `owner_name` pada job order terkait.
     *
     * @param  Request  $request  Payload camelCase klien
     * @param  Client  $client  Model klien target
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function update(Request $request, Client $client): JsonResponse
    {
        // [Tahap 1] Validasi payload dan perbarui atribut klien
        $data = $this->validatePayload($request, $client);

        $client->updated_by = $request->user()?->name;
        $client->update($data);

        // [Tahap 2] Ikuti perubahan nama pada snapshot owner_name di seluruh job order
        // Job orders keep a denormalised owner_name snapshot for lists —
        // follow a rename so old calls don't show a stale client name.
        if ($client->wasChanged('name')) {
            JobOrder::withTrashed()
                ->where('owner_id', $client->id)
                ->update(['owner_name' => $client->name]);
        }

        return response()->json(['data' => $client->fresh()]);
    }

    /**
     * Menghapus klien secara soft-delete jika tidak memiliki job order atau tarif katalog.
     *
     * @param  Client  $client  Model klien target
     * @return Response|JsonResponse 204 No Content atau 422 jika masih dirujuk
     */
    public function destroy(Client $client): Response|JsonResponse
    {
        if (JobOrder::where('owner_id', $client->id)->exists()) {
            return response()->json([
                'message' => 'This client has job orders; deactivate it instead of deleting.',
            ], 422);
        }

        // A soft delete never fires the foreign key. The guard is here so a deleted client does not leave a price list behind.
        if (ServiceItemPrice::where('client_id', $client->id)->exists()) {
            return response()->json([
                'message' => 'This client has catalog prices; deactivate it instead of deleting.',
            ], 422);
        }

        $client->delete();

        return response()->noContent();
    }

    // ============================================================================
    // 2. HELPER VALIDASI & NORMALISASI PAYLOAD (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Menormalkan payload camelCase ke snake_case, memvalidasi aturan kolom, dan
     * memeriksa keunikan nama secara case-insensitive (selaras partial unique index PostgreSQL).
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  Client|null  $current  Klien saat ini (saat update) untuk pengecualian unik
     * @return array<string, mixed> Data tervalidasi siap simpan
     *
     * @throws ValidationException Jika nama duplikat atau input tidak valid
     */
    private function validatePayload(Request $request, ?Client $current = null): array
    {
        $blank = fn ($v) => ($v === '' ? null : $v);

        $request->merge([
            'name' => trim((string) $request->input('name')),
            'legal_name' => $blank($request->input('legalName')),
            'billing_address' => $blank($request->input('billingAddress')),
            'contact_name' => $blank($request->input('contactName')),
            'contact_email' => $blank($request->input('contactEmail')),
            'contact_phone' => $blank($request->input('contactPhone')),
        ]);

        // B3/AST extended defaults. Partial: a form that does not send them keeps existing values.
        foreach ([
            'fax' => 'fax',
            'website' => 'website',
            'defaultCurrency' => 'default_currency',
            'paymentTermsDays' => 'payment_terms_days',
            'defaultDiscountPct' => 'default_discount_pct',
        ] as $key => $column) {
            if (array_key_exists($key, $request->all())) {
                $request->merge([$column => $blank($request->input($key))]);
            }
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'billing_address' => ['nullable', 'string'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'fax' => ['sometimes', 'nullable', 'string', 'max:64'],
            'website' => ['sometimes', 'nullable', 'string', 'max:255'],
            'default_currency' => ['sometimes', 'required', Rule::in(Invoice::CURRENCIES)],
            'payment_terms_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
            'default_discount_pct' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'isActive' => ['nullable', 'boolean'],
        ]);

        // Case-insensitive duplicate check, mirroring the partial unique
        // index (Rule::unique is case-sensitive on Postgres).
        $duplicate = Client::whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])
            ->when($current, fn ($q) => $q->whereKeyNot($current->id))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'name' => ['A client with this name already exists.'],
            ]);
        }

        if ($request->filled('isActive')) {
            $data['is_active'] = $request->boolean('isActive');
        }
        unset($data['isActive']);

        return $data;
    }
}
