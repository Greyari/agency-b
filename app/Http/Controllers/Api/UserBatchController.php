<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\UserAdmin;
use App\Services\UserBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * Class UserBatchController
 * ============================================================================
 * Deskripsi: Controller aksi massal akun pengguna (`POST /users/batch`) baik
 *            untuk ID terpilih eksplisit (`ids`) maupun seleksi semua baris
 *            yang cocok dengan filter (`selection.all`), termasuk mode `dry_run`.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. Validasi aksi (`activate`, `deactivate`, `set_role`, `reset_password`),
 *    cakupan target (`ids` atau `selection`), `role` bila `set_role`, dan `dry_run`.
 * 2. Resolusi daftar ID (langsung atau lewat query filter dengan batas `MAX_ROWS`).
 * 3. Delegasikan eksekusi atomik ke `UserBatch::run()`.
 * ============================================================================
 */
class UserBatchController extends Controller
{
    // ============================================================================
    // 1. ENDPOINT AKSI MASSAL PENGGUNA (HTTP HANDLER)
    // ============================================================================

    /**
     * Menjalankan aksi massal (atau pratinjau `dry_run`) pada sekumpulan akun operator.
     *
     * @param  Request  $request  Payload `{ action, ids | selection, role?, dry_run? }`
     * @param  UserBatch  $batch  Layanan eksekutor aksi massal
     * @param  UserAdmin  $admin  Layanan query filter daftar pengguna
     * @return JsonResponse Ringkasan (`summary`) dan hasil per akun (`results`)
     */
    public function store(Request $request, UserBatch $batch, UserAdmin $admin): JsonResponse
    {
        // [Tahap 1] Validasi parameter aksi, seleksi target, dan opsi dry_run
        $data = $request->validate([
            'action' => ['required', Rule::in(UserBatch::ACTIONS)],
            'ids' => ['required_without:selection', 'array', 'min:1', 'max:'.UserAdmin::MAX_ROWS],
            'ids.*' => ['integer'],
            'selection' => ['required_without:ids', 'array'],
            'selection.all' => ['required_with:selection', 'boolean'],
            ...UserAdmin::filterRules('selection.filters.'),
            'role' => ['required_if:action,set_role', 'nullable', Rule::in(User::ROLES)],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        // [Tahap 2] Ambil daftar ID unik dari seleksi eksplisit atau query filter
        $ids = isset($data['ids']) ? array_map('intval', $data['ids']) : $this->idsFromSelection($request, $admin);

        // [Tahap 3] Jalankan aksi batch (atau preview) melalui UserBatch
        return response()->json($batch->run($request->user(), $data['action'], array_values(array_unique($ids)), $data['role'] ?? null, $request->boolean('dry_run')));
    }

    // ============================================================================
    // 2. HELPER RESOLUSI SELEKSI FILTER (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Mengambil daftar ID akun dari filter seleksi dan menolak jika melebihi `UserAdmin::MAX_ROWS`.
     *
     * @param  Request  $request  Payload berisi `selection.filters`
     * @param  UserAdmin  $admin  Layanan query pengguna
     * @return list<int> Daftar ID integer pengguna
     *
     * @throws ValidationException Jika hasil filter melebihi `UserAdmin::MAX_ROWS`
     */
    private function idsFromSelection(Request $request, UserAdmin $admin): array
    {
        $filters = array_filter((array) $request->input('selection.filters', []), fn ($v) => filled($v));
        $ids = $admin->query($filters)->limit(UserAdmin::MAX_ROWS + 1)->pluck('id')->all();

        if (count($ids) > UserAdmin::MAX_ROWS) {
            throw ValidationException::withMessages(['selection' => ['More than '.UserAdmin::MAX_ROWS.' accounts match. Narrow the filters and try again.']]);
        }

        return array_map('intval', $ids);
    }
}
