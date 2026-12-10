<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ChecksCostVisibility;
use App\Concerns\ParsesLookupParams;
use App\Http\Controllers\Controller;
use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\FollowUp;
use App\Models\Invoice;
use App\Models\JobOrder;
use App\Models\User;
use App\Services\InvoiceBilling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * Class JobOrderController
 * ============================================================================
 * Deskripsi: Controller papan job order (`enquiry` -> `ongoing` -> `departed`
 *            atau `lost`). Kapal dicari/dibuat otomatis secara lokal berdasarkan
 *            nama saat pembuatan; klien berasal dari tabel `clients` lokal.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `index()` / `show()` / `billingSummary()` : Daftar papan (dengan `billing_status`),
 *    mode compact untuk dropdown, detail job order, dan ringkasan penagihan.
 * 2. `store()`         : Tentukan mata uang bawaan klien, find-or-create kapal race-safe,
 *                        dan buat job order dalam `DB::transaction` (agar kegagalan
 *                        tidak membakar nomor JO).
 * 3. `update()`        : Pembaruan parsial dengan penguncian baris saat mengubah `currency`.
 * 4. `setStatus()` / `addFollowUp()` / `destroy()` / `picOptions()` : Transisi status,
 *                        catatan follow-up, soft-delete aman, dan opsi dropdown PIC.
 * ============================================================================
 */
class JobOrderController extends Controller
{
    use ChecksCostVisibility;
    use ParsesLookupParams;

    // ============================================================================
    // 1. KONSTANTA PEMETAAN FIELD & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Peta kunci camelCase request -> kolom snake_case (`picInternal` read-only sejak B3). */
    private const FIELDS = [
        'agencyVesselId' => 'agency_vessel_id',
        'vesselName' => 'vessel_name',
        'secondaryVesselId' => 'secondary_vessel_id',
        'secondaryVesselName' => 'secondary_vessel_name',
        'callType' => 'call_type',
        'subject' => 'subject',
        'ownerId' => 'owner_id',
        'ownerName' => 'owner_name',
        'eta' => 'eta',
        'etd' => 'etd',
        'ata' => 'ata',
        'atd' => 'atd',
        'location' => 'location',
        'superintendent' => 'superintendent',
        'notes' => 'notes',
        'marketingPicId' => 'marketing_pic_id',
        'opsPicId' => 'ops_pic_id',
        'currency' => 'currency',
    ];

    /**
     * Inisialisasi controller dengan layanan ringkasan & status penagihan.
     *
     * @param  InvoiceBilling  $billing  Layanan ringkasan dan status billing job order
     */
    public function __construct(private readonly InvoiceBilling $billing) {}

    // ============================================================================
    // 2. ENDPOINT BACA PAPAN, DETAIL & RINGKASAN PENAGIHAN (READ HANDLERS)
    // ============================================================================

    /**
     * Menampilkan daftar job order berhalaman (mode papan lengkap atau `compact=1` untuk dropdown).
     *
     * @param  Request  $request  Filter (`status`, `search`, `ids`, `compact`, `perPage`, `page`)
     * @return JsonResponse Paginator job order
     */
    public function index(Request $request): JsonResponse
    {
        $compact = $request->boolean('compact');

        $query = $compact
            ? JobOrder::query()->with(['vessel:id,name,flag,grt,grt_numeric,loa_meters,trade_type', 'secondaryVessel:id,name,flag,grt,grt_numeric'])
            : $this->boardQuery();

        if (($ids = $this->idList($request)) !== null) {
            $query->whereIn('id', $ids);
        } elseif ($status = $request->input('status')) {
            $query->whereIn('status', array_map('trim', explode(',', (string) $status)));
        }

        if ($search = $request->input('search')) {
            $query->where(fn ($q) => $q
                ->whereLike('jo_number', "%{$search}%")
                ->orWhereLike('vessel_name', "%{$search}%")
                ->orWhereLike('secondary_vessel_name', "%{$search}%")
                ->orWhereLike('subject', "%{$search}%")
                ->orWhereLike('owner_name', "%{$search}%")
                ->orWhereLike('superintendent', "%{$search}%"));
        }

        // `id` as a tiebreaker: calls often share an ETA, and a page boundary must not repeat or skip a row.
        $page = $query->orderByRaw('eta DESC NULLS LAST')->orderBy('id')
            ->paginate($this->perPage($request, 25, $compact ? 100 : 200));

        if (! $compact) {
            $this->withBillingStatus($page->getCollection());
        }

        return response()->json($page);
    }

