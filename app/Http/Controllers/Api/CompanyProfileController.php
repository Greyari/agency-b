<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CompanyProfile;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ============================================================================
 * Class CompanyProfileController
 * ============================================================================
 * Deskripsi: Controller pembacaan dan pembaruan profil perusahaan yang dicetak
 *            pada header invoice. Semua role terautentikasi dapat membaca;
 *            pembaruan memerlukan kapabilitas `settings.billing`. Perubahan tidak
 *            mengubah invoice terbit karena PDF membaca `issue_snapshot`.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `show()`   : Mengembalikan seluruh field profil perusahaan.
 * 2. `update()` : Memvalidasi field terkirim (parsial, bersih dari NUL/UTF-8 rusak),
 *                 menyimpan melalui `CompanyProfile::put()`, dan mencatat audit admin.
 * ============================================================================
 */
class CompanyProfileController extends Controller
{
    // ============================================================================
    // 1. KONSTANTA & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** PostgreSQL menolak byte NUL pada text dan UTF-8 tidak valid; flag `u` menegakkannya di validasi. */
    private const CLEAN_TEXT = 'regex:/^[^\x00]*$/u';

    /**
     * Inisialisasi controller dengan layanan profil perusahaan.
     *
     * @param  CompanyProfile  $profile  Layanan penyimpanan profil perusahaan
     */
    public function __construct(private readonly CompanyProfile $profile) {}

    // ============================================================================
    // 2. ENDPOINT PROFIL PERUSAHAAN (HTTP HANDLERS)
    // ============================================================================

    /**
     * Menampilkan profil perusahaan saat ini.
     *
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->profile->get()]);
    }

    /**
     * Memperbarui profil perusahaan secara parsial dan mencatat diff perubahan ke audit admin.
     *
     * @param  Request  $request  Payload parsial field profil
     * @return JsonResponse Respons JSON `{ data: ... }` terbaru
     */
    public function update(Request $request): JsonResponse
    {
        // [Tahap 1] Validasi hanya field resmi yang dikirimkan oleh klien
        $rules = [
            'name' => ['nullable', 'string', 'max:255', self::CLEAN_TEXT],
            'tagline' => ['nullable', 'string', 'max:255', self::CLEAN_TEXT],
            'address' => ['nullable', 'string', 'max:1000', self::CLEAN_TEXT],
            'npwp' => ['nullable', 'string', 'max:32', self::CLEAN_TEXT],
            'phone' => ['nullable', 'string', 'max:64', self::CLEAN_TEXT],
            'fax' => ['nullable', 'string', 'max:64', self::CLEAN_TEXT],
            'email' => ['nullable', 'string', 'email', 'max:255', self::CLEAN_TEXT],
            'website' => ['nullable', 'string', 'max:255', self::CLEAN_TEXT],
        ];

        $sent = array_intersect_key($rules, $request->all());
        $data = $sent === [] ? [] : $request->validate($sent);

        // [Tahap 2] Simpan perubahan dan catat ke log audit admin bila ada selisih
        $pairs = $this->profile->put($data, $request->user()?->email);

        if ($pairs !== []) {
            Audit::record(Audit::ADMIN, 'settings.company_profile_changed', 'Changed the company profile', null, ['changes' => $pairs], $request->user());
        }

        return response()->json(['data' => $this->profile->get()]);
    }
}
