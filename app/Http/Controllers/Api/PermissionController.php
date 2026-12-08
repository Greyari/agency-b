<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PermissionRegistry;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ============================================================================
 * Class PermissionController
 * ============================================================================
 * Deskripsi: Controller pengelola matrix role × kapabilitas (`roles.manage`).
 *            Menampilkan definisi matrix saat ini dan mencatat audit trail
 *            secara rinci (role ditambahkan/dicabut) setiap kali matrix diubah.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `index()`  : Mengembalikan daftar role dan kapabilitas aktif via `PermissionRegistry::describe()`.
 * 2. `update()` : Memvalidasi payload `permissions`, memperbarui matrix via registry,
 *                 dan mencatat event `permissions.updated` ke `Audit::ADMIN` jika ada perubahan.
 * ============================================================================
 */
class PermissionController extends Controller
{
    // ============================================================================
    // 1. ENDPOINT MATRIX IZIN (HTTP HANDLERS)
    // ============================================================================

    /**
     * Menampilkan definisi role dan matrix kapabilitas aktif.
     *
     * @param  PermissionRegistry  $permissions  Registry kapabilitas aplikasi
     * @return JsonResponse Respons JSON matrix izin
     */
    public function index(PermissionRegistry $permissions): JsonResponse
    {
        return response()->json($permissions->describe());
    }

    /**
     * Memperbarui matrix kapabilitas per role dan mencatat diff perubahan ke log admin.
     *
     * @param  Request  $request  Payload `{ permissions: { ... } }`
     * @param  PermissionRegistry  $permissions  Registry kapabilitas aplikasi
     * @return JsonResponse Respons JSON matrix terbaru
     */
    public function update(Request $request, PermissionRegistry $permissions): JsonResponse
    {
        // [Tahap 1] Validasi struktur array permissions
        $request->validate(['permissions' => ['required', 'array']]);

        // [Tahap 2] Terapkan perubahan matrix (validasi guard rail dilakukan di registry)
        $changes = $permissions->update($request->input('permissions'), $request->user()->email);

        // [Tahap 3] Catat audit trail hanya jika terdapat perubahan nyata
        if ($changes !== []) {
            Audit::record(Audit::ADMIN, 'permissions.updated', 'Changed the role permission matrix', null, ['changes' => $changes], $request->user());
        }

        return response()->json($permissions->describe());
    }
}
