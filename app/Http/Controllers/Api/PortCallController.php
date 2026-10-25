<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ParsesLookupParams;
use App\Http\Controllers\Controller;
use App\Models\AgencyVessel;
use App\Models\FollowUp;
use App\Models\PortCall;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The port-call board: enquiry → ongoing → departed (or lost). Vessels are
 * find-or-created locally by name at entry; clients are local (self-contained).
 */
class PortCallController extends Controller
{
    use ParsesLookupParams;

    /**
     * `status` takes one status or a comma list (`ongoing,departed`). `compact=1` skips the follow-up and
     * invoice relations the board needs, which a dropdown does not. `ids` returns exactly those calls,
     * whatever their status, so a dropdown can label a saved value that is not on its current page.
     */
    public function index(Request $request): JsonResponse
    {
        $compact = $request->boolean('compact');

        $query = PortCall::query()->with($compact ? ['vessel:id,name,flag,grt'] : [
            'vessel:id,name,flag,grt',
            'followUps',
            // lines_count lets the board tell an untouched master draft from real work.
            'invoices' => fn ($q) => $q
                ->select(['id', 'port_call_id', 'invoice_number', 'type', 'currency', 'status', 'total'])
                ->withCount('lines'),
        ]);

        if (($ids = $this->idList($request)) !== null) {
            $query->whereIn('id', $ids);
        } elseif ($status = $request->input('status')) {
            $query->whereIn('status', array_map('trim', explode(',', (string) $status)));
        }

        if ($search = $request->input('search')) {
            $query->where(fn ($q) => $q
                ->whereLike('vessel_name', "%{$search}%")
                ->orWhereLike('owner_name', "%{$search}%")
                ->orWhereLike('superintendent', "%{$search}%"));
        }

        // `id` as a tiebreaker: calls often share an ETA, and a page boundary must not repeat or skip a row.
        return response()->json(
            $query->orderByRaw('eta DESC NULLS LAST')->orderBy('id')
                ->paginate($this->perPage($request, 25, $compact ? 100 : 200))
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request);

        $vessel = $this->findOrCreateVessel(
            trim($data['vessel_name']),
            $request->input('flag') ?: null,
            $request->input('grt') ?: null,
        );

        // One transaction so a call never exists without the draft PR requests land on.
        $call = DB::transaction(function () use ($data, $vessel, $request) {
            $call = PortCall::create([...$data, 'agency_vessel_id' => $vessel->id]);
            $call->created_by = $request->user()?->name;
            $call->save();

            $call->openDraft($request->user()?->name);

            return $call;
        });

        return response()->json(['data' => $call->load('vessel:id,name,flag,grt')], 201);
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

    public function update(Request $request, PortCall $portCall): JsonResponse
    {
        $data = $this->validatePayload($request, forUpdate: true);
        unset($data['vessel_name']); // vessel is fixed once created; rename via vessels page

        $portCall->updated_by = $request->user()?->name;
        $portCall->update($data);

        return response()->json(['data' => $portCall->fresh(['vessel:id,name,flag,grt', 'followUps'])]);
    }

    /**
     * POST /api/v1/port-calls/{portCall}/status — { status } lifecycle move.
     */
    public function setStatus(Request $request, PortCall $portCall): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(PortCall::STATUSES)]]);

        $portCall->updated_by = $request->user()?->name;
        $portCall->update(['status' => $data['status']]);

        return response()->json(['data' => $portCall->fresh()]);
    }

    /**
     * POST /api/v1/port-calls/{portCall}/follow-ups — { date, note }.
     */
    public function addFollowUp(Request $request, PortCall $portCall): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'note' => ['required', 'string'],
        ]);

        $followUp = new FollowUp([
            'port_call_id' => $portCall->id,
            'follow_up_date' => $data['date'],
            'note' => $data['note'],
        ]);
        $followUp->created_by = $request->user()?->name;
        $followUp->save();

        return response()->json(['data' => $portCall->fresh('followUps')], 201);
    }

    /**
     * DELETE (Admin) — soft delete. Only a call whose invoices are all empty drafts (the
     * untouched master draft) may go, and those drafts go with it; anything already
     * invoiced, or sent or paid, keeps the call.
     */
    public function destroy(PortCall $portCall): Response|JsonResponse
    {
        $invoiced = $portCall->invoices()
            ->where(fn ($q) => $q->where('status', '!=', 'draft')->orWhereHas('lines'))
            ->exists();

        if ($invoiced) {
            return response()->json([
                'message' => 'This port call has invoices with lines, or sent or paid invoices; it cannot be deleted.',
            ], 422);
        }

        DB::transaction(function () use ($portCall) {
            $portCall->invoices()->get()->each->delete();
            $portCall->delete();
        });

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, bool $forUpdate = false): array
    {
        $blank = fn ($v) => ($v === '' ? null : $v);

        $merge = [
            'vessel_name' => $request->input('vesselName'),
            'owner_id' => $blank($request->input('ownerId')),
            'owner_name' => $blank($request->input('ownerName')),
            'eta' => $blank($request->input('eta')),
            'etd' => $blank($request->input('etd')),
            'location' => $blank($request->input('location')),
            'superintendent' => $blank($request->input('superintendent')),
            'pic_internal' => $blank($request->input('picInternal')),
            'notes' => $blank($request->input('notes')),
        ];

        $rules = [
            'vessel_name' => ['required', 'string', 'max:255'],
            'owner_id' => ['nullable', 'uuid', 'exists:clients,id'],
            'owner_name' => ['nullable', 'string', 'max:255'],
            'eta' => ['nullable', 'date'],
            'etd' => array_filter([
                'nullable', 'date',
                // Departure may not precede arrival (only when both are set).
                $request->filled('eta') ? 'after_or_equal:eta' : null,
            ]),
            'location' => ['nullable', 'string', 'max:255'],
            'superintendent' => ['nullable', 'string', 'max:255'],
            'pic_internal' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
        ];

        // Status is set at creation and thereafter only via setStatus() — never
        // touched by a header PUT, so a minimal update can't reset the board
        // column (regression: header-only PUT used to reset it to 'enquiry').
        if (! $forUpdate) {
            $merge['status'] = $request->input('status', 'enquiry');
            $rules['status'] = [Rule::in(PortCall::STATUSES)];
        }

        $request->merge($merge);

        return $request->validate($rules);
    }
}
