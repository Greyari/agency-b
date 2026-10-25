<?php

namespace App\Http\Middleware;

use App\Models\AuthSession;
use App\Support\GeoLocator;
use App\Support\UserAgentParser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps auth_sessions honest on every authenticated call:
 *  - stamps last_active_at, at most once a minute so a busy page is not a write storm;
 *  - refuses a token whose session was ended (defence in depth: ending a session also revokes the token);
 *  - adopts a sign-in that predates the sessions feature (its token has no row yet) so it shows up in the list.
 */
class TouchSession
{
    private const STAMP_EVERY_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $tokenId = $request->user()?->token()?->id;

        if (is_string($tokenId) && $tokenId !== '') {
            $this->touch($request, $tokenId);
        }

        return $next($request);
    }

    private function touch(Request $request, string $tokenId): void
    {
        $session = AuthSession::where('access_token_id', $tokenId)->first();

        if ($session === null) {
            $agent = (string) $request->userAgent();
            $device = UserAgentParser::parse($agent);

            AuthSession::create([
                'user_id' => $request->user()->id,
                'access_token_id' => $tokenId,
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr($agent, 0, 500),
                'browser' => $device['browser'],
                'platform' => $device['platform'],
                'location' => GeoLocator::locate($request->ip()),
                'last_active_at' => now(),
            ]);

            return;
        }

        if ($session->revoked_at !== null) {
            abort(401, 'This session has ended.');
        }

        if ($session->last_active_at === null || $session->last_active_at->diffInSeconds(now(), false) >= self::STAMP_EVERY_SECONDS) {
            // Raw update: no model events, no updated_at churn beyond the one column we mean to move.
            AuthSession::whereKey($session->id)->update(['last_active_at' => now()]);
        }
    }
}
