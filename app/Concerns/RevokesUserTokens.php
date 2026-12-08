<?php

namespace App\Concerns;

use App\Models\AuthSession;
use App\Models\User;
use Laravel\Passport\RefreshToken;

/**
 * ============================================================================
 * Trait RevokesUserTokens
 * ============================================================================
 * Deskripsi: Trait bersama untuk mencabut access token & refresh token Passport
 *            sekaligus menutup baris sesi terkait pada `auth_sessions`.
 *
 * ALUR KERJA (TOKEN REVOCATION FLOW):
 * 1. Kumpulkan ID token aktif milik `$user` (kecuali `$exceptTokenId` bila ada).
 * 2. Tandai access token dan refresh token terkait sebagai `revoked = true`.
 * 3. Tutup baris `AuthSession` yang masih terbuka dengan `revoked_at` dan `$reason`.
 * ============================================================================
 */
trait RevokesUserTokens
{
    /**
     * Mencabut token aktif pengguna dan menutup sesi terkait di `auth_sessions`.
     *
     * @param  User  $user  Akun pengguna target
     * @param  string|null  $exceptTokenId  ID token yang tetap dipertahankan (mis. sesi saat ini)
     * @param  string  $reason  Alasan penutupan: logout | user | admin | password_changed | deactivated | role_changed
     * @return int Jumlah baris sesi yang ditutup
     */
    protected function revokeTokens(User $user, ?string $exceptTokenId = null, string $reason = 'user'): int
    {
        // [Tahap 1] Kumpulkan seluruh access token aktif kecuali sesi yang dikecualikan
        $tokenIds = $user->tokens()
            ->where('revoked', false)
            ->when($exceptTokenId, fn ($q) => $q->where('id', '!=', $exceptTokenId))
            ->pluck('id');

        if ($tokenIds->isEmpty()) {
            return 0;
        }

        // [Tahap 2] Cabut access token dan refresh token pada tabel OAuth Passport
        $user->tokens()->whereIn('id', $tokenIds)->update(['revoked' => true]);
        RefreshToken::whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);

        // [Tahap 3] Tandai sesi di auth_sessions sebagai berakhir beserta alasannya
        return AuthSession::where('user_id', $user->id)
            ->whereIn('access_token_id', $tokenIds)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
    }
}
