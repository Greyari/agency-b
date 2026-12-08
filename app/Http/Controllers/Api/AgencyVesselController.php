<?php

namespace App\Http\Controllers\Api;

use App\Models\AgencyVessel;
use App\Models\JobOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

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

    /**
     * Aturan validasi payload kapal.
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
            'is_active' => ['boolean'],
        ];
    }

    /**
     * Memetakan flag `isActive` camelCase menjadi `is_active`.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return array<string, mixed> Atribut ternormalisasi
     */
    protected function payload(Request $request): array
    {
        return [
            'is_active' => $request->boolean('isActive', true),
        ];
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

        return $response;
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
