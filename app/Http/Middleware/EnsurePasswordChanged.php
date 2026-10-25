<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A temporary password (batch reset, import) is good for exactly one thing: choosing a real one. Until then every
 * API call except /auth/* answers 403 `password_change_required`, which the SPA turns into a forced change dialog.
 * Enforced here and not only in the UI: a temporary password must not open the data to anyone calling the API directly.
 */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            return response()->json([
                'message' => 'You must choose a new password before continuing.',
                'code' => 'password_change_required',
            ], 403);
        }

        return $next($request);
    }
}
