<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * ============================================================================
 * Class DocumentNumbers
 * ============================================================================
 * Deskripsi: Alokator nomor urut dokumen tahunan (`document_counters`) dengan
 *            satu baris per `(scope, year)`, misalnya `('job_order', 2026)`.
 *
 * ALUR KERJA (ATOMIC SEQUENCE ALLOCATION):
 * 1. `next()` menjalankan satu statement atomik `INSERT ... ON CONFLICT DO UPDATE ... RETURNING last`
 *    yang aman terhadap race condition dan mengunci baris hingga transaksi pemanggil
 *    selesai (`COMMIT` atau `ROLLBACK` mengembalikan nomor).
 * 2. `yearOf()` mengonversi timestamp ke zona waktu bisnis Batam (`Asia/Jakarta`)
 *    agar batas pergantian tahun pukul 00:00-06:59 WIB akurat.
 * ============================================================================
 */
final class DocumentNumbers
{
    // ============================================================================
    // 1. KONSTANTA ZONA WAKTU & SCOPE DOKUMEN (CONSTANTS)
    // ============================================================================

    /** Tahun bisnis mengikuti zona waktu Batam (`Asia/Jakarta`). */
    public const TIMEZONE = 'Asia/Jakarta';

    /** Scope counter untuk nomor Job Order. */
    public const JOB_ORDER = 'job_order';

    /** Scope counter untuk nomor Invoice. */
    public const INVOICE = 'invoice';

    // ============================================================================
    // 2. ALOKASI NOMOR URUT & HELPER TAHUN (PUBLIC API)
    // ============================================================================

    /**
     * Mengalokasikan nomor urut berikutnya secara atomik untuk `(scope, year)`.
     * Wajib dipanggil di dalam `DB::transaction()` agar rollback mengembalikan nomor.
     *
     * @param  string  $scope  Lingkup dokumen (`DocumentNumbers::JOB_ORDER` / `INVOICE`)
     * @param  int  $year  Tahun bisnis 4 digit
     * @return int Nomor urut berikutnya
     */
    public function next(string $scope, int $year): int
    {
        $now = now()->toDateTimeString();

        $row = DB::connection()->selectFromWriteConnection(
            'INSERT INTO document_counters (scope, year, last, created_at, updated_at) VALUES (?, ?, 1, ?, ?) '
            .'ON CONFLICT (scope, year) DO UPDATE SET last = document_counters.last + 1, updated_at = excluded.updated_at '
            .'RETURNING last',
            [$scope, $year, $now, $now],
        );

        return (int) $row[0]->last;
    }

    /**
     * Menentukan tahun bisnis suatu dokumen dalam zona waktu `Asia/Jakarta`.
     *
     * @param  CarbonInterface  $at  Waktu pencatatan dokumen
     * @return int Tahun kalender pada zona waktu bisnis
     */
    public static function yearOf(CarbonInterface $at): int
    {
        return (int) $at->copy()->setTimezone(self::TIMEZONE)->format('Y');
    }
}
