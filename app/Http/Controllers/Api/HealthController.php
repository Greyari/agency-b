<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * GET /api/v1/health: the target of the deploy workflow's health gate.
 *
 * It proves two things /up cannot. That php-fpm reaches the database: the libpq certificate
 * trap and an unresolved Key Vault reference both leave /up green while every real request
 * fails. And which build is answering: the workflow polls through the Static Web Apps origin
 * until `build` equals the commit it pushed, so the old container still serving during the
 * swap cannot pass the gate for the new image.
 *
 * Public on purpose and deliberately terse: a status word and the build id, never the
 * reason a database connection failed.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            report($e);

            return response()->json(['status' => 'database-unavailable', 'build' => config('app.build')], 503);
        }

        return response()->json(['status' => 'ok', 'build' => config('app.build')]);
    }
}
