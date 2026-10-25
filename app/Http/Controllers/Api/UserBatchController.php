<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\UserAdmin;
use App\Services\UserBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserBatchController extends Controller
{
    /**
     * POST /users/batch
     *   { action, ids: [..] }                                   explicit selection (the checked rows)
     *   { action, selection: { all: true, filters: {...} } }    every account matching the list filters
     *   + role (set_role), dry_run (preview only: same verdicts, nothing written)
     */
    public function store(Request $request, UserBatch $batch, UserAdmin $admin): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(UserBatch::ACTIONS)],
            'ids' => ['required_without:selection', 'array', 'min:1', 'max:'.UserAdmin::MAX_ROWS],
            'ids.*' => ['integer'],
            'selection' => ['required_without:ids', 'array'],
            'selection.all' => ['required_with:selection', 'boolean'],
            ...UserAdmin::filterRules('selection.filters.'),
            'role' => ['required_if:action,set_role', 'nullable', Rule::in(User::ROLES)],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $ids = isset($data['ids']) ? array_map('intval', $data['ids']) : $this->idsFromSelection($request, $admin);

        return response()->json($batch->run($request->user(), $data['action'], array_values(array_unique($ids)), $data['role'] ?? null, $request->boolean('dry_run')));
    }

    /** @return list<int> */
    private function idsFromSelection(Request $request, UserAdmin $admin): array
    {
        $filters = array_filter((array) $request->input('selection.filters', []), fn ($v) => filled($v));
        $ids = $admin->query($filters)->limit(UserAdmin::MAX_ROWS + 1)->pluck('id')->all();

        if (count($ids) > UserAdmin::MAX_ROWS) {
            throw ValidationException::withMessages(['selection' => ['More than '.UserAdmin::MAX_ROWS.' accounts match. Narrow the filters and try again.']]);
        }

        return array_map('intval', $ids);
    }
}
