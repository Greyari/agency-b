<?php

namespace App\Concerns;

use App\Services\PermissionRegistry;
use Illuminate\Http\Request;

/**
 * Fees, costs and margins are for roles that hold `costs.view`. A controller that returns them asks here and leaves the
 * key out of the JSON for everyone else: a column the SPA merely hides is still in the response.
 */
trait ChecksCostVisibility
{
    protected function canSeeCosts(Request $request): bool
    {
        return app(PermissionRegistry::class)->allows($request->user()?->role, 'costs.view');
    }
}
