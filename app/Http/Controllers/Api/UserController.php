<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ParsesLookupParams;
use App\Concerns\RevokesUserTokens;
use App\Exports\UsersExport;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\UserAdmin;
use App\Support\Audit;
use App\Support\CsvSafe;
use App\Support\TemporaryPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ============================================================================
 * Class UserController
 * ============================================================================
 * Deskripsi: Controller administrasi akun operator Agency (`users.manage`).
 *            Akun dinonaktifkan (`is_active = false`), tidak pernah dihapus,
 *            agar snapshot `created_by`/`updated_by` pada data operasional tetap utuh.
 *            Setiap password yang diset/dibuat admin bersifat sementara
 *            (`must_change_password = true`) dan tidak pernah ditulis ke audit log.
 *
 * ALUR KERJA (USER ADMIN FLOW):
 * 1. `index()`  : Daftar berhalaman dengan filter & pengurutan via `UserAdmin`.
 * 2. `export()` : Ekspor daftar pengguna ke CSV (streamed + `CsvSafe`) atau XLSX.
 * 3. `store()`  : Validasi email unik case-insensitive, buat akun dengan password
 *                 sementara, kembalikan `generatedPassword` sekali saja bila auto-generated.
 * 4. `update()` : Proteksi self-demote/deactivate dan last active admin, audit diff,
 *                 serta pencabutan token langsung saat akun dinonaktifkan atau direset password.
 * ============================================================================
 */
class UserController extends Controller
{
    use ParsesLookupParams, RevokesUserTokens;

    /**
     * Inisialisasi controller dengan layanan aturan administrasi pengguna.
     *
     * @param  UserAdmin  $admin  Layanan query, guard admin terakhir & audit pengguna
     */
    public function __construct(private readonly UserAdmin $admin) {}

    // ============================================================================
    // 1. DAFTAR & EKSPOR AKUN PENGGUNA (LIST & EXPORT)
    // ============================================================================

    /**
     * Menampilkan daftar operator berhalaman beserta filter dan pengurutan.
     *
     * @param  Request  $request  Parameter filter (`search`, `role`, `status`, `sort`, `dir`)
     * @return JsonResponse Paginator daftar `User`
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            ...UserAdmin::filterRules(),
            'sort' => ['nullable', 'string', 'max:100'],
            'dir' => ['nullable', 'string', 'max:100'],
        ]);

        $query = $this->admin->query($this->admin->filtersFrom($request), $request->input('sort'), $request->input('dir'));

        return response()->json($query->paginate($this->perPage($request, 25, 100)));
    }

    /**
     * Mengekspor daftar pengguna terfilter ke CSV atau XLSX dan mencatatnya ke audit log.
     * `GET /users/export?format=csv|xlsx`.
     *
     * @param  Request  $request  Filter dan format (`csv` | `xlsx`)
     * @return StreamedResponse|BinaryFileResponse Stream unduhan CSV atau workbook XLSX
     */
    public function export(Request $request): StreamedResponse|BinaryFileResponse
    {
        // [Tahap 1] Validasi parameter filter dan format ekspor
        $request->validate([
            ...UserAdmin::filterRules(),
            'format' => ['nullable', Rule::in(['csv', 'xlsx'])],
            'sort' => ['nullable', 'string', 'max:100'],
            'dir' => ['nullable', 'string', 'max:100'],
        ]);

        // [Tahap 2] Bangun query terfilter, hitung baris, dan catat event ekspor ke audit
        $format = $request->input('format', 'csv');
        $filters = $this->admin->filtersFrom($request);
        $query = $this->admin->query($filters, $request->input('sort'), $request->input('dir'));
        $rows = (clone $query)->count();

        Audit::record(Audit::EXPORT, 'users.exported', 'Exported the user list', null, ['format' => $format, 'filters' => $filters, 'rows' => $rows], $request->user());

        // [Tahap 3] Kembalikan unduhan XLSX via Maatwebsite Excel atau CSV streaming dengan CsvSafe
        if ($format === 'xlsx') {
            return Excel::download(new UsersExport($query), 'users.xlsx');
        }

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, UsersExport::HEADINGS, ',', '"', '\\');

            $query->lazyById(500)->each(function (User $user) use ($out) {
                fputcsv($out, array_map([CsvSafe::class, 'cell'], UsersExport::row($user)), ',', '"', '\\');
            });

