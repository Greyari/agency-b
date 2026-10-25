<?php

namespace App\Http\Controllers\Api;

use App\Concerns\RevokesUserTokens;
use App\Http\Controllers\Controller;
use App\Models\AuthSession;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

/**
 * Active sign-ins. Own sessions under /auth/sessions; an administrator's view of someone else's under
 * /users/{user}/sessions (users.manage), every action there audited in the admin trail.
 */
class SessionController extends Controller
{
    use RevokesUserTokens;

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->listFor($request->user(), $request->user()->token()?->id)]);
    }

    public function destroy(Request $request, string $session): Response
    {
        $row = $request->user()->authSessions()->active()->whereKey($session)->firstOrFail();

        $this->revokeSession($row, 'user');
        Audit::record(Audit::AUTH, 'session.revoked', 'Ended one of own sessions', $request->user(), ['session' => $this->describe($row)], $request->user());

        return response()->noContent();
    }

    public function revokeOthers(Request $request): JsonResponse
    {
        $user = $request->user();
        $count = $this->revokeTokens($user, (string) $user->token()->id, 'user');

        Audit::record(Audit::AUTH, 'sessions.revoked_others', 'Signed out of all other devices', $user, ['count' => $count], $user);

        return response()->json(['revoked' => $count]);
    }

    /* ── administrator view of another user's sessions ─────────────────────────── */

    public function userIndex(Request $request, User $user): JsonResponse
    {
        return response()->json(['data' => $this->listFor($user, $request->user()->token()?->id)]);
    }

    public function userDestroy(Request $request, User $user, string $session): Response
    {
        $row = $user->authSessions()->active()->whereKey($session)->firstOrFail();

        $this->revokeSession($row, 'admin');
        Audit::record(Audit::ADMIN, 'session.revoked', "Ended a session of {$user->email}", $user, ['session' => $this->describe($row)], $request->user());

        return response()->noContent();
    }

    public function userDestroyAll(Request $request, User $user): JsonResponse
    {
        $count = $this->revokeTokens($user, null, 'admin');

        Audit::record(Audit::ADMIN, 'sessions.revoked_all', "Ended all sessions of {$user->email}", $user, ['count' => $count], $request->user());

        return response()->json(['revoked' => $count]);
    }

    /* ── helpers ────────────────────────────────────────────────────────────────── */

    /** @return list<array<string, mixed>> */
    private function listFor(User $user, ?string $currentTokenId): array
    {
        return $user->authSessions()->active()
            ->orderByRaw('CASE WHEN access_token_id = ? THEN 0 ELSE 1 END', [$currentTokenId ?? ''])
            ->orderByDesc('last_active_at')
            ->get()
            ->map(fn (AuthSession $s) => $s->toListItem($currentTokenId))
            ->all();
    }

    private function revokeSession(AuthSession $session, string $reason): void
    {
        if ($session->access_token_id !== null) {
            Token::whereKey($session->access_token_id)->update(['revoked' => true]);
            RefreshToken::where('access_token_id', $session->access_token_id)->update(['revoked' => true]);
        }

        $session->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
    }

    /** What an audit row says about a session (no token id, no raw user agent). @return array<string, mixed> */
    private function describe(AuthSession $session): array
    {
        return $session->only(['id', 'browser', 'platform', 'ip_address', 'location']);
    }
}
