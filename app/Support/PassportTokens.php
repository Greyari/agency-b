<?php

namespace App\Support;

use Defuse\Crypto\Crypto;
use Illuminate\Contracts\Encryption\Encrypter;
use Laravel\Passport\Passport;
use Throwable;

/**
 * ============================================================================
 * Class PassportTokens
 * ============================================================================
 * Deskripsi: Utilitas ekstraksi identifier token Passport tanpa query database
 *            tambahan untuk pelacakan sesi (`AuthSession`) saat login dan refresh.
 *
 * ALUR KERJA (TOKEN EXTRACTION FLOW):
 * 1. `accessTokenId()`              : Membaca klaim `jti` dari JWT access token.
 * 2. `accessTokenIdOfRefreshToken()`: Mendekripsi blob refresh token Passport
 *    menggunakan kunci enkripsi Passport untuk memperoleh `access_token_id` lama.
 * ============================================================================
 */
final class PassportTokens
{
    /**
     * Mengambil klaim `jti` (ID baris `oauth_access_tokens`) dari JWT access token.
     *
     * @param  string  $jwt  String JWT access token
     * @return string|null ID token atau `null` jika format JWT tidak valid
     */
    public static function accessTokenId(string $jwt): ?string
    {
        $parts = explode('.', $jwt);

        if (count($parts) !== 3) {
            return null;
        }

        $payload = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);

        return is_array($payload) && isset($payload['jti']) ? (string) $payload['jti'] : null;
    }

    /**
     * Mendekripsi refresh token Passport untuk mengetahui `access_token_id` asal
     * sebelum proses refresh mencabut token akses sebelumnya.
     *
     * @param  string  $refreshToken  String refresh token terenkripsi
     * @return string|null ID access token asal atau `null` bila gagal didekripsi
     */
    public static function accessTokenIdOfRefreshToken(string $refreshToken): ?string
    {
        try {
            $key = Passport::tokenEncryptionKey(app(Encrypter::class));
            $payload = json_decode(Crypto::decryptWithPassword($refreshToken, $key), true);
        } catch (Throwable) {
            return null;
        }

        return is_array($payload) && isset($payload['access_token_id']) ? (string) $payload['access_token_id'] : null;
    }
}
