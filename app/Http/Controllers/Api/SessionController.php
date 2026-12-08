<?php

namespace App\Http\Controllers\Api;

use App\Concerns\RevokesUserTokens;
use App\Http\Controllers\Controller;
use App\Models\AuthSession;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

/**
 * ============================================================================
 * Class SessionController
 * ============================================================================
 * Deskripsi: Controller manajemen sesi login aktif. Mengelola sesi pribadi pada
 *            `/auth/sessions` serta pandangan administrator terhadap sesi pengguna
 *            lain pada `/users/{user}/sessions` (`users.manage`), dengan setiap
 *            pencabutan sesi dicatat ke audit log.
 *
 * ALUR KERJA (SESSION MANAGEMENT FLOW):
 * 1. Sesi Pribadi : `index()`, `destroy()`, dan `revokeOthers()` (Audit::AUTH).
 * 2. Sesi Admin   : `userIndex()`, `userDestroy()`, dan `userDestroyAll()` (Audit::ADMIN).
 * ============================================================================
 */
class SessionController extends Controller
{
    use RevokesUserTokens;

    // ============================================================================
    // 1. MANAJEMEN SESI PRIBADI (SELF-SERVICE SESSIONS)
    // ============================================================================

    /**
     * Menampilkan daftar seluruh sesi aktif milik pengguna yang sedang login.
     *
     * @param  Request  $request  Payload HTTP terautentikasi
     * @return JsonResponse Daftar sesi dengan penanda `current`
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->listFor($request->user(), $request->user()->token()?->id)]);
    }

    /**
     * Mengakhiri satu sesi aktif milik sendiri dan mencabut token Passport terkait.
     *
     * @param  Request  $request  Payload HTTP terautentikasi
     * @param  string  $session  UUID baris `AuthSession`
     * @return Response 204 No Content
     */
    public function destroy(Request $request, string $session): Response
    {
        $row = $request->user()->authSessions()->active()->whereKey($session)->firstOrFail();

        $this->revokeSession($row, 'user');
        Audit::record(Audit::AUTH, 'session.revoked', 'Ended one of own sessions', $request->user(), ['session' => $this->describe($row)], $request->user());

        return response()->noContent();
    }

    /**
     * Mengakhiri seluruh sesi perangkat lain milik sendiri selain sesi saat ini.
     *
     * @param  Request  $request  Payload HTTP terautentikasi
     * @return JsonResponse Jumlah sesi yang dicabut (`{ revoked }`)
     */
    public function revokeOthers(Request $request): JsonResponse
    {
        $user = $request->user();
        $count = $this->revokeTokens($user, (string) $user->token()->id, 'user');

        Audit::record(Audit::AUTH, 'sessions.revoked_others', 'Signed out of all other devices', $user, ['count' => $count], $user);

        return response()->json(['revoked' => $count]);
    }

    // ============================================================================
    // 2. PANDANGAN ADMINISTRATOR ATAS SESI PENGGUNA LAIN (ADMIN SESSIONS)
    // ============================================================================

    /**
     * Menampilkan daftar sesi aktif milik pengguna tertentu (khusus administrator).
     *
     * @param  Request  $request  Payload HTTP terautentikasi
     * @param  User  $user  Akun pengguna target
     * @return JsonResponse Daftar sesi aktif pengguna target
     */
    public function userIndex(Request $request, User $user): JsonResponse
    {
        return response()->json(['data' => $this->listFor($user, $request->user()->token()?->id)]);
    }

    /**
     * Mengakhiri satu sesi aktif milik pengguna tertentu atas nama administrator.
     *
     * @param  Request  $request  Payload HTTP terautentikasi
     * @param  User  $user  Akun pengguna target
     * @param  string  $session  UUID baris `AuthSession`
     * @return Response 204 No Content
     */
    public function userDestroy(Request $request, User $user, string $session): Response
    {
        $row = $user->authSessions()->active()->whereKey($session)->firstOrFail();

        $this->revokeSession($row, 'admin');
        Audit::record(Audit::ADMIN, 'session.revoked', "Ended a session of {$user->email}", $user, ['session' => $this->describe($row)], $request->user());

        return response()->noContent();
    }

    /**
     * Mengakhiri seluruh sesi aktif milik pengguna tertentu atas nama administrator.
     *
     * @param  Request  $request  Payload HTTP terautentikasi
     * @param  User  $user  Akun pengguna target
     * @return JsonResponse Jumlah sesi yang dicabut (`{ revoked }`)
     */
    public function userDestroyAll(Request $request, User $user): JsonResponse
    {
        $count = $this->revokeTokens($user, null, 'admin');

        Audit::record(Audit::ADMIN, 'sessions.revoked_all', "Ended all sessions of {$user->email}", $user, ['count' => $count], $request->user());

        return response()->json(['revoked' => $count]);
    }

    // ============================================================================
    // 3. HELPER PENYUSUNAN DAFTAR, PENCABUTAN & AUDIT (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Mengambil daftar sesi aktif pengguna dengan sesi saat ini ditempatkan paling atas.
     *
     * @param  User  $user  Akun pemilik sesi
     * @param  string|null  $currentTokenId  ID access token saat ini
     * @return list<array<string, mixed>> Daftar sesi terformat aman
     */
    private function listFor(User $user, ?string $currentTokenId): array
    {
        return $user->authSessions()->active()
            ->orderByRaw('CASE WHEN access_token_id = ? THEN 0 ELSE 1 END', [$currentTokenId ?? ''])
            ->orderByDesc('last_active_at')
            ->get()
            ->map(fn (AuthSession $s) => $s->toListItem($currentTokenId))
            ->all();
    }

    /**
     * Mencabut access & refresh token Passport serta menutup baris sesi.
     *
     * @param  AuthSession  $session  Baris sesi target
     * @param  string  $reason  Alasan penutupan (`user` | `admin`)
     */
    private function revokeSession(AuthSession $session, string $reason): void
    {
        if ($session->access_token_id !== null) {
            Token::whereKey($session->access_token_id)->update(['revoked' => true]);
            RefreshToken::where('access_token_id', $session->access_token_id)->update(['revoked' => true]);
        }

        $session->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
    }

    /**
     * Mengambil metadata sesi tanpa token ID maupun User-Agent mentah untuk log audit.
     *
     * @param  AuthSession  $session  Baris sesi target
     * @return array<string, mixed> Ringkasan metadata sesi
     */
    private function describe(AuthSession $session): array
    {
        return $session->only(['id', 'browser', 'platform', 'ip_address', 'location']);
    }
}
