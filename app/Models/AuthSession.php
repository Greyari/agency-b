<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One sign-in of one user on one device. Points at the live Passport access token (which rotates on every
 * refresh); revoking the session revokes that token and its refresh token. See the migration for the why.
 */
class AuthSession extends BaseModel
{
    protected $fillable = [
        'user_id', 'access_token_id', 'ip_address', 'user_agent', 'browser', 'platform', 'location',
        'last_active_at', 'revoked_at', 'revoked_reason',
    ];

    protected function casts(): array
    {
        return ['last_active_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param  Builder<AuthSession>  $query */
    public function scopeActive($query): void
    {
        $query->whereNull('revoked_at');
    }

    /**
     * What the API shows. The raw user agent and the token id stay server-side: the browser/platform already
     * parsed out of the user agent are all a person needs, and the token id is a credential handle.
     *
     * @return array<string, mixed>
     */
    public function toListItem(?string $currentTokenId): array
    {
        return [
            'id' => $this->id,
            'browser' => $this->browser,
            'platform' => $this->platform,
            'ip_address' => $this->ip_address,
            'location' => $this->location,
            'created_at' => $this->created_at?->toIso8601String(),
            'last_active_at' => $this->last_active_at?->toIso8601String(),
            'current' => $currentTokenId !== null && $this->access_token_id === $currentTokenId,
        ];
    }
}
