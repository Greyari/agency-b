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
 * ============================================================================
 * Class AuthController
 * ============================================================================
 * Deskripsi: Controller autentikasi SPA Agency berbasis Laravel Passport password
 *            grant (login, refresh token, logout, profil mandiri, dan ganti password).
 *            Setiap login membuka baris `AuthSession` (perangkat, IP, lokasi) agar
 *            pengguna maupun admin dapat memantau dan mengakhiri sesi aktif.
 *
 * ALUR KERJA (AUTH FLOW):
 * 1. `login()`          : Rate-limit per email|IP -> cek user aktif & hash password ->
 *                         terbitkan token Passport in-process -> buka `AuthSession` -> audit.
 * 2. `refresh()`        : Cek apakah sesi asal masih aktif -> rotasi token ->
 *                         perbarui `access_token_id` & `last_active_at` pada sesi sama.
 * 3. `logout()`         : Cabut access + refresh token & tutup sesi (`revoked_reason = 'logout'`).
 * 4. `me()` / `updateProfile()` / `changePassword()` : Operasi akun pribadi pemanggil.
 * ============================================================================
 */
class AuthController extends Controller
{
    use RevokesUserTokens;

    // ============================================================================
    // 1. ENDPOINT AUTENTIKASI & TOKEN (LOGIN, REFRESH, LOGOUT)
    // ============================================================================

    /**
     * Mengautentikasi kredensial pengguna dan menerbitkan token Passport + sesi aktif.
     * `POST /api/v1/auth/login` -> `{ accessToken, refreshToken, userId, name, email, role, ... }`.
     *
     * @param  Request  $request  Payload `{ email, password }`
     * @return JsonResponse Token dan profil pengguna atau error 401/429/500
     */
    public function login(Request $request): JsonResponse
    {
        // [Tahap 1] Validasi payload dan periksa throttle percobaan login (5x per menit per email|IP)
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

        // [Tahap 2] Cari akun secara case-insensitive dan verifikasi status aktif & password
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

        // [Tahap 3] Terbitkan token OAuth2 password grant secara in-process
        $tokens = $this->issueToken([
            'grant_type' => 'password',
            'username' => $data['email'],
            'password' => $data['password'],
            'scope' => '*',
        ]);

        if ($tokens === null) {
            return response()->json(['message' => 'Could not issue an access token.'], 500);
        }

        // [Tahap 4] Catat waktu login terakhir, buka baris AuthSession, dan rekam audit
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
     * Memperbarui access token menggunakan refresh token selama sesi belum dicabut.
     * `POST /api/v1/auth/refresh` — body `{ refreshToken }`.
     *
     * @param  Request  $request  Payload `{ refreshToken }`
     * @return JsonResponse Pasangan token baru atau 401 jika tidak valid/dicabut
     */
    public function refresh(Request $request): JsonResponse
    {
        // [Tahap 1] Validasi payload dan periksa apakah sesi token sebelumnya sudah dicabut
        $data = $request->validate([
            'refreshToken' => ['required', 'string'],
        ]);

        // Which session this refresh belongs to, read before the grant revokes the old access token.
        $oldTokenId = PassportTokens::accessTokenIdOfRefreshToken($data['refreshToken']);
        $session = $oldTokenId ? AuthSession::where('access_token_id', $oldTokenId)->first() : null;

        if ($session?->revoked_at !== null) {
            return response()->json(['message' => 'Invalid or expired refresh token.'], 401);
        }

        // [Tahap 2] Tukar refresh token melalui endpoint internal Passport /oauth/token
        $tokens = $this->issueToken([
            'grant_type' => 'refresh_token',
            'refresh_token' => $data['refreshToken'],
            'scope' => '*',
        ]);

        if ($tokens === null) {
            return response()->json(['message' => 'Invalid or expired refresh token.'], 401);
        }

        // [Tahap 3] Perbarui access_token_id pada sesi yang sama tanpa membuat sesi baru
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
     * Mengakhiri sesi login saat ini serta mencabut access token & refresh token terkait.
     * `POST /api/v1/auth/logout`.
     *
     * @param  Request  $request  Payload HTTP terautentikasi
     * @return Response 204 No Content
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

    // ============================================================================
    // 2. ENDPOINT PROFIL & GANTI PASSWORD MANDIRI (SELF-SERVICE ACCOUNT)
    // ============================================================================

    /**
     * Mengembalikan profil pengguna terautentikasi beserta daftar kapabilitas aktifnya.
     * `GET /api/v1/auth/me`.
     *
     * @param  Request  $request  Payload HTTP terautentikasi
     * @return JsonResponse Payload profil & izin pengguna
     */
    public function me(Request $request): JsonResponse
    {
        return response()->json($this->userPayload($request->user()));
    }

    /**
     * Memperbarui nama, telepon, dan preferensi bahasa milik pengguna sendiri.
     * `PUT /api/v1/auth/profile` (tidak pernah membaca role, email, atau is_active).
     *
     * @param  Request  $request  Payload `{ name, phone, locale }`
     * @return JsonResponse Profil terbaru pengguna
     */
    public function updateProfile(Request $request): JsonResponse
    {
        // [Tahap 1] Validasi hanya tiga kolom profil yang boleh diubah sendiri
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50', 'regex:/^[0-9+()\-.\s]{5,50}$/'],
            'locale' => ['nullable', Rule::in(['en', 'id'])],
        ]);

        // [Tahap 2] Simpan perubahan dan catat selisih field ke log auth bila berubah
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
     * Mengganti password pengguna saat ini, menghapus status `must_change_password`,
     * serta mencabut seluruh sesi perangkat lain kecuali token saat ini.
     * `POST /api/v1/auth/change-password` — `{ currentPassword, newPassword }`.
     *
     * @param  Request  $request  Payload `{ currentPassword, newPassword }`
     * @return Response|JsonResponse 204 No Content atau 429/422
     *
     * @throws ValidationException Jika password saat ini salah
     */
    public function changePassword(Request $request): Response|JsonResponse
    {
        // [Tahap 1] Periksa rate limiter percobaan ganti password per user ID
        $user = $request->user();
        $throttleKey = 'password-change:'.$user->id;

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            return response()->json([
                'message' => 'Too many attempts. Please try again in '.RateLimiter::availableIn($throttleKey).' seconds.',
            ], 429);
        }

        // [Tahap 2] Validasi aturan password baru dan verifikasi password lama
        $data = $request->validate([
            'currentPassword' => ['required', 'string'],
            'newPassword' => ['required', 'string', 'different:currentPassword', PasswordRule::defaults()],
        ]);

        if (! Hash::check($data['currentPassword'], $user->password)) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages(['currentPassword' => ['Current password is incorrect.']]);
        }

