<?php

namespace App\Services;

use App\Concerns\RevokesUserTokens;
use App\Models\User;
use App\Support\Audit;
use App\Support\TemporaryPassword;
use Illuminate\Support\Facades\DB;

/**
 * ============================================================================
 * Class UserBatch
 * ============================================================================
 * Deskripsi: Eksekutor aksi massal akun pengguna (`activate`, `deactivate`,
 *            `set_role`, `reset_password`) dengan hasil per akun (`ok`, `skipped`,
 *            `failed`) dan dukungan mode pratinjau (`dryRun`).
 *
 * ALUR KERJA (BATCH ACTION FLOW):
 * 1. Muat seluruh target `User` sekaligus berdasarkan daftar ID.
 * 2. Jalankan evaluasi per pengguna (lewati akun sendiri untuk aksi destruktif,
 *    dan cegah penghapusan administrator aktif terakhir via `UserAdmin`).
 * 3. Bila bukan `dryRun`, eksekusi seluruh perubahan dalam satu `DB::transaction()`,
 *    cabut token untuk `deactivate`/`reset_password`, dan catat audit trail.
 * ============================================================================
 */
class UserBatch
{
    use RevokesUserTokens;

    // ============================================================================
    // 1. KONSTANTA & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Daftar aksi massal yang didukung pada modul manajemen pengguna. */
    public const ACTIONS = ['activate', 'deactivate', 'set_role', 'reset_password'];

    /**
     * Inisialisasi layanan batch dengan helper administrasi pengguna.
     *
     * @param  UserAdmin  $admin  Layanan validasi admin terakhir & pencatat audit
     */
    public function __construct(private readonly UserAdmin $admin) {}

    // ============================================================================
    // 2. EKSEKUTOR BATCH PUBLIK (PUBLIC API)
    // ============================================================================

    /**
     * Menjalankan aksi massal atau simulasi dry-run terhadap daftar ID pengguna.
     *
     * @param  User  $actor  Administrator pelaku aksi
     * @param  string  $action  Jenis aksi (`activate`, `deactivate`, `set_role`, `reset_password`)
     * @param  list<int>  $ids  Daftar ID akun target
     * @param  string|null  $role  Role baru (khusus aksi `set_role`)
     * @param  bool  $dryRun  True untuk pratinjau tanpa menulis ke database
     * @return array{summary: array<string, int>, results: list<array<string, mixed>>}
     */
    public function run(User $actor, string $action, array $ids, ?string $role, bool $dryRun): array
    {
        // [Tahap 1] Muat kandidat akun dan siapkan penampung hasil per ID
        $users = User::whereIn('id', $ids)->get()->keyBy('id');
        $results = [];

        $apply = function () use ($actor, $action, $ids, $role, $dryRun, $users, &$results) {
            foreach ($ids as $id) {
                $user = $users->get($id);

                $results[] = ['id' => $id, 'email' => $user?->email, 'name' => $user?->name]
                    + ($user === null ? ['status' => 'failed', 'reason' => 'not_found'] : $this->one($actor, $action, $user, $role, $dryRun));
            }
        };

        // [Tahap 2] Jalankan langsung pada dry-run atau dalam transaksi atomik pada eksekusi nyata
        $dryRun ? $apply() : DB::transaction($apply);

        // [Tahap 3] Agregasikan ringkasan status dan catat event batch ke log admin
        $count = fn (string $status) => count(array_filter($results, fn ($r) => $r['status'] === $status));
        $summary = ['requested' => count($ids), 'ok' => $count('ok'), 'skipped' => $count('skipped'), 'failed' => $count('failed')];

        if (! $dryRun) {
            Audit::record(Audit::ADMIN, 'users.batch', "Batch action: {$action}", null, ['action' => $action, 'role' => $role] + $summary, $actor);
        }

        return ['summary' => $summary, 'results' => $results];
    }

    // ============================================================================
    // 3. EKSEKUSI PER AKUN (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memproses satu akun pengguna dan mengembalikan status `ok` atau `skipped` beserta alasannya.
     *
     * @param  User  $actor  Administrator pelaku
     * @param  string  $action  Jenis aksi
     * @param  User  $user  Akun target
     * @param  string|null  $role  Role baru (bila `set_role`)
     * @param  bool  $dryRun  Mode simulasi tanpa tulis DB
     * @return array<string, mixed> Verdict akun (`status`, opsional `reason` atau `temporaryPassword`)
     */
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
