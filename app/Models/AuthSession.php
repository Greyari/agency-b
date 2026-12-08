<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ============================================================================
 * Class AuthSession
 * ============================================================================
 * Deskripsi: Model satu sesi login per pengguna per perangkat. Menunjuk ke access
 *            token Passport aktif (yang berotasi setiap refresh); mengakhiri sesi
 *            otomatis mencabut access token dan refresh token terkait.
 *
 * ALUR KERJA (SESSION LIFECYCLE):
 * 1. Dibuat saat login atau diadopsi oleh `TouchSession` untuk sesi pra-fitur.
 * 2. Scope `active()` menyaring sesi yang belum memiliki `revoked_at`.
 * 3. `toListItem()` menyembunyikan `user_agent` mentah dan `access_token_id`
 *    karena `access_token_id` adalah handle kredensial.
 * ============================================================================
 */
class AuthSession extends BaseModel
{
    // ============================================================================
    // 1. KONFIGURASI ATRIBUT & CASTING (ATTRIBUTES & CASTS)
    // ============================================================================

    /** @var list<string> */
    protected $fillable = [
        'user_id', 'access_token_id', 'ip_address', 'user_agent', 'browser', 'platform', 'location',
        'last_active_at', 'revoked_at', 'revoked_reason',
    ];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['last_active_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    // ============================================================================
    // 2. RELASI & SCOPE QUERY (RELATIONSHIPS & SCOPES)
    // ============================================================================

    /**
     * Pemilik sesi login ini.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Menyaring hanya sesi yang masih aktif (`revoked_at IS NULL`).
     *
     * @param  Builder<AuthSession>  $query  Query builder sesi
     */
    public function scopeActive($query): void
    {
        $query->whereNull('revoked_at');
    }

    // ============================================================================
    // 3. SERIALISASI API (SERIALIZATION)
    // ============================================================================

    /**
     * Mengembalikan representasi aman sesi untuk daftar sesi di API.
     * The raw user agent and the token id stay server-side: the browser/platform already
     * parsed out of the user agent are all a person needs, and the token id is a credential handle.
     *
     * @param  string|null  $currentTokenId  ID token Passport pemanggil saat ini
     * @return array<string, mixed> Data sesi terstruktur untuk UI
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
