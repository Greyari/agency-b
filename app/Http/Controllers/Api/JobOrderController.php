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
 * The job-order board: enquiry → ongoing → departed (or lost). Vessels are
 * find-or-created locally by name at entry; clients are local (self-contained).
 */
class JobOrderController extends Controller
{
    use ChecksCostVisibility;
    use ParsesLookupParams;

    public function __construct(private readonly InvoiceBilling $billing) {}

    /**
     * `status` takes one status or a comma list (`ongoing,departed`). `compact=1` skips the follow-ups, counts and
     * billing status the board needs, which a dropdown does not. `ids` returns exactly those calls,
     * whatever their status, so a dropdown can label a saved value that is not on its current page.
     */
    public function index(Request $request): JsonResponse
    {
        $compact = $request->boolean('compact');

        $query = $compact ? JobOrder::query()->with(['vessel:id,name,flag,grt']) : $this->boardQuery();

        if (($ids = $this->idList($request)) !== null) {
            $query->whereIn('id', $ids);
        } elseif ($status = $request->input('status')) {
            $query->whereIn('status', array_map('trim', explode(',', (string) $status)));
        }

        if ($search = $request->input('search')) {
            $query->where(fn ($q) => $q
                ->whereLike('jo_number', "%{$search}%")
                ->orWhereLike('vessel_name', "%{$search}%")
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
     * What a board row carries. The list and the answer to a new follow-up use the same set, because the SPA puts
     * either into the detail dialog: the PIC names must survive it.
     *
     * @return list<string>
     */
    private function boardRelations(): array
    {
        return ['vessel:id,name,flag,grt', 'marketingPic:id,name', 'opsPic:id,name', 'followUps'];
    }

    /** A board row: the relations above plus the two counts the SPA reads to show the currency lock (`currencyLocked()`). */
    private function boardQuery(): Builder
    {
        return JobOrder::query()->with($this->boardRelations())->withCount(['items', 'invoices']);
    }

    /**
     * Sets `billing_status` for output, with one call however many rows there are.
     *
     * @param  JobOrder|Collection<int, JobOrder>  $rows
     * @return JobOrder|Collection<int, JobOrder>
     */
    private function withBillingStatus(JobOrder|Collection $rows): JobOrder|Collection
    {
        $models = $rows instanceof JobOrder ? collect([$rows]) : $rows;
        $statuses = $this->billing->statusesFor($models->pluck('id')->all());

        $models->each(fn (JobOrder $row) => $row->setAttribute('billing_status', $statuses[$row->id]));

        return $rows;
    }

    /** GET /api/v1/job-orders/{jobOrder} — one job order in the shape of a board row (the detail page). */
    public function show(JobOrder $jobOrder): JsonResponse
    {
        return response()->json(['data' => $this->withBillingStatus($this->boardQuery()->findOrFail($jobOrder->id))]);
    }

    /**
     * GET /api/v1/job-orders/{jobOrder}/billing-summary — what has been billed, invoiced and paid, per item and per category,
     * and the invoices of the job order. One answer for the job order card and the invoice builder (InvoiceBilling::summary).
     * Cost and profit are in it only for a role that holds `costs.view`.
     */
    public function billingSummary(Request $request, JobOrder $jobOrder): JsonResponse
    {
        return response()->json(['data' => $this->billing->summary($jobOrder, $this->canSeeCosts($request))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request);

        // The client's default currency unless the caller chose one: one currency per job order (B3).
        $data['currency'] ??= Client::find($data['owner_id'] ?? null)?->default_currency ?? 'USD';

        $vessel = $this->findOrCreateVessel(
            trim($data['vessel_name']),
            $request->input('flag') ?: null,
            $request->input('grt') ?: null,
        );

        // A transaction, so a failed insert gives its JO number back (see JobOrder::booted). A new job order has no
        // invoice: what is done for it goes on its job sheet, and Finance invoices from that (B5 removed the automatic draft).
        $jobOrder = DB::transaction(function () use ($data, $vessel, $request) {
            $jobOrder = JobOrder::create([...$data, 'agency_vessel_id' => $vessel->id]);
            $jobOrder->created_by = $request->user()?->name;
            $jobOrder->save();

            return $jobOrder;
        });

        return response()->json(['data' => $this->withBillingStatus(
            $jobOrder->load(['vessel:id,name,flag,grt', 'marketingPic:id,name', 'opsPic:id,name'])->loadCount(['items', 'invoices'])
        )], 201);
    }

    /**
     * Find-or-create the local vessel by case-insensitive name. Race-safe
     * against the agency_vessels_name_unique functional index: on a concurrent
     * insert we re-read the row the other request created.
     */
    private function findOrCreateVessel(string $name, ?string $flag, ?string $grt): AgencyVessel
    {
        $find = fn () => AgencyVessel::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

        if ($existing = $find()) {
            return $existing;
        }

        try {
            return AgencyVessel::create(['name' => $name, 'flag' => $flag, 'grt' => $grt]);
        } catch (UniqueConstraintViolationException) {
            return $find() ?? throw new \RuntimeException('Vessel lookup failed after unique violation.');
        }
    }

    public function update(Request $request, JobOrder $jobOrder): JsonResponse
    {
        $data = $this->validatePayload($request, $jobOrder);
        unset($data['vessel_name']); // vessel is fixed once created; rename via vessels page

        $currencyChanges = array_key_exists('currency', $data) && $data['currency'] !== $jobOrder->currency;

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
            $jobOrder->fresh(['vessel:id,name,flag,grt', 'marketingPic:id,name', 'opsPic:id,name', 'followUps'])->loadCount(['items', 'invoices'])
        )]);
    }

    /**
     * POST /api/v1/job-orders/{jobOrder}/status — { status } lifecycle move.
     */
    public function setStatus(Request $request, JobOrder $jobOrder): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(JobOrder::STATUSES)]]);

        $jobOrder->updated_by = $request->user()?->name;
        $jobOrder->update(['status' => $data['status']]);

        return response()->json(['data' => $jobOrder->fresh()]);
    }

    /**
     * POST /api/v1/job-orders/{jobOrder}/follow-ups — { date, note }.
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
     * DELETE (Admin) — soft delete, only for a call with no invoice at all (even an empty draft: delete it first; a void
     * version is history) and no job sheet items. The row lock makes the check final: adding an item or an invoice takes
     * the same lock.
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
     * GET /api/v1/job-orders/pic-options — the people a job order can name as marketing or ops PIC: id and name,
     * nothing else. Active accounts only, except `ids`, which labels a saved PIC even after deactivation.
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

    /** Request key → column. picInternal is not here: the old free-text PIC is read-only since B3. */
    private const FIELDS = [
        'vesselName' => 'vessel_name', 'ownerId' => 'owner_id', 'ownerName' => 'owner_name',
        'eta' => 'eta', 'etd' => 'etd', 'ata' => 'ata', 'atd' => 'atd',
        'location' => 'location', 'superintendent' => 'superintendent', 'notes' => 'notes',
        'marketingPicId' => 'marketing_pic_id', 'opsPicId' => 'ops_pic_id', 'currency' => 'currency',
    ];

    /**
     * Partial on update: only the keys the request carries are validated and written. An explicit null or '' clears
     * a field; a key that is not sent keeps its value (the header PUT used to blank every field it omitted).
     *
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, ?JobOrder $current = null): array
    {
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

        $rules = [
            'vessel_name' => [$current === null ? 'required' : 'sometimes', 'string', 'max:255'],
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

    /** Departure may not precede arrival, judged on what the job order will hold after this write. */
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
