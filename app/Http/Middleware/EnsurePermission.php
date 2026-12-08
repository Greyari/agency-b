<?php

namespace App\Http\Middleware;

use App\Services\PermissionRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ============================================================================
 * Class EnsurePermission
 * ============================================================================
 * Deskripsi: Route guard middleware `can_do:<capability>` untuk otorisasi berbasis
 *            kapabilitas. Pemetaan role → kapabilitas berasal dari `config/permissions.php`
 *            ditambah matrix tersimpan oleh administrator (lihat `PermissionRegistry`).
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. Ambil pengguna terautentikasi dari `$request->user()`.
 * 2. Verifikasi apakah role pengguna memiliki `$capability` via `PermissionRegistry`.
 * 3. Jika belum login atau tidak berhak, hentikan dengan HTTP 403; jika berhak, lanjutkan.
 * ============================================================================
 */
class EnsurePermission
{
    /**
     * Inisialisasi middleware dengan registry kapabilitas aplikasi.
     *
     * @param  PermissionRegistry  $permissions  Layanan evaluator matrix izin role
     */
    public function __construct(private readonly PermissionRegistry $permissions) {}

    /**
     * Memeriksa hak akses pengguna terhadap kapabilitas yang diminta rute.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  Closure  $next  Handler pipeline berikutnya
     * @param  string  $capability  Kunci kapabilitas (contoh: `invoices.manage`)
     * @return Response Respons HTTP 403 atau hasil pipeline berikutnya
     */
    public function handle(Request $request, Closure $next, string $capability): Response
    {
        $user = $request->user();

        if ($user === null || ! $this->permissions->allows($user->role, $capability)) {
            abort(403, 'You do not have permission to perform this action.');
        }

        return $next($request);
    }
}
