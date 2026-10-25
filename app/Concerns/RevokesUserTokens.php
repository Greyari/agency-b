<?php

namespace App\Concerns;

use App\Models\AuthSession;
use App\Models\User;
use Laravel\Passport\RefreshToken;

/**
 * Revoke a user's Passport access + refresh tokens and close the matching sessions. Used on password change
 * (keeping the current session), on deactivation, on a role change and when an administrator ends sessions.
 */
trait RevokesUserTokens
{
    /**
     * @param  string  $reason  recorded on the closed sessions: logout | user | admin | password_changed | deactivated | role_changed
     * @return int number of sessions ended
     */
    protected function revokeTokens(User $user, ?string $exceptTokenId = null, string $reason = 'user'): int
    {
        $tokenIds = $user->tokens()
            ->where('revoked', false)
            ->when($exceptTokenId, fn ($q) => $q->where('id', '!=', $exceptTokenId))
            ->pluck('id');

        if ($tokenIds->isEmpty()) {
            return 0;
        }

        $user->tokens()->whereIn('id', $tokenIds)->update(['revoked' => true]);
        RefreshToken::whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);

        return AuthSession::where('user_id', $user->id)
            ->whereIn('access_token_id', $tokenIds)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
    }
}
