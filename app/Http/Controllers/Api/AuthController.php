<?php

namespace App\Http\Controllers\Api;

use App\Concerns\RevokesUserTokens;
use App\Http\Controllers\Controller;
use App\Models\AuthSession;
use App\Models\User;
use App\Services\PermissionRegistry;
use App\Support\Audit;
use App\Support\GeoLocator;
use App\Support\PassportTokens;
use App\Support\UserAgentParser;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\RefreshToken;

/**
 * Auth for the Agency SPA — Passport password grant, same flow and response
 * shapes as VesselCert/Master Data so ecosystem frontends share one pattern.
 *
 * Every sign-in also opens an auth_sessions row (device, address, place) so a person — or an administrator — can
 * see where an account is signed in and end any of it.
 */
class AuthController extends Controller
{
    use RevokesUserTokens;

    /**
     * POST /api/v1/auth/login → { accessToken, refreshToken, userId, name,
     * email, role, mustChangePassword }.
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $throttleKey = 'login:'.Str::lower($data['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            Audit::record(Audit::AUTH, 'login_throttled', 'Sign-in blocked: too many attempts', null, ['email' => $data['email']]);

            return response()->json([
                'message' => 'Too many login attempts. Please try again in '.RateLimiter::availableIn($throttleKey).' seconds.',
            ], 429);
        }

        // Case-insensitive: addresses are stored lower-case, but people type them however they like.
        $user = User::whereRaw('LOWER(email) = ?', [mb_strtolower($data['email'])])->first();

        $failure = match (true) {
            $user === null => 'unknown_user',
            ! $user->is_active => 'inactive',
            ! Hash::check($data['password'], $user->password) => 'bad_password',
            default => null,
        };

        if ($failure !== null) {
            RateLimiter::hit($throttleKey, 60);
            Audit::record(Audit::AUTH, 'login_failed', 'Failed sign-in', $user, ['email' => $data['email'], 'reason' => $failure]);

            return response()->json(['message' => 'Invalid email or password.'], 401);
        }

        RateLimiter::clear($throttleKey);

        $tokens = $this->issueToken([
            'grant_type' => 'password',
            'username' => $data['email'],
            'password' => $data['password'],
            'scope' => '*',
        ]);

        if ($tokens === null) {
            return response()->json(['message' => 'Could not issue an access token.'], 500);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $this->openSession($request, $user, PassportTokens::accessTokenId($tokens['access_token']));
        Audit::record(Audit::AUTH, 'login', 'Signed in', $user, [], $user);

        return response()->json([
            'accessToken' => $tokens['access_token'],
            'refreshToken' => $tokens['refresh_token'],
            ...$this->userPayload($user),
        ]);
    }

    /**
     * POST /api/v1/auth/refresh — body { refreshToken }.
     */
    public function refresh(Request $request): JsonResponse
    {
        $data = $request->validate([
            'refreshToken' => ['required', 'string'],
        ]);

        // Which session this refresh belongs to, read before the grant revokes the old access token.
        $oldTokenId = PassportTokens::accessTokenIdOfRefreshToken($data['refreshToken']);
        $session = $oldTokenId ? AuthSession::where('access_token_id', $oldTokenId)->first() : null;

        if ($session?->revoked_at !== null) {
            return response()->json(['message' => 'Invalid or expired refresh token.'], 401);
        }

        $tokens = $this->issueToken([
            'grant_type' => 'refresh_token',
            'refresh_token' => $data['refreshToken'],
            'scope' => '*',
        ]);

        if ($tokens === null) {
            return response()->json(['message' => 'Invalid or expired refresh token.'], 401);
        }

        $newTokenId = PassportTokens::accessTokenId($tokens['access_token']);

        if ($session !== null) {
            // A refresh is the same sign-in continuing, not a new one.
            $session->update(['access_token_id' => $newTokenId, 'last_active_at' => now()]);
        }

        return response()->json([
            'accessToken' => $tokens['access_token'],
            'refreshToken' => $tokens['refresh_token'],
        ]);
    }