        RateLimiter::clear($throttleKey);

        // [Tahap 3] Simpan password baru, cabut sesi lain, dan catat audit
        $user->forceFill([
            'password' => $data['newPassword'], // hashed by the model cast
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();

        $this->revokeTokens($user, (string) $user->token()->id, 'password_changed');
        Audit::record(Audit::AUTH, 'password_changed', 'Changed own password', $user, [], $user);

        return response()->noContent();
    }

    // ============================================================================
    // 3. HELPER PAYLOAD, SESI & DISPATCH TOKEN INTERNAL (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Menyusun payload profil pengguna dan daftar kapabilitas efektifnya.
     *
     * @param  User  $user  Akun pengguna
     * @return array<string, mixed> Payload profil camelCase untuk SPA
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

    /**
     * Membuka baris `AuthSession` baru untuk mencatat perangkat, IP, dan lokasi login.
     *
     * @param  Request  $request  Payload HTTP login
     * @param  User  $user  Akun pengguna
     * @param  string|null  $tokenId  ID access token Passport baru
     */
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
     * Menerbitkan token melalui sub-request internal ke `/oauth/token` Passport
     * agar `client_id` dan `client_secret` tidak pernah keluar dari server.
     *
     * @param  array<string, mixed>  $params  Parameter OAuth2 token request
     * @return array<string, mixed>|null Respons token Passport atau null jika gagal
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
