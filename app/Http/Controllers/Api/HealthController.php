<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ============================================================================
 * Class HealthController
 * ============================================================================
 * Deskripsi: Endpoint publik `GET /api/v1/health` untuk gerbang deploy CI/CD dan
 *            uptime probe. Membuktikan koneksi database berfungsi dan mengembalikan
 *            SHA build aktif (`config('app.build')`) tanpa membocorkan detail error DB.
 *
 * ALUR KERJA (HEALTH CHECK FLOW):
 * 1. Jalankan query ringan `SELECT 1` ke database.
 * 2. Jika gagal, laporkan ke logger internal dan balas HTTP 503 `database-unavailable`.
 * 3. Jika berhasil, balas HTTP 200 `{ status: 'ok', build }`.
 * ============================================================================
 */
class HealthController extends Controller
{
    /**
     * Memeriksa konektivitas database dan mengembalikan status serta build SHA aktif.
     *
     * @return JsonResponse Respons JSON status kesehatan (`200 OK` atau `503 Service Unavailable`)
     */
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