    /**
     * POST /api/v1/auth/logout
     */
    public function logout(Request $request): Response
    {
        $accessToken = $request->user()->token();
        $accessToken->revoke();

        RefreshToken::where('access_token_id', $accessToken->id)
            ->update(['revoked' => true]);

        AuthSession::where('access_token_id', $accessToken->id)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_reason' => 'logout']);

        Audit::record(Audit::AUTH, 'logout', 'Signed out', $request->user(), [], $request->user());

        return response()->noContent();
    }

    /**
     * GET /api/v1/auth/me
     */
    public function me(Request $request): JsonResponse
    {
        return response()->json($this->userPayload($request->user()));
    }

    /**
     * PUT /api/v1/auth/profile — the signed-in user's own name, phone and language. There is no id in the
     * route and nothing but these three fields is read from the body, so it cannot be pointed at another
     * account or used to change a role, an e-mail address or the active flag.
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50', 'regex:/^[0-9+()\-.\s]{5,50}$/'],
            'locale' => ['nullable', Rule::in(['en', 'id'])],
        ]);

        $user = $request->user();
        $before = $user->only(['name', 'phone', 'locale']);

        $user->forceFill([
            'name' => trim($data['name']),
            'phone' => filled($data['phone'] ?? null) ? trim($data['phone']) : null,
            'locale' => $data['locale'] ?? null,
        ])->save();

        $changes = collect($user->only(['name', 'phone', 'locale']))
            ->filter(fn ($value, $field) => $value !== $before[$field])
            ->map(fn ($value, $field) => ['old' => $before[$field], 'new' => $value])
            ->all();

        if ($changes !== []) {
            Audit::record(Audit::AUTH, 'profile_updated', 'Updated own profile', $user, ['changes' => $changes], $user);
        }

        return response()->json($this->userPayload($user));
    }

    /**
     * POST /api/v1/auth/change-password — { currentPassword, newPassword }.
     */
    public function changePassword(Request $request): Response|JsonResponse
    {
        $user = $request->user();
        $throttleKey = 'password-change:'.$user->id;

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            return response()->json([
                'message' => 'Too many attempts. Please try again in '.RateLimiter::availableIn($throttleKey).' seconds.',
            ], 429);
        }

        $data = $request->validate([
            'currentPassword' => ['required', 'string'],
            'newPassword' => ['required', 'string', 'different:currentPassword', PasswordRule::defaults()],
        ]);

        if (! Hash::check($data['currentPassword'], $user->password)) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages(['currentPassword' => ['Current password is incorrect.']]);
        }

        RateLimiter::clear($throttleKey);

        $user->forceFill([
            'password' => $data['newPassword'], // hashed by the model cast
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();

        $this->revokeTokens($user, (string) $user->token()->id, 'password_changed');
        Audit::record(Audit::AUTH, 'password_changed', 'Changed own password', $user, [], $user);

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        return [
            'userId' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'phone' => $user->phone,
            'locale' => $user->locale,
            'mustChangePassword' => (bool) $user->must_change_password,
            'permissions' => app(PermissionRegistry::class)->forRole($user->role),
        ];
    }

    private function openSession(Request $request, User $user, ?string $tokenId): void
    {
        $agent = (string) $request->userAgent();
        $device = UserAgentParser::parse($agent);

        AuthSession::create([
            'user_id' => $user->id,
            'access_token_id' => $tokenId,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr($agent, 0, 500),
            'browser' => $device['browser'],
            'platform' => $device['platform'],
            'location' => GeoLocator::locate($request->ip()),
            'last_active_at' => now(),
        ]);
    }

    /**
     * Mint tokens via an in-process dispatch to Passport's /oauth/token —
     * client credentials never leave the server.
     *
     * @return array<string, mixed>|null
     */
    private function issueToken(array $params): ?array
    {
        $params = array_merge($params, [
            'client_id' => config('services.passport.password_client_id'),
            'client_secret' => config('services.passport.password_client_secret'),
        ]);

        $tokenRequest = Request::create('/oauth/token', 'POST', $params);
        $tokenRequest->headers->set('Accept', 'application/json');

        $original = app('request');

        try {
            $response = app(HttpKernel::class)->handle($tokenRequest);
        } finally {
            app()->instance('request', $original);
        }

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        return json_decode($response->getContent(), true);
    }
}