    /**
     * Menampilkan detail satu job order dalam format baris papan lengkap.
     * `GET /api/v1/job-orders/{jobOrder}`.
     *
     * @param  JobOrder  $jobOrder  Model job order target
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function show(JobOrder $jobOrder): JsonResponse
    {
        return response()->json(['data' => $this->withBillingStatus($this->boardQuery()->findOrFail($jobOrder->id))]);
    }

    /**
     * Menampilkan ringkasan penagihan, kategori, item, dan daftar invoice job order.
     * `GET /api/v1/job-orders/{jobOrder}/billing-summary` (`cost` & `profit` hanya untuk `costs.view`).
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  JobOrder  $jobOrder  Model job order target
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function billingSummary(Request $request, JobOrder $jobOrder): JsonResponse
    {
        return response()->json(['data' => $this->billing->summary($jobOrder, $this->canSeeCosts($request))]);
    }

    // ============================================================================
    // 3. ENDPOINT TULIS, STATUS, FOLLOW-UP & HAPUS (WRITE HANDLERS)
    // ============================================================================

    /**
     * Membuat job order baru sekaligus mencari/membuat kapal lokal dan menerbitkan nomor JO.
     *
     * @param  Request  $request  Payload camelCase job order baru
     * @return JsonResponse Respons JSON `{ data: ... }` (201 Created)
     */
    public function store(Request $request): JsonResponse
    {
        // [Tahap 1] Validasi payload dan resolusi kapal utama (prioritas `agencyVesselId`, atau nama kapal)
        $data = $this->validatePayload($request);

        if (! empty($data['agency_vessel_id'])) {
            $vessel = AgencyVessel::findOrFail($data['agency_vessel_id']);
            $data['vessel_name'] ??= $vessel->name;
        } else {
            $vessel = $this->findOrCreateVessel(
                trim((string) $data['vessel_name']),
                $request->input('flag') ?: null,
                $request->input('grt') ?: null,
            );
        }

        // [Tahap 2] Auto-fill Perusahaan (`owner_id`) dari `vessel.default_client_id` bila tidak dikirim (Option B)
        if (! filled($data['owner_id'] ?? null) && $vessel->default_client_id !== null) {
            if ($defaultClient = Client::find($vessel->default_client_id)) {
                $data['owner_id'] = $defaultClient->id;
                $data['owner_name'] ??= $defaultClient->name;
            }
        }

        // The client's default currency unless the caller chose one: one currency per job order (B3).
        $data['currency'] ??= Client::find($data['owner_id'] ?? null)?->default_currency ?? 'USD';

        $data = $this->resolveSecondaryVessel($data, $request);

        if (! filled($data['subject'] ?? null)) {
            $data['subject'] = JobOrder::composeSubject(
                $data['vessel_name'],
                $data['secondary_vessel_name'] ?? null,
                $data['call_type'] ?? null,
            );
        }

        if (($data['status'] ?? 'enquiry') === 'appointed') {
            $data['appointed_at'] = now();
        }

        // [Tahap 3] Simpan job order dalam DB::transaction agar gagal simpan tidak membakar nomor JO
        // A transaction, so a failed insert gives its JO number back (see JobOrder::booted). A new job order has no
        // invoice: what is done for it goes on its job sheet, and Finance invoices from that (B5 removed the automatic draft).
        $jobOrder = DB::transaction(function () use ($data, $vessel, $request) {
            $jobOrder = JobOrder::create([...$data, 'agency_vessel_id' => $vessel->id]);
            $jobOrder->created_by = $request->user()?->name;
            $jobOrder->save();

            return $jobOrder;
        });

        return response()->json(['data' => $this->withBillingStatus(
            $jobOrder->load(['vessel:id,name,flag,grt,grt_numeric,loa_meters,trade_type,ex_vessel_name,default_client_id', 'secondaryVessel:id,name,flag,grt,grt_numeric,loa_meters,trade_type,ex_vessel_name', 'marketingPic:id,name', 'opsPic:id,name'])->loadCount(['items', 'invoices'])
        )], 201);
    }

