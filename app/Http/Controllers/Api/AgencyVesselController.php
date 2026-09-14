<?php

namespace App\Http\Controllers\Api;

use App\Models\AgencyVessel;
use Illuminate\Http\Request;

class AgencyVesselController extends ReferenceCrudController
{
    protected string $model = AgencyVessel::class;

    protected function rules(Request $request): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'flag' => ['nullable', 'string', 'max:100'],
            'grt' => ['nullable', 'string', 'max:50'],
            'master_ship_id' => ['nullable', 'uuid'],
            'is_active' => ['boolean'],
        ];
    }

    protected function payload(Request $request): array
    {
        return [
            'master_ship_id' => $request->input('masterShipId') ?: null,
            'is_active' => $request->boolean('isActive', true),
        ];
    }
}
