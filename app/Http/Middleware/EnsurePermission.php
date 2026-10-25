<?php

namespace App\Http\Middleware;

use App\Services\PermissionRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route guard: `->middleware('can_do:invoices.manage')`. The capability → role mapping is
 * config/permissions.php plus the administrator's saved matrix; see PermissionRegistry.
 */
class EnsurePermission
{
    public function __construct(private readonly PermissionRegistry $permissions) {}

    public function handle(Request $request, Closure $next, string $capability): Response
    {
        $user = $request->user();

        if ($user === null || ! $this->permissions->allows($user->role, $capability)) {
            abort(403, 'You do not have permission to perform this action.');
        }

        return $next($request);
    }
}