    /**
     * Memperbarui header job order secara parsial (mengunci baris jika `currency` berubah).
     *
     * @param  Request  $request  Payload pembaruan camelCase
     * @param  JobOrder  $jobOrder  Model job order target
     * @return JsonResponse Respons JSON `{ data: ... }` terbaru
     */
    public function update(Request $request, JobOrder $jobOrder): JsonResponse
    {
        // [Tahap 1] Validasi payload parsial (nama kapal hanya diubah dari halaman kapal)
        $data = $this->validatePayload($request, $jobOrder);
        unset($data['vessel_name']); // vessel is fixed once created; rename via vessels page

        $previousAutoSubject = JobOrder::composeSubject($jobOrder->vessel_name, $jobOrder->secondary_vessel_name, $jobOrder->call_type);
        $data = $this->resolveSecondaryVessel($data, $request);

        $nextSecondary = array_key_exists('secondary_vessel_name', $data) ? $data['secondary_vessel_name'] : $jobOrder->secondary_vessel_name;
        $nextCallType = array_key_exists('call_type', $data) ? $data['call_type'] : $jobOrder->call_type;
        $metaChanged = array_key_exists('secondary_vessel_id', $data)
            || array_key_exists('secondary_vessel_name', $data)
            || array_key_exists('call_type', $data);

        if (array_key_exists('subject', $data) && ! filled($data['subject'])) {
            $data['subject'] = JobOrder::composeSubject($jobOrder->vessel_name, $nextSecondary, $nextCallType);
        } elseif (! array_key_exists('subject', $data) && $metaChanged && ($jobOrder->subject === null || $jobOrder->subject === $previousAutoSubject)) {
            $data['subject'] = JobOrder::composeSubject($jobOrder->vessel_name, $nextSecondary, $nextCallType);
        }

        $currencyChanges = array_key_exists('currency', $data) && $data['currency'] !== $jobOrder->currency;

        // [Tahap 2] Kunci baris jika mata uang berubah lalu simpan pembaruan
        DB::transaction(function () use ($request, $jobOrder, $data, $currencyChanges) {
            if ($currencyChanges) {
                // The row lock serialises this check with adding a job sheet item or a first invoice (JobOrderItemController::store
                // and InvoiceDrafts::create take the same lock), so neither can land in the old currency after the change.
                $locked = JobOrder::whereKey($jobOrder->id)->lockForUpdate()->firstOrFail();

                if ($locked->currencyLocked()) {
                    throw ValidationException::withMessages([
                        'currency' => ['The currency is fixed once the job order has job sheet items or an invoice.'],
                    ]);
                }
            }

            $jobOrder->updated_by = $request->user()?->name;
            $jobOrder->update($data);
        });

        return response()->json(['data' => $this->withBillingStatus(
            $jobOrder->fresh($this->boardRelations())->loadCount(['items', 'invoices'])
        )]);
    }

