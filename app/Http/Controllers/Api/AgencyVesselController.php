<?php

namespace App\Http\Controllers\Api;

use App\Models\AgencyVessel;
use App\Models\Invoice;
use App\Models\JobOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * ============================================================================
 * Class AgencyVesselController
 * ============================================================================
 * Deskripsi: Controller CRUD untuk registri kapal eksternal (`AgencyVessel`)
 *            berdasarkan `ReferenceCrudController`. Menjaga sinkronisasi snapshot
 *            `job_orders.vessel_name` saat nama kapal diubah dan mencegah penghapusan
 *            kapal yang masih dirujuk job order.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `update()`  : Memperbarui kapal lalu menyelaraskan `vessel_name` di seluruh
 *                  `JobOrder` (termasuk soft-deleted) jika nama berubah.
 * 2. `destroy()` : Menolak penghapusan (HTTP 422) jika kapal masih dipakai oleh
 *                  job order agar pengguna menonaktifkan kapal (`isActive = false`).
 * ============================================================================
 */
class AgencyVesselController extends ReferenceCrudController
{
    // ============================================================================
    // 1. KONFIGURASI MODEL & VALIDASI (CONFIGURATION)
    // ============================================================================

    /** @var class-string<AgencyVessel> */
    protected string $model = AgencyVessel::class;

    /** Proyeksi kolom perusahaan default untuk auto-fill `To:` / `Attn:` saat membuat call. */
    private const DEFAULT_CLIENT = 'defaultClient:id,name,legal_name,contact_name,contact_email,contact_phone,billing_address,fax,website,default_currency,default_discount_pct';

    /**
     * Menampilkan daftar seluruh kapal beserta relasi `defaultClient` dan jumlah kunjungan (`job_orders_count`).
     */
    public function index(Request $request): JsonResponse
    {
        $query = AgencyVessel::query()->with(self::DEFAULT_CLIENT)->withCount('jobOrders');

        if ($request->boolean('activeOnly')) {
            $query->where('is_active', true);
        }

        if ($search = $request->input('search')) {
            $query->whereLike('name', "%{$search}%");
        }

        return response()->json(['data' => $query->orderBy('name')->get()]);
    }

    /**
     * Menyimpan kapal baru lalu mengembalikannya beserta `defaultClient`.
     */
    public function store(Request $request): JsonResponse
    {
        $response = parent::store($request);
        $data = $response->getData(true);

        if (isset($data['data']['id'])) {
            $vessel = AgencyVessel::with(self::DEFAULT_CLIENT)->withCount('jobOrders')->find($data['data']['id']);

            return response()->json(['data' => $vessel], 201);
        }

        return $response;
    }

    /**
     * Menampilkan riwayat lengkap kunjungan kapal (`job_orders`) dan seluruh invoice terkait (`GET /vessels/{vessel}/history`).
     */
    public function history(AgencyVessel $vessel): JsonResponse
    {
        $vessel->load(self::DEFAULT_CLIENT);

        $jobOrders = JobOrder::query()
            ->where(fn ($q) => $q->where('agency_vessel_id', $vessel->id)->orWhere('secondary_vessel_id', $vessel->id))
            ->with([
                'vessel:id,name,grt,grt_numeric',
                'secondaryVessel:id,name,grt,grt_numeric',
                'client:id,name,contact_name,contact_email,contact_phone',
                'marketingPic:id,name',
                'opsPic:id,name',
            ])
            ->withCount(['items', 'invoices'])
            ->orderByDesc('eta')
            ->orderByDesc('created_at')
            ->get();

        $invoices = $jobOrders->isEmpty()
            ? collect()
            : Invoice::query()
                ->whereIn('job_order_id', $jobOrders->pluck('id')->all())
                ->where('status', '<>', 'void')
                ->with(['jobOrder:id,jo_number,vessel_name,secondary_vessel_name,call_type,subject'])
                ->withSum('lines as lines_sum', 'amount')
                ->withSum('payments as payments_sum', 'amount')
                ->orderByDesc('invoice_date')
                ->orderByDesc('created_at')
                ->get();

        return response()->json([
            'data' => [
                'vessel' => $vessel,
                'job_orders' => $jobOrders,
                'invoices' => $invoices,
                'summary' => [
                    'total_calls' => $jobOrders->count(),
                    'total_invoices' => $invoices->count(),
                ],
            ],
        ]);
    }

