<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PermissionRegistry;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The role × capability matrix (roles.manage). Reading it needs no more than seeing who may do what; changing it
 * is audited with exactly which grants were added and removed.
 */
class PermissionController extends Controller
{
    public function index(PermissionRegistry $permissions): JsonResponse
    {
        return response()->json($permissions->describe());
    }

    public function update(Request $request, PermissionRegistry $permissions): JsonResponse
    {
        $request->validate(['permissions' => ['required', 'array']]);

        $changes = $permissions->update($request->input('permissions'), $request->user()->email);

        if ($changes !== []) {
            Audit::record(Audit::ADMIN, 'permissions.updated', 'Changed the role permission matrix', null, ['changes' => $changes], $request->user());
        }

        return response()->json($permissions->describe());
    }
}
