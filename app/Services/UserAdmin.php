<?php

namespace App\Services;

use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ============================================================================
 * Class UserAdmin
 * ============================================================================
 * Deskripsi: Aturan bersama administrasi akun pengguna: filter daftar (digunakan
 *            juga oleh ekspor & aksi massal "select all"), guard pencegah hilangnya
 *            administrator aktif terakhir, dan format diff audit perubahan akun.
 * ============================================================================
 */
class UserAdmin
{
    // ============================================================================
    // 1. KONSTANTA & ATURAN FILTER (CONSTANTS & VALIDATION)
    // ============================================================================

    /** Kolom yang diizinkan untuk pengurutan daftar pengguna. */
    public const SORTABLE = ['name', 'email', 'role', 'is_active', 'last_login_at', 'created_at'];

    /** Batas maksimum baris untuk satu impor, aksi batch, atau "select all matching". */
    public const MAX_ROWS = 500;

    /**
     * Aturan validasi filter daftar pengguna (dipakai ulang oleh index, export, dan batch).
     *
     * @param  string  $prefix  Prefiks nama field (opsional untuk payload nested)
     * @return array<string, mixed> Aturan validasi Laravel
     */
    public static function filterRules(string $prefix = ''): array
    {
        return [
            $prefix.'search' => ['nullable', 'string', 'max:100'],
            $prefix.'role' => ['nullable', Rule::in(User::ROLES)],
            $prefix.'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ];
    }

    // ============================================================================
    // 2. PENYUSUNAN QUERY & EKSTRAKSI FILTER (QUERY BUILDER)
    // ============================================================================

    /**
     * Menyusun query `User` terfilter dengan urutan deterministik (`id` sebagai tie-breaker).
     *
     * @param  array{search?: ?string, role?: ?string, status?: ?string}  $filters  Filter aktif
     * @param  string|null  $sort  Kolom urutan
     * @param  string|null  $dir  Arah urutan (`asc` / `desc`)
     * @return Builder<User> Query builder Eloquent
     */
    public function query(array $filters, ?string $sort = null, ?string $dir = null): Builder
    {
        $query = User::query()
            ->when(filled($filters['search'] ?? null), fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereLike('name', '%'.$filters['search'].'%')
                ->orWhereLike('email', '%'.$filters['search'].'%')))
            ->when(filled($filters['role'] ?? null), fn (Builder $q) => $q->where('role', $filters['role']))
            ->when(($filters['status'] ?? null) === 'active', fn (Builder $q) => $q->where('is_active', true))
            ->when(($filters['status'] ?? null) === 'inactive', fn (Builder $q) => $q->where('is_active', false));

        $column = in_array($sort, self::SORTABLE, true) ? $sort : 'name';
        $direction = $dir === 'desc' ? 'desc' : 'asc';

        // `id` last: a stable order, so page boundaries never repeat or skip a row.
        return $query->orderBy($column, $direction)->orderBy('id');
    }

    /**
     * Mengekstrak filter aktif dari request dalam format yang diterima `query()`.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return array<string, string> Filter terisi
     */
    public function filtersFrom(Request $request): array
    {
        return array_filter($request->only(['search', 'role', 'status']), fn ($v) => filled($v));
    }

    // ============================================================================
    // 3. GUARD ADMIN TERAKHIR & AUDIT HELPER (GUARDS & AUDIT)
    // ============================================================================

    /**
     * Memeriksa apakah penerapan `$changes` pada `$user` akan membuat sistem tidak
     * memiliki satu pun administrator aktif.
     *
     * @param  User  $user  Akun target
     * @param  array{role?: string, is_active?: bool}  $changes  Rencana perubahan role/status
     * @return bool True jika akan menghabiskan admin aktif terakhir
     */
    public function leavesNoActiveAdmin(User $user, array $changes): bool
    {
        if ($user->role !== 'Admin' || ! $user->is_active) {
            return false;
        }

        $staysActiveAdmin = ($changes['role'] ?? $user->role) === 'Admin' && ($changes['is_active'] ?? $user->is_active);

        if ($staysActiveAdmin) {
            return false;
        }

        return ! User::where('role', 'Admin')->where('is_active', true)->whereKeyNot($user->id)->exists();
    }

    /**
     * Menghitung pasangan perubahan nilai lama vs baru per field untuk jejak audit.
     *
     * @param  array<string, mixed>  $before  Nilai sebelum perubahan
     * @param  array<string, mixed>  $after  Nilai sesudah perubahan
     * @return array<string, array{old: mixed, new: mixed}> Field yang benar-benar berubah
     */
    public function diff(array $before, array $after): array
    {
        $changes = [];

        foreach ($after as $field => $value) {
            if (($before[$field] ?? null) !== $value) {
                $changes[$field] = ['old' => $before[$field] ?? null, 'new' => $value];
            }
        }

        return $changes;
    }

    /**
     * Mencatat aksi administrator terhadap satu akun ke kanal `Audit::ADMIN`.
     *
     * @param  User  $actor  Administrator pelaku aksi
     * @param  string  $event  Nama event audit
     * @param  User  $target  Akun sasaran
     * @param  string  $description  Prefiks deskripsi aksi
     * @param  array<string, mixed>  $properties  Properti tambahan
     */
    public function audit(User $actor, string $event, User $target, string $description, array $properties = []): void
    {
        Audit::record(Audit::ADMIN, $event, $description.' '.$target->email, $target, $properties, $actor);
    }
}