    /**
     * Aturan validasi payload kapal (termasuk metrik teknis tarif maritim & `default_client_id`).
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return array<string, array<int, mixed>> Aturan validasi Laravel
     */
    protected function rules(Request $request): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'flag' => ['nullable', 'string', 'max:100'],
            'grt' => ['nullable', 'string', 'max:50'],
            'grt_numeric' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'loa_meters' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999.99', 'decimal:0,2'],
            'trade_type' => ['sometimes', 'required', Rule::in(AgencyVessel::TRADE_TYPES)],
            'ex_vessel_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'default_client_id' => ['bail', 'sometimes', 'nullable', 'uuid', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * Memetakan field camelCase kapal menjadi kolom snake_case dan mem-parsing `grt_numeric` otomatis
     * dari `grt` bila `grtNumeric` tidak dikirimkan secara eksplisit.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return array<string, mixed> Atribut ternormalisasi
     */
    protected function payload(Request $request): array
    {
        $input = $request->all();
        $blank = fn (mixed $v): mixed => ($v === '' ? null : $v);

        $mapped = [
            'is_active' => $request->boolean('isActive', true),
        ];

        $camelMap = [
            'grtNumeric' => 'grt_numeric',
            'loaMeters' => 'loa_meters',
            'tradeType' => 'trade_type',
            'exVesselName' => 'ex_vessel_name',
            'defaultClientId' => 'default_client_id',
        ];

        foreach ($camelMap as $camel => $column) {
            if (array_key_exists($camel, $input)) {
                $mapped[$column] = $blank($input[$camel]);
            }
        }

        // Auto-parse grt_numeric saat string GRT diberikan tanpa override eksplisit grtNumeric.
        if (! array_key_exists('grt_numeric', $mapped)
            && ! array_key_exists('grt_numeric', $input)
            && array_key_exists('grt', $input)) {
            $parsed = AgencyVessel::parseNumericGrt($blank($input['grt']) !== null ? (string) $input['grt'] : null);

            if ($parsed !== null) {
                $mapped['grt_numeric'] = $parsed;
            }
        }

        // Default trade_type hanya pada pembuatan baru jika tidak dikirimkan.
        if (! $request->route('id')
            && ! array_key_exists('trade_type', $mapped)
            && ! array_key_exists('trade_type', $input)) {
            $mapped['trade_type'] = 'foreign';
        }

        return $mapped;
    }

    // ============================================================================
    // 2. ENDPOINT OVERRIDE SINKRONISASI & GUARD HAPUS (HTTP HANDLERS)
    // ============================================================================

    /**
     * Memperbarui data kapal dan menyinkronkan snapshot `vessel_name` pada job order terkait.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  string  $id  UUID kapal target
     * @return JsonResponse Respons JSON data kapal terbaru
     */
    public function update(Request $request, string $id): JsonResponse
    {
        // [Tahap 1] Perbarui entitas kapal melalui ReferenceCrudController
        $response = parent::update($request, $id);

        // [Tahap 2] Selaraskan snapshot vessel_name pada seluruh job order terkait
        // Job orders keep a denormalised vessel_name snapshot for lists — follow a rename,
        // as ClientController does for owner_name.
        $name = AgencyVessel::findOrFail($id)->name;
        JobOrder::withTrashed()
            ->where('agency_vessel_id', $id)
            ->where('vessel_name', '!=', $name)
            ->update(['vessel_name' => $name]);
        JobOrder::withTrashed()
            ->where('secondary_vessel_id', $id)
            ->where(fn ($q) => $q->whereNull('secondary_vessel_name')->orWhere('secondary_vessel_name', '!=', $name))
            ->update(['secondary_vessel_name' => $name]);

        return response()->json([
            'data' => AgencyVessel::with(self::DEFAULT_CLIENT)->withCount('jobOrders')->findOrFail($id),
        ]);
    }

    /**
     * Menghapus kapal bila belum pernah dirujuk oleh job order mana pun.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  string  $id  UUID kapal target
     * @return Response|JsonResponse 204 No Content atau 422 jika masih dirujuk
     */
    public function destroy(Request $request, string $id): Response|JsonResponse
    {
        // Deleted job orders count too: they still point at the vessel.
        if (JobOrder::withTrashed()->where('agency_vessel_id', $id)->exists()) {
            return response()->json([
                'message' => 'This vessel has job orders; deactivate it instead of deleting.',
            ], 422);
        }

        return parent::destroy($request, $id);
    }
}