    /**
     * Memindahkan status siklus hidup job order (`POST /api/v1/job-orders/{jobOrder}/status`).
     *
     * @param  Request  $request  Payload `{ status }`
     * @param  JobOrder  $jobOrder  Model job order target
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function setStatus(Request $request, JobOrder $jobOrder): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(JobOrder::STATUSES)]]);

        $updates = ['status' => $data['status']];

        if ($data['status'] === 'appointed' && $jobOrder->appointed_at === null) {
            $updates['appointed_at'] = now();
        }

        $jobOrder->updated_by = $request->user()?->name;
        $jobOrder->update($updates);

        return response()->json(['data' => $jobOrder->fresh()]);
    }

    /**
     * Menambahkan catatan tindak lanjut baru ke job order (`POST /api/v1/job-orders/{jobOrder}/follow-ups`).
     *
     * @param  Request  $request  Payload `{ date, note }`
     * @param  JobOrder  $jobOrder  Model job order target
     * @return JsonResponse Respons JSON baris papan terbaru (201 Created)
     */
    public function addFollowUp(Request $request, JobOrder $jobOrder): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'note' => ['required', 'string'],
        ]);

        $followUp = new FollowUp([
            'job_order_id' => $jobOrder->id,
            'follow_up_date' => $data['date'],
            'note' => $data['note'],
        ]);
        $followUp->created_by = $request->user()?->name;
        $followUp->save();

        return response()->json(['data' => $this->withBillingStatus($this->boardQuery()->findOrFail($jobOrder->id))], 201);
    }

    /**
     * Menghapus job order secara soft-delete bila tidak memiliki invoice maupun item job sheet.
     *
     * @param  JobOrder  $jobOrder  Model job order target
     * @return Response|JsonResponse 204 No Content atau 422 jika memiliki invoice/item
     */
    public function destroy(JobOrder $jobOrder): Response|JsonResponse
    {
        return DB::transaction(function () use ($jobOrder) {
            $locked = JobOrder::whereKey($jobOrder->id)->lockForUpdate()->firstOrFail();

            if ($locked->invoices()->exists()) {
                return response()->json([
                    'message' => 'This job order has invoices; it cannot be deleted.',
                ], 422);
            }

            if ($locked->items()->exists()) {
                return response()->json([
                    'message' => 'This job order has job sheet items; it cannot be deleted.',
                ], 422);
            }

            $locked->delete();

            return response()->noContent();
        });
    }

    /**
     * Mengembalikan daftar pengguna (`id`, `name`) untuk dropdown pilihan Marketing/Ops PIC.
     * `GET /api/v1/job-orders/pic-options`.
     *
     * @param  Request  $request  Parameter `ids`, `search`, `perPage`, `page`
     * @return JsonResponse Paginator opsi PIC
     */
    public function picOptions(Request $request): JsonResponse
    {
        $query = User::query()->select(['id', 'name']);

        if (($ids = $this->idList($request)) !== null) {
            // users.id is bigint: PostgreSQL fails the whole query on a non-numeric (22P02) or out-of-range (22003)
            // literal instead of matching nothing. A positive PHP int is exactly the positive bigint range.
            $query->whereIn('id', array_values(array_filter(array_map(
                fn (string $id) => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
                $ids,
            ))));
        } else {
            $query->where('is_active', true);
        }

        if ($search = $request->input('search')) {
            $query->whereLike('name', "%{$search}%");
        }

        return response()->json($query->orderBy('name')->orderBy('id')->paginate($this->perPage($request, 20)));
    }

    // ============================================================================
    // 4. HELPER QUERY, VESSEL & VALIDASI PAYLOAD (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Relasi standar yang dibawa oleh baris papan job order dan dialog detail.
     *
     * @return list<string>
     */
    private function boardRelations(): array
    {
        return [
            'vessel:id,name,flag,grt,grt_numeric,loa_meters,trade_type,ex_vessel_name',
            'secondaryVessel:id,name,flag,grt,grt_numeric,loa_meters,trade_type,ex_vessel_name',
            'marketingPic:id,name',
            'opsPic:id,name',
            'followUps',
        ];
    }

    /**
     * Query dasar papan job order lengkap dengan relasi dan hitungan kunci mata uang.
     *
     * @return Builder<JobOrder>
     */
    private function boardQuery(): Builder
    {
        return JobOrder::query()->with($this->boardRelations())->withCount(['items', 'invoices']);
    }

    /**
     * Menyisipkan atribut `billing_status` secara batch pada satu model atau koleksi job order.
     *
     * @param  JobOrder|Collection<int, JobOrder>  $rows  Model atau koleksi job order
     * @return JobOrder|Collection<int, JobOrder> Model atau koleksi dengan `billing_status`
     */
    private function withBillingStatus(JobOrder|Collection $rows): JobOrder|Collection
    {
        $models = $rows instanceof JobOrder ? collect([$rows]) : $rows;
        $statuses = $this->billing->statusesFor($models->pluck('id')->all());

        $models->each(fn (JobOrder $row) => $row->setAttribute('billing_status', $statuses[$row->id]));

        return $rows;
    }

    /**
     * Mencari atau membuat kapal lokal secara case-insensitive dan aman terhadap race condition.
     *
     * @param  string  $name  Nama kapal tertrim
     * @param  string|null  $flag  Bendera kapal
     * @param  string|null  $grt  Gross tonnage kapal
     * @return AgencyVessel Model kapal terkait
     */
    private function findOrCreateVessel(string $name, ?string $flag, ?string $grt): AgencyVessel
    {
        $find = fn () => AgencyVessel::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

        if ($existing = $find()) {
            return $existing;
        }

        try {
            return AgencyVessel::create([
                'name' => $name,
                'flag' => $flag,
                'grt' => $grt,
                'grt_numeric' => AgencyVessel::parseNumericGrt($grt),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $find() ?? throw new \RuntimeException('Vessel lookup failed after unique violation.');
        }
    }

    /**
     * Menyelaraskan pasangan `secondary_vessel_id` dan `secondary_vessel_name` untuk kombinasi tug + barge.
     *
     * @param  array<string, mixed>  $data  Payload tervalidasi
     * @param  Request  $request  Payload HTTP masuk (opsional `secondaryFlag` / `secondaryGrt`)
     * @return array<string, mixed> Data dengan `secondary_vessel_id` & `secondary_vessel_name` tersinkron
     */
    private function resolveSecondaryVessel(array $data, Request $request): array
    {
        $hasId = array_key_exists('secondary_vessel_id', $data);
        $hasName = array_key_exists('secondary_vessel_name', $data);

        if ($hasId) {
            if ($data['secondary_vessel_id'] === null) {
                $data['secondary_vessel_name'] ??= null;
            } elseif (! $hasName || ! filled($data['secondary_vessel_name'])) {
                $data['secondary_vessel_name'] = AgencyVessel::find($data['secondary_vessel_id'])?->name;
            }
        } elseif ($hasName && filled($data['secondary_vessel_name'])) {
            $barge = $this->findOrCreateVessel(
                trim((string) $data['secondary_vessel_name']),
                $request->input('secondaryFlag') ?: null,
                $request->input('secondaryGrt') ?: null,
            );
            $data['secondary_vessel_id'] = $barge->id;
            $data['secondary_vessel_name'] = $barge->name;
        }

        return $data;
    }

    /**
     * Memetakan dan memvalidasi payload camelCase (parsial saat update), mengonversi ATA/ATD
     * ke UTC, serta memastikan tanggal keberangkatan tidak mendahului tanggal kedatangan.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  JobOrder|null  $current  Model saat ini (saat update)
     * @return array<string, mixed> Data kolom snake_case tervalidasi
     */
    private function validatePayload(Request $request, ?JobOrder $current = null): array
    {
        // [Tahap 1] Petakan field camelCase yang dikirim dan normalisasi '' -> null
        $input = $request->all();
        $merge = [];

        foreach (self::FIELDS as $key => $column) {
            if (array_key_exists($key, $input)) {
                $merge[$column] = $input[$key] === '' ? null : $input[$key];
            }
        }

        // Status is set at creation and thereafter only via setStatus(), never by a header PUT.
        if ($current === null) {
            $merge['status'] = $request->input('status', 'enquiry');
        }

        $request->merge($merge);

        // [Tahap 2] Validasi aturan tipe (uuid/integer sebelum exists untuk mencegah 500 di PostgreSQL)
        $rules = [
            'agency_vessel_id' => ['bail', 'sometimes', 'nullable', 'uuid', 'exists:agency_vessels,id'],
            'vessel_name' => [$current === null ? 'required_without:agency_vessel_id' : 'sometimes', 'nullable', 'string', 'max:255'],
            'secondary_vessel_id' => ['bail', 'sometimes', 'nullable', 'uuid', 'exists:agency_vessels,id'],
            'secondary_vessel_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'call_type' => ['sometimes', 'nullable', Rule::in(JobOrder::CALL_TYPES)],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            // The type rule (uuid, integer) stays before `exists`: Laravel never runs `exists` once an earlier rule failed,
            // and on PostgreSQL an `exists` query with a malformed id is a 500, not "does not exist". SQLite cannot see
            // the difference; tests/Integration/JobOrderFieldsPostgresTest fails when the order is lost.
            'owner_id' => ['bail', 'sometimes', 'nullable', 'uuid', 'exists:clients,id'],
            'owner_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'eta' => ['sometimes', 'nullable', 'date'],
            'etd' => ['sometimes', 'nullable', 'date'],
            'ata' => ['sometimes', 'nullable', 'date'],
            'atd' => ['sometimes', 'nullable', 'date'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'superintendent' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'marketing_pic_id' => ['bail', 'sometimes', 'nullable', 'integer', 'exists:users,id'],
            'ops_pic_id' => ['bail', 'sometimes', 'nullable', 'integer', 'exists:users,id'],
            'currency' => ['sometimes', 'required', Rule::in(Invoice::CURRENCIES)],
        ];

        if ($current === null) {
            $rules['status'] = [Rule::in(JobOrder::STATUSES)];
        }

        $data = $request->validate($rules);

        // [Tahap 3] Konversi ATA/ATD ke UTC dan pastikan ETD >= ETA serta ATD >= ATA
        // ATA/ATD are instants. The column has no zone and the app runs in UTC, so a value sent with an offset
        // (+07:00) is converted, not stored as the wall time it names (which would be 7 hours late).
        foreach (['ata', 'atd'] as $field) {
            if (($data[$field] ?? null) !== null) {
                $data[$field] = Carbon::parse($data[$field])->utc();
            }
        }

        $this->assertNotBefore($data, $current, 'eta', 'etd', 'The ETD may not be before the ETA.');
        $this->assertNotBefore($data, $current, 'ata', 'atd', 'The ATD may not be before the ATA.');

        return $data;
    }

    /**
     * Memastikan tanggal akhir (`$to`) tidak mendahului tanggal awal (`$from`) pada state hasil edit.
     *
     * @param  array<string, mixed>  $data  Data masukan tervalidasi
     * @param  JobOrder|null  $current  Model saat ini
     * @param  string  $from  Nama kolom awal
     * @param  string  $to  Nama kolom akhir
     * @param  string  $message  Pesan validasi bila melanggar
     *
     * @throws ValidationException Jika `$to < $from`
     */
    private function assertNotBefore(array $data, ?JobOrder $current, string $from, string $to, string $message): void
    {
        if (! array_key_exists($from, $data) && ! array_key_exists($to, $data)) {
            return; // an unrelated edit never trips over old data
        }

        $start = array_key_exists($from, $data) ? $data[$from] : $current?->{$from};
        $end = array_key_exists($to, $data) ? $data[$to] : $current?->{$to};

        if ($start !== null && $end !== null && Carbon::parse($end)->lt(Carbon::parse($start))) {
            throw ValidationException::withMessages([$to => [$message]]);
        }
    }
}
