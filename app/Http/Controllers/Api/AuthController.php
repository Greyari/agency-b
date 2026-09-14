<?php

namespace App\Http\Controllers\Api;

use App\Concerns\RevokesUserTokens;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Laravel\Passport\RefreshToken;

/**
 * Auth for the Agency SPA — Passport password grant, same flow and response
 * shapes as VesselCert/Master Data so ecosystem frontends share one pattern.
 */
class AuthController extends Controller
{
    use RevokesUserTokens;

    /**
     * POST /api/v1/auth/login → { accessToken, refreshToken, userId, name,
     * email, role }.
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $throttleKey = 'login:'.Str::lower($data['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            return response()->json([
                'message' => 'Too many login attempts. Please try again in '.RateLimiter::availableIn($throttleKey).' seconds.',
            ], 429);
        }

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! $user->is_active || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($throttleKey, 60);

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

        $tokens = $this->issueToken([
            'grant_type' => 'refresh_token',
            'refresh_token' => $data['refreshToken'],
            'scope' => '*',
        ]);

        if ($tokens === null) {
            return response()->json(['message' => 'Invalid or expired refresh token.'], 401);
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
     * POST /api/v1/auth/change-password — { currentPassword, newPassword }.
     */
    public function changePassword(Request $request): Response|JsonResponse
    {
        $data = $request->validate([
            'currentPassword' => ['required', 'string'],
            'newPassword' => ['required', 'string', PasswordRule::defaults()],
        ]);

        $user = $request->user();

        if (! Hash::check($data['currentPassword'], $user->password)) {
            return response()->json(['message' => 'Current password is incorrect.'], 400);
        }

        $user->password = $data['newPassword']; // hashed by the model cast
        $user->save();

        $this->revokeTokens($user, (string) $user->token()->id);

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
        ];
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