            fclose($out);
        }, 'users.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ============================================================================
    // 2. PEMBUATAN & PEMBARUAN AKUN (CREATE & UPDATE)
    // ============================================================================

    /**
     * Membuat akun operator baru dengan password sementara wajib ganti saat login pertama.
     *
     * @param  Request  $request  Payload `{ name, email, role, password? }`
     * @return JsonResponse Akun baru + `generatedPassword` (sekali saja bila digenerate)
     */
    public function store(Request $request): JsonResponse
    {
        // [Tahap 1] Validasi input dan keunikan email case-insensitive
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(User::ROLES)],
            'password' => ['nullable', 'string', PasswordRule::defaults()],
        ]);

        $email = mb_strtolower(trim($data['email']));
        $this->assertEmailFree($email);

        // [Tahap 2] Gunakan password input atau generate password sementara aman
        $generate = empty($data['password']);
        $plainPassword = $generate ? TemporaryPassword::make() : $data['password'];

        $user = User::create([
            'name' => trim($data['name']),
            'email' => $email,
            'role' => $data['role'],
            'password' => $plainPassword, // hashed by the model cast
            'is_active' => true,
        ]);
        // Whoever chose the first password knows it: the person it is for must pick their own.
        $user->forceFill(['must_change_password' => true])->save();

        // [Tahap 3] Catat pembuatan akun ke audit admin dan kembalikan respons 201
        $this->admin->audit($request->user(), 'user.created', $user, 'Created account', ['role' => $user->role]);

        return response()->json([
            'data' => $user->fresh(),
            // Plaintext returned ONCE so the admin can share it (only when generated).
            'generatedPassword' => $generate ? $plainPassword : null,
        ], 201);
    }

    /**
     * Memperbarui data, role, status aktif, atau mereset password akun operator.
     *
     * @param  Request  $request  Payload pembaruan akun
     * @param  User  $user  Akun target
     * @return JsonResponse Akun terbaru atau 422 bila melanggar guard admin
     */
    public function update(Request $request, User $user): JsonResponse
    {
        // [Tahap 1] Validasi input dan pastikan email belum dipakai akun lain
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(User::ROLES)],
            'isActive' => ['nullable', 'boolean'],
            'password' => ['nullable', 'string', PasswordRule::defaults()],
        ]);

        $email = mb_strtolower(trim($data['email']));
        $this->assertEmailFree($email, $user);

        // [Tahap 2] Cegah admin menurunkan/menonaktifkan dirinya sendiri atau menghabiskan admin aktif terakhir
        // An admin cannot lock themselves out by demoting or deactivating
        // their own account.
        if ($user->is($request->user())
            && ($data['role'] !== 'Admin' || ($request->filled('isActive') && ! $request->boolean('isActive')))) {
            return response()->json([
                'message' => 'You cannot demote or deactivate your own account.',
            ], 422);
        }

        $isActive = $request->filled('isActive') ? $request->boolean('isActive') : $user->is_active;

        if ($this->admin->leavesNoActiveAdmin($user, ['role' => $data['role'], 'is_active' => $isActive])) {
            return response()->json(['message' => 'At least one active administrator must remain.'], 422);
        }

        // [Tahap 3] Simpan perubahan akun dan pisahkan diff role vs atribut lainnya untuk audit
        $before = $user->only(['name', 'email', 'role', 'is_active']);
        $deactivating = $user->is_active && ! $isActive;

        $user->fill(['name' => trim($data['name']), 'email' => $email, 'role' => $data['role']]);
        $user->is_active = $isActive;

        $passwordSet = ! empty($data['password']);
        if ($passwordSet) {
            $user->password = $data['password'];
            $user->must_change_password = true;
        }

        $user->save();

        $changes = $this->admin->diff($before, $user->only(['name', 'email', 'role', 'is_active']));
        $roleChange = Arr::only($changes, ['role']);
        $otherChanges = Arr::except($changes, ['role']);

        if ($otherChanges !== [] || $passwordSet) {
            $this->admin->audit($request->user(), 'user.updated', $user, 'Updated account', ['changes' => $otherChanges, 'password_changed' => $passwordSet]);
        }
        if ($roleChange !== []) {
            $this->admin->audit($request->user(), 'user.role_changed', $user, 'Changed the role of', ['changes' => $roleChange]);
        }

        // [Tahap 4] Cabut token Passport seketika jika akun dinonaktifkan atau password direset
        // A deactivated operator must lose API access immediately — otherwise
        // their access token stays valid up to 60 min and refreshes for days.
        if ($deactivating) {
            $this->revokeTokens($user, null, 'deactivated');
        } elseif ($passwordSet) {
            $this->revokeTokens($user, null, 'admin');
        }

        return response()->json(['data' => $user->fresh()]);
    }

    // ============================================================================
    // 3. HELPER VALIDASI EMAIL UNIK (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memastikan alamat email belum digunakan oleh akun lain secara case-insensitive
     * (karena index unik PostgreSQL bersifat case-sensitive).
     *
     * @param  string  $email  Alamat email huruf kecil tertrim
     * @param  User|null  $except  Akun saat ini (dikecualikan saat update)
     *
     * @throws ValidationException Jika email sudah digunakan
     */
    private function assertEmailFree(string $email, ?User $except = null): void
    {
        $taken = User::whereRaw('LOWER(email) = ?', [$email])
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['email' => ['The email has already been taken.']]);
        }
    }
}
