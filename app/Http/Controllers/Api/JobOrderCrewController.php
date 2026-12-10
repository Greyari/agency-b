<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobOrder;
use App\Models\JobOrderCrew;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * ============================================================================
 * Class JobOrderCrewController
 * ============================================================================
 * Deskripsi: Controller CRUD untuk daftar kru kapal (`JobOrderCrew`) pada satu
 *            kunjungan kapal. Mendukung penambahan satu kru maupun batch array
 *            agar tim Ops/PR dapat mencatat seluruh manifest kru sekaligus.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `index()`   : Mengembalikan seluruh kru milik job order berurut `sort_order`.
 * 2. `store()`   : Menambahkan satu kru (`name`) atau daftar massal (`crew: [...]`).
 * 3. `update()`  : Memperbarui atribut kru secara parsial.
 * 4. `destroy()` : Menghapus entri kru dari roster.
 * ============================================================================
 */
class JobOrderCrewController extends Controller
{
    /**
     * Menampilkan seluruh kru pada job order (`GET /job-orders/{jobOrder}/crew`).
     */
    public function index(JobOrder $jobOrder): JsonResponse
    {
        return response()->json([
            'data' => $jobOrder->crew()->get(),
        ]);
    }

    /**
     * Menambahkan satu kru atau beberapa kru sekaligus ke roster job order (`POST /job-orders/{jobOrder}/crew`).
     */
    public function store(Request $request, JobOrder $jobOrder): JsonResponse
    {
        $isBatch = $request->has('crew') && is_array($request->input('crew'));

        if ($isBatch) {
            $data = $request->validate([
                'crew' => ['required', 'array', 'min:1', 'max:200'],
                'crew.*.name' => ['required', 'string', 'max:150'],
                'crew.*.roleType' => ['nullable', Rule::in(JobOrderCrew::ROLE_TYPES)],
                'crew.*.nationality' => ['nullable', 'string', 'max:80'],
                'crew.*.passportNo' => ['nullable', 'string', 'max:80'],
                'crew.*.notes' => ['nullable', 'string', 'max:1000'],
            ]);

            $created = DB::transaction(function () use ($jobOrder, $data) {
                $sort = ((int) ($jobOrder->crew()->max('sort_order') ?? -1)) + 1;
                $rows = [];

                foreach ($data['crew'] as $entry) {
                    $rows[] = JobOrderCrew::create([
                        'job_order_id' => $jobOrder->id,
                        'name' => trim($entry['name']),
                        'role_type' => $entry['roleType'] ?? 'on_signer',
                        'nationality' => filled($entry['nationality'] ?? null) ? trim((string) $entry['nationality']) : null,
                        'passport_no' => filled($entry['passportNo'] ?? null) ? trim((string) $entry['passportNo']) : null,
                        'notes' => filled($entry['notes'] ?? null) ? trim((string) $entry['notes']) : null,
                        'sort_order' => $sort++,
                    ]);
                }

                return $rows;
            });

            return response()->json(['data' => $created], 201);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'roleType' => ['nullable', Rule::in(JobOrderCrew::ROLE_TYPES)],
            'nationality' => ['nullable', 'string', 'max:80'],
            'passportNo' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $crew = DB::transaction(function () use ($jobOrder, $data) {
            $sort = ((int) ($jobOrder->crew()->max('sort_order') ?? -1)) + 1;

            return JobOrderCrew::create([
                'job_order_id' => $jobOrder->id,
                'name' => trim($data['name']),
                'role_type' => $data['roleType'] ?? 'on_signer',
                'nationality' => filled($data['nationality'] ?? null) ? trim((string) $data['nationality']) : null,
                'passport_no' => filled($data['passportNo'] ?? null) ? trim((string) $data['passportNo']) : null,
                'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                'sort_order' => $sort,
            ]);
        });

        return response()->json(['data' => $crew], 201);
    }

    /**
     * Memperbarui entri kru secara parsial (`PUT /job-order-crew/{crew}`).
     */
    public function update(Request $request, JobOrderCrew $crew): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'roleType' => ['sometimes', 'required', Rule::in(JobOrderCrew::ROLE_TYPES)],
            'nationality' => ['sometimes', 'nullable', 'string', 'max:80'],
            'passportNo' => ['sometimes', 'nullable', 'string', 'max:80'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'sortOrder' => ['sometimes', 'integer', 'min:0'],
        ]);

        $updates = [];

        foreach ([
            'name' => 'name',
            'roleType' => 'role_type',
            'nationality' => 'nationality',
            'passportNo' => 'passport_no',
            'notes' => 'notes',
            'sortOrder' => 'sort_order',
        ] as $key => $column) {
            if (array_key_exists($key, $data)) {
                $val = $data[$key];
                $updates[$column] = is_string($val) ? (trim($val) === '' ? null : trim($val)) : $val;
            }
        }

        if ($updates !== []) {
            $crew->update($updates);
        }

        return response()->json(['data' => $crew->fresh()]);
    }

    /**
     * Menghapus entri kru dari roster (`DELETE /job-order-crew/{crew}`).
     */
    public function destroy(JobOrderCrew $crew): Response
    {
        $crew->delete();

        return response()->noContent();
    }
}
