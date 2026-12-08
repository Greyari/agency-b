<?php

namespace App\Concerns;

use App\Services\PermissionRegistry;
use Illuminate\Http\Request;

/**
 * ============================================================================
 * Trait ChecksCostVisibility
 * ============================================================================
 * Deskripsi: Trait helper controller untuk memverifikasi kapabilitas `costs.view`
 *            sebelum menyertakan data sensitif (biaya, fee, margin, dan profit)
 *            di dalam payload JSON respons API.
 *
 * ALUR KERJA (AUTHORIZATION FLOW):
 * 1. Membaca role pengguna dari `$request->user()?->role`.
 * 2. Mengevaluasi kapabilitas `'costs.view'` melalui `PermissionRegistry`.
 * 3. Mengembalikan boolean agar field biaya dihilangkan dari JSON bagi role non-berhak.
 * ============================================================================
 */
trait ChecksCostVisibility
{
    /**
     * Memeriksa apakah pengguna pada request ini berhak melihat data biaya/margin.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return bool True jika pengguna memegang kapabilitas `costs.view`
     */
    protected function canSeeCosts(Request $request): bool
    {
        return app(PermissionRegistry::class)->allows($request->user()?->role, 'costs.view');
    }
}
