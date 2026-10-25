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
 * Agency operator accounts (admin only). Users are deactivated, never deleted —
 * domain rows keep their names as created_by/updated_by snapshots.
 *
 * Every password an administrator sets or generates is temporary: the user must replace it at first sign-in
 * (must_change_password), and nothing here ever puts a password in the audit trail.
 */
class UserController extends Controller
{
    use ParsesLookupParams, RevokesUserTokens;

    public function __construct(private readonly UserAdmin $admin) {}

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
     * GET /users/export?format=csv|xlsx + the same filters as the list. Audited with the filters used and the row count.
     */
    public function export(Request $request): StreamedResponse|BinaryFileResponse
    {
        $request->validate([
            ...UserAdmin::filterRules(),
            'format' => ['nullable', Rule::in(['csv', 'xlsx'])],
            'sort' => ['nullable', 'string', 'max:100'],
            'dir' => ['nullable', 'string', 'max:100'],
        ]);

        $format = $request->input('format', 'csv');
        $filters = $this->admin->filtersFrom($request);
        $query = $this->admin->query($filters, $request->input('sort'), $request->input('dir'));
        $rows = (clone $query)->count();

        Audit::record(Audit::EXPORT, 'users.exported', 'Exported the user list', null, ['format' => $format, 'filters' => $filters, 'rows' => $rows], $request->user());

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

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(User::ROLES)],
            'password' => ['nullable', 'string', PasswordRule::defaults()],
        ]);

        $email = mb_strtolower(trim($data['email']));
        $this->assertEmailFree($email);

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

        $this->admin->audit($request->user(), 'user.created', $user, 'Created account', ['role' => $user->role]);

        return response()->json([
            'data' => $user->fresh(),
            // Plaintext returned ONCE so the admin can share it (only when generated).
            'generatedPassword' => $generate ? $plainPassword : null,
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(User::ROLES)],
            'isActive' => ['nullable', 'boolean'],
            'password' => ['nullable', 'string', PasswordRule::defaults()],
        ]);

        $email = mb_strtolower(trim($data['email']));
        $this->assertEmailFree($email, $user);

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

        // A deactivated operator must lose API access immediately — otherwise
        // their access token stays valid up to 60 min and refreshes for days.
        if ($deactivating) {
            $this->revokeTokens($user, null, 'deactivated');
        } elseif ($passwordSet) {
            $this->revokeTokens($user, null, 'admin');
        }

        return response()->json(['data' => $user->fresh()]);
    }

    /** E-mail addresses are unique regardless of case (PostgreSQL's unique index is case-sensitive). */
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
