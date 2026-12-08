<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\UserImporter;
use App\Support\SpreadsheetRows;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ============================================================================
 * Class UserImportController
 * ============================================================================
 * Deskripsi: Controller unduhan templat CSV dan unggahan impor massal akun
 *            operator (`POST /users/import`) dengan dukungan pratinjau (`dry_run`).
 *
 * ALUR KERJA (IMPORT FLOW):
 * 1. `template()` : Mengalirkan templat CSV ber-BOM UTF-8 berisi baris contoh per role.
 * 2. `store()`    : Memvalidasi file (`csv, txt, xlsx, xls`, maks 2 MB), mengurai
 *                   baris via `SpreadsheetRows::read()`, lalu menjalankan `UserImporter`.
 * ============================================================================
 */
class UserImportController extends Controller
{
    /**
     * Mengunduh berkas templat CSV impor pengguna beserta satu contoh per role valid.
     * `GET /users/import/template`.
     *
     * @return StreamedResponse Stream unduhan `users-import-template.csv`
     */
    public function template(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['name', 'email', 'role', 'phone'], ',', '"', '\\');

            // One row per valid role, so the accepted values are visible; delete them before importing real people.
            foreach (User::ROLES as $role) {
                fputcsv($out, ["Example {$role}", strtolower($role).'.example@example.com', $role, '+62 778 000000'], ',', '"', '\\');
            }

            fclose($out);
        }, 'users-import-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Memvalidasi/pratinjau (`dry_run = 1`) atau membuat akun dari unggahan spreadsheet (`dry_run = 0`).
     * `POST /users/import` (multipart: `file`, `dry_run`).
     *
     * @param  Request  $request  Request multipart berisi file & flag `dry_run`
     * @param  UserImporter  $importer  Layanan parser/validator/pembuat akun impor
     * @return JsonResponse Ringkasan dan hasil validasi/pembuatan per baris
     */
    public function store(Request $request, UserImporter $importer): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls', 'max:2048'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $sheet = SpreadsheetRows::read($request->file('file'));

        return response()->json($importer->run($sheet, $request->boolean('dry_run'), $request->user()));
    }
}
