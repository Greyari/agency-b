<?php

namespace App\Concerns;

use App\Models\User;
use Laravel\Passport\RefreshToken;

/**
 * Revoke a user's Passport access + refresh tokens. Used on password change
 * (keeping the current session) and on deactivation (revoking everything).
 */
trait RevokesUserTokens
{
    protected function revokeTokens(User $user, ?string $exceptTokenId = null): void
    {
        $tokenIds = $user->tokens()
            ->where('revoked', false)
            ->when($exceptTokenId, fn ($q) => $q->where('id', '!=', $exceptTokenId))
            ->pluck('id');

        if ($tokenIds->isEmpty()) {
            return;
        }

        $user->tokens()->whereIn('id', $tokenIds)->update(['revoked' => true]);
        RefreshToken::whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
    }
}
