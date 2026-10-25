<?php

namespace App\Support;

use Defuse\Crypto\Crypto;
use Illuminate\Contracts\Encryption\Encrypter;
use Laravel\Passport\Passport;
use Throwable;

/**
 * Reads the two identifiers a session needs out of Passport's token strings, without a database round trip and
 * without trusting anything: both come from tokens this same app just signed or encrypted.
 */
final class PassportTokens
{
    /** The `jti` claim of a signed access-token JWT = the id of its oauth_access_tokens row. */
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
     * A refresh token is an encrypted blob naming the access token it was issued with. Decrypting it tells us which
     * session a refresh belongs to, before the grant revokes that access token.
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
