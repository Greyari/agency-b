<?php

namespace App\Http\Controllers\Api;

use App\Models\AgencyVessel;
use App\Models\PortCall;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AgencyVesselController extends ReferenceCrudController
{
    protected string $model = AgencyVessel::class;

    protected function rules(Request $request): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'flag' => ['nullable', 'string', 'max:100'],
            'grt' => ['nullable', 'string', 'max:50'],
            'is_active' => ['boolean'],
        ];
    }

    protected function payload(Request $request): array
    {
        return [
            'is_active' => $request->boolean('isActive', true),
        ];
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $response = parent::update($request, $id);

        // Port calls keep a denormalised vessel_name snapshot for lists — follow a rename,
        // as ClientController does for owner_name.
        $name = AgencyVessel::findOrFail($id)->name;
        PortCall::withTrashed()
            ->where('agency_vessel_id', $id)
            ->where('vessel_name', '!=', $name)
            ->update(['vessel_name' => $name]);

        return $response;
    }

    public function destroy(Request $request, string $id): Response|JsonResponse
    {
        // Deleted port calls count too: they still point at the vessel.
        if (PortCall::withTrashed()->where('agency_vessel_id', $id)->exists()) {
            return response()->json([
                'message' => 'This vessel has port calls; deactivate it instead of deleting.',
            ], 422);
        }

        return parent::destroy($request, $id);
    }
}
