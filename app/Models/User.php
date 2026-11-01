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
 * Agency operator account. Two-team model (owner decision 2026-07-15):
 * - Admin    — full access, user management
 * - Ops      — ships & marketing: job-order board, follow-ups, clients, vessels
 * - Finance  — invoices for those job orders
 * Every role can READ everything; writes are gated per team in routes/api.php.
 * `id` stays bigint for Passport oauth_* compatibility.
 */
#[Fillable(['name', 'email', 'password', 'role', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLES = ['Admin', 'Ops', 'Finance', 'PR'];

    /** Roles allowed to write job orders, follow-ups, clients, vessels. */
    public const OPS_ROLES = ['Admin', 'Ops'];

    /** Roles allowed to write invoices. */
    public const FINANCE_ROLES = ['Admin', 'Finance'];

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

    /** @return HasMany<AuthSession, $this> */
    public function authSessions(): HasMany
    {
        return $this->hasMany(AuthSession::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === 'Admin';
    }
}
