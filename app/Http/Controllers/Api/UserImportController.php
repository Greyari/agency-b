<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\UserImporter;
use App\Support\SpreadsheetRows;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserImportController extends Controller
{
    /** GET /users/import/template — the header row and one example per role. */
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
     * POST /users/import (multipart: file, dry_run). dry_run=1 validates and previews; dry_run=0 creates the valid rows.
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
