<?php

namespace App\Http\Controllers\Api;

use App\Concerns\RevokesUserTokens;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Agency operator accounts (admin only). Users are deactivated, never deleted —
 * domain rows keep their names as created_by/updated_by snapshots.
 */
class UserController extends Controller
{
    use RevokesUserTokens;

    public function index(Request $request): JsonResponse
    {
        $query = User::query();

        if ($search = $request->input('search')) {
            $query->where(fn ($q) => $q
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('email', "%{$search}%"));
        }

        return response()->json(
            $query->orderBy('name')->paginate(min($request->integer('perPage', 25), 100))
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'role' => ['required', Rule::in(User::ROLES)],
            'password' => ['nullable', 'string', PasswordRule::defaults()],
        ]);

        $generate = empty($data['password']);
        $plainPassword = $generate ? Str::password(14, true, true, false, false) : $data['password'];

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
            'password' => $plainPassword, // hashed by the model cast
            'is_active' => true,
        ]);

        return response()->json([
            'data' => $user,
            // Plaintext returned ONCE so the admin can share it (only when generated).
            'generatedPassword' => $generate ? $plainPassword : null,
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['required', Rule::in(User::ROLES)],
            'isActive' => ['nullable', 'boolean'],
            'password' => ['nullable', 'string', PasswordRule::defaults()],
        ]);

        // An admin cannot lock themselves out by demoting or deactivating
        // their own account.
        if ($user->is($request->user())
            && ($data['role'] !== 'Admin' || ($request->filled('isActive') && ! $request->boolean('isActive')))) {
            return response()->json([
                'message' => 'You cannot demote or deactivate your own account.',
            ], 422);
        }

        $user->fill([
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
        ]);

        $deactivating = false;
        if ($request->filled('isActive')) {
            $deactivating = $user->is_active && ! $request->boolean('isActive');
            $user->is_active = $request->boolean('isActive');
        }

        if (! empty($data['password'])) {
            $user->password = $data['password'];
        }

        $user->save();

        // A deactivated operator must lose API access immediately — otherwise
        // their access token stays valid up to 60 min and refreshes for days.
        if ($deactivating) {
            $this->revokeTokens($user, null, 'deactivated');
        }

        return response()->json(['data' => $user]);
    }
}
