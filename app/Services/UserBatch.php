<?php

namespace App\Services;

use App\Concerns\RevokesUserTokens;
use App\Models\User;
use App\Support\Audit;
use App\Support\TemporaryPassword;
use Illuminate\Support\Facades\DB;

/**
 * One action applied to many accounts, with a verdict per account:
 *   ok       – applied (in a preview: would be applied)
 *   skipped  – nothing to do, or not allowed, with the reason (already_active, unchanged, self, last_admin …)
 *   failed   – the account does not exist
 *
 * The acting administrator is never touched by deactivate / set_role / reset_password, and no change may leave the system
 * without an active administrator. The whole batch is one transaction. A preview runs the same code and writes nothing,
 * which is what the confirmation dialog shows.
 */
class UserBatch
{
    use RevokesUserTokens;

    public const ACTIONS = ['activate', 'deactivate', 'set_role', 'reset_password'];

    public function __construct(private readonly UserAdmin $admin) {}

    /**
     * @param  list<int>  $ids
     * @return array{summary: array<string, int>, results: list<array<string, mixed>>}
     */
    public function run(User $actor, string $action, array $ids, ?string $role, bool $dryRun): array
    {
        $users = User::whereIn('id', $ids)->get()->keyBy('id');
        $results = [];

        $apply = function () use ($actor, $action, $ids, $role, $dryRun, $users, &$results) {
            foreach ($ids as $id) {
                $user = $users->get($id);

                $results[] = ['id' => $id, 'email' => $user?->email, 'name' => $user?->name]
                    + ($user === null ? ['status' => 'failed', 'reason' => 'not_found'] : $this->one($actor, $action, $user, $role, $dryRun));
            }
        };

        $dryRun ? $apply() : DB::transaction($apply);

        $count = fn (string $status) => count(array_filter($results, fn ($r) => $r['status'] === $status));
        $summary = ['requested' => count($ids), 'ok' => $count('ok'), 'skipped' => $count('skipped'), 'failed' => $count('failed')];

        if (! $dryRun) {
            Audit::record(Audit::ADMIN, 'users.batch', "Batch action: {$action}", null, ['action' => $action, 'role' => $role] + $summary, $actor);
        }

        return ['summary' => $summary, 'results' => $results];
    }

    /** @return array<string, mixed> */
    private function one(User $actor, string $action, User $user, ?string $role, bool $dryRun): array
    {
        if ($user->is($actor) && $action !== 'activate') {
            return ['status' => 'skipped', 'reason' => 'self'];
        }

        switch ($action) {
            case 'activate':
                if ($user->is_active) {
                    return ['status' => 'skipped', 'reason' => 'already_active'];
                }
                if (! $dryRun) {
                    $user->forceFill(['is_active' => true])->save();
                    $this->admin->audit($actor, 'user.activated', $user, 'Activated account');
                }

                return ['status' => 'ok'];

            case 'deactivate':
                if (! $user->is_active) {
                    return ['status' => 'skipped', 'reason' => 'already_inactive'];
                }
                if ($this->admin->leavesNoActiveAdmin($user, ['is_active' => false])) {
                    return ['status' => 'skipped', 'reason' => 'last_admin'];
                }
                if (! $dryRun) {
                    $user->forceFill(['is_active' => false])->save();
                    $this->revokeTokens($user, null, 'deactivated');
                    $this->admin->audit($actor, 'user.deactivated', $user, 'Deactivated account');
                }

                return ['status' => 'ok'];

            case 'set_role':
                if ($user->role === $role) {
                    return ['status' => 'skipped', 'reason' => 'unchanged'];
                }
                if ($this->admin->leavesNoActiveAdmin($user, ['role' => $role])) {
                    return ['status' => 'skipped', 'reason' => 'last_admin'];
                }
                if (! $dryRun) {
                    $old = $user->role;
                    $user->forceFill(['role' => $role])->save();
                    $this->admin->audit($actor, 'user.role_changed', $user, 'Changed the role of', ['changes' => ['role' => ['old' => $old, 'new' => $role]]]);
                }

                return ['status' => 'ok'];

            default: // reset_password
                if ($dryRun) {
                    return ['status' => 'ok'];
                }

                $password = TemporaryPassword::make();
                $user->forceFill(['password' => $password, 'must_change_password' => true, 'password_changed_at' => null])->save();
                $this->revokeTokens($user, null, 'password_reset');
                $this->admin->audit($actor, 'user.password_reset', $user, 'Reset the password of');

                return ['status' => 'ok', 'temporaryPassword' => $password];
        }
    }
}
