<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ============================================================================
 * Class EnsurePasswordChanged
 * ============================================================================
 * Deskripsi: Middleware penegak penggantian password sementara (temporary password).
 *            A temporary password (batch reset, import) is good for exactly one thing:
 *            choosing a real one. Until then every API call except `/auth/*` answers
 *            403 `password_change_required`, which the SPA turns into a forced change dialog.
 *            Enforced here and not only in the UI: a temporary password must not open
 *            the data to anyone calling the API directly.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. Periksa flag `must_change_password` pada pengguna terautentikasi.
 * 2. Jika masih `true`, hentikan request dengan respons JSON 403 (`password_change_required`).
 * 3. Jika sudah mengganti password, teruskan request ke middleware/controller berikutnya.
 * ============================================================================
 */
class EnsurePasswordChanged
{
    /**
     * Memblokir akses endpoint operasional jika pengguna masih memakai password sementara.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  Closure  $next  Handler pipeline berikutnya
     * @return Response Respons JSON 403 atau hasil pipeline berikutnya
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            return response()->json([
                'message' => 'You must choose a new password before continuing.',
                'code' => 'password_change_required',
            ], 403);
        }

        return $next($request);
    }
}
