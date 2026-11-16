<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CompanyProfile;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The company printed at the top of every invoice. Every signed-in role reads it; writing needs `settings.billing`. Issuing freezes
 * a copy on the invoice, so a change here never rewrites an invoice that has gone out.
 */
class CompanyProfileController extends Controller
{
    /** PostgreSQL refuses a NUL byte in text and invalid UTF-8 in any string; the `u` flag makes the second one fail here too. */
    private const CLEAN_TEXT = 'regex:/^[^\x00]*$/u';

    public function __construct(private readonly CompanyProfile $profile) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->profile->get()]);
    }

    /** Partial: a field that is not sent keeps its value, and '' or null clears it. Keys that are not fields are ignored. */
    public function update(Request $request): JsonResponse
    {
        $rules = [
            'name' => ['nullable', 'string', 'max:255', self::CLEAN_TEXT],
            'address' => ['nullable', 'string', 'max:1000', self::CLEAN_TEXT],
            'npwp' => ['nullable', 'string', 'max:32', self::CLEAN_TEXT],
            'phone' => ['nullable', 'string', 'max:64', self::CLEAN_TEXT],
            'email' => ['nullable', 'string', 'email', 'max:255', self::CLEAN_TEXT],
        ];

        $sent = array_intersect_key($rules, $request->all());
        $data = $sent === [] ? [] : $request->validate($sent);

        $pairs = $this->profile->put($data, $request->user()?->email);

        if ($pairs !== []) {
            Audit::record(Audit::ADMIN, 'settings.company_profile_changed', 'Changed the company profile', null, ['changes' => $pairs], $request->user());
        }

        return response()->json(['data' => $this->profile->get()]);
    }
}
