<?php

namespace App\Http\Middleware;

use App\Models\AuthSession;
use App\Support\GeoLocator;
use App\Support\UserAgentParser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ============================================================================
 * Class TouchSession
 * ============================================================================
 * Deskripsi: Middleware sinkronisasi tabel `auth_sessions` pada setiap request
 *            terautentikasi untuk mencatat aktivitas sesi dan menolak token yang
 *            sesinya sudah diakhiri.
 *
 * ALUR KERJA (SESSION TRACKING FLOW):
 * 1. Ambil ID access token Passport dari `$request->user()?->token()?->id`.
 * 2. Jika sesi belum tercatat (login sebelum fitur sesi ada), adopsi sesi dengan
 *    membuat baris baru lengkap dengan browser, platform, dan perkiraan lokasi GeoIP.
 * 3. Jika sesi berstatus `revoked_at !== null`, tolak request dengan HTTP 401
 *    (defence in depth selain pencabutan token).
 * 4. Perbarui kolom `last_active_at` maksimal sekali setiap 60 detik via query mentah
 *    untuk menghindari write storm pada halaman sibuk.
 * ============================================================================
 */
class TouchSession
{
    // ============================================================================
    // 1. KONSTANTA THROTTLE PENULISAN (CONSTANTS)
    // ============================================================================

    /** Interval minimal pembaruan kolom `last_active_at` dalam detik. */
    private const STAMP_EVERY_SECONDS = 60;

    // ============================================================================
    // 2. HANDLER MIDDLEWARE (REQUEST PIPELINE)
    // ============================================================================

    /**
     * Memperbarui jejak sesi aktif atau menolak sesi yang telah dicabut.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  Closure  $next  Handler pipeline berikutnya
     * @return Response Respons HTTP 401 atau hasil pipeline berikutnya
     */
    public function handle(Request $request, Closure $next): Response
    {
        $tokenId = $request->user()?->token()?->id;

        if (is_string($tokenId) && $tokenId !== '') {
            $this->touch($request, $tokenId);
        }

        return $next($request);
    }

    // ============================================================================
    // 3. HELPER SINKRONISASI SESI (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Mengadopsi, memvalidasi status cabut, dan menandai waktu aktif terakhir sesi.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  string  $tokenId  ID token Passport aktif
     */
    private function touch(Request $request, string $tokenId): void
    {
        // [Tahap 1] Cari baris sesi berdasarkan access_token_id
        $session = AuthSession::where('access_token_id', $tokenId)->first();

        // [Tahap 2] Adopsi sesi lama yang belum memiliki baris di auth_sessions
        if ($session === null) {
            $agent = (string) $request->userAgent();
            $device = UserAgentParser::parse($agent);

            AuthSession::create([
                'user_id' => $request->user()->id,
                'access_token_id' => $tokenId,
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr($agent, 0, 500),
                'browser' => $device['browser'],
                'platform' => $device['platform'],
                'location' => GeoLocator::locate($request->ip()),
                'last_active_at' => now(),
            ]);

            return;
        }

        // [Tahap 3] Tolak token apabila sesinya sudah ditandai revoked
        if ($session->revoked_at !== null) {
            abort(401, 'This session has ended.');
        }

        // [Tahap 4] Catat aktivitas terakhir paling cepat sekali per 60 detik
        if ($session->last_active_at === null || $session->last_active_at->diffInSeconds(now(), false) >= self::STAMP_EVERY_SECONDS) {
            // Raw update: no model events, no updated_at churn beyond the one column we mean to move.
            AuthSession::whereKey($session->id)->update(['last_active_at' => now()]);
        }
    }
}
