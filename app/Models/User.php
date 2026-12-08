<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\HasApiTokens;

/**
 * ============================================================================
 * Class User
 * ============================================================================
 * Deskripsi: Model Eloquent untuk akun operator Agency menggunakan model peran
 *            `Admin`, `Ops`, `Finance`, dan `PR`. Setiap role dapat membaca seluruh
 *            data operasional; akses tulis dijaga oleh middleware kapabilitas di `routes/api.php`.
 *
 * FITUR ARSITEKTUR:
 * 1. `HasApiTokens` (Laravel Passport) : Penerbitan & validasi OAuth2 Bearer Token.
 * 2. Primary Key tetap `bigint` demi kompatibilitas tabel `oauth_*` Passport.
 * 3. Relasi `authSessions()` mencatat sesi perangkat aktif pengguna.
 * ============================================================================
 */
#[Fillable(['name', 'email', 'password', 'role', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    // ============================================================================
    // 1. KONSTANTA ROLE (CONSTANTS)
    // ============================================================================

    /** Daftar seluruh role operator yang valid di sistem. */
    public const ROLES = ['Admin', 'Ops', 'Finance', 'PR'];

    /** Roles allowed to write job orders, follow-ups, clients, vessels. */
    public const OPS_ROLES = ['Admin', 'Ops'];

    /** Roles allowed to write invoices. */
    public const FINANCE_ROLES = ['Admin', 'Finance'];

    // ============================================================================
    // 2. CASTING & RELASI (CASTS & RELATIONSHIPS)
    // ============================================================================

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
        ];
    }

    /**
     * Daftar sesi login perangkat milik pengguna ini.
     *
     * @return HasMany<AuthSession, $this>
     */
    public function authSessions(): HasMany
    {
        return $this->hasMany(AuthSession::class);
    }

    // ============================================================================
    // 3. HELPER OTORISASI (AUTHORIZATION HELPERS)
    // ============================================================================

    /**
     * Memeriksa apakah akun ini memiliki role `Admin`.
     *
     * @return bool True jika pengguna adalah Administrator
     */
    public function isAdmin(): bool
    {
        return $this->role === 'Admin';
    }
}
