<?php

namespace App\Services;

use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Rules shared by everything an administrator does to accounts: the filtered list (also behind export and
 * "select every match"), the guard that never lets the last administrator disappear, and the audit shape of a change.
 */
class UserAdmin
{
    public const SORTABLE = ['name', 'email', 'role', 'is_active', 'last_login_at', 'created_at'];

    /** Most rows a single import, batch or "select all matching" will touch. */
    public const MAX_ROWS = 500;

    /** Validation for the list filters, reused by index, export and batch "select all". @return array<string, mixed> */
    public static function filterRules(string $prefix = ''): array
    {
        return [
            $prefix.'search' => ['nullable', 'string', 'max:100'],
            $prefix.'role' => ['nullable', Rule::in(User::ROLES)],
            $prefix.'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ];
    }

    /**
     * @param  array{search?: ?string, role?: ?string, status?: ?string}  $filters
     * @return Builder<User>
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

    /** The list filters present in the request, in the shape query() takes. @return array<string, string> */
    public function filtersFrom(Request $request): array
    {
        return array_filter($request->only(['search', 'role', 'status']), fn ($v) => filled($v));
    }

    /**
     * Would applying `$changes` to `$user` leave the system without an active administrator? True only when this
     * user is currently an active administrator, the change makes them one no longer, and nobody else is.
     * The API's own self-protection already stops the common case; this is the backstop for every other route in.
     *
     * @param  array{role?: string, is_active?: bool}  $changes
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
     * Field-by-field before/after for the audit trail. Only fields that actually changed; never a secret.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{old: mixed, new: mixed}>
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

    /** Audit an administrator's action on one account. @param  array<string, mixed>  $properties */
    public function audit(User $actor, string $event, User $target, string $description, array $properties = []): void
    {
        Audit::record(Audit::ADMIN, $event, $description.' '.$target->email, $target, $properties, $actor);
    }
}
