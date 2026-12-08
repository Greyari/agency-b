<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * ============================================================================
 * Class SqlDate
 * ============================================================================
 * Deskripsi: Pembangun ekspresi tanggal SQL lintas driver (`sqlite` pada unit
 *            test dan `pgsql` pada produksi/staging) untuk query laporan.
 * ============================================================================
 */
final class SqlDate
{
    /**
     * Menghasilkan ekspresi SQL format `YYYY-MM` untuk kolom tanggal terpercaya.
     * `$column` harus berupa literal kolom tepercaya, bukan input pengguna.
     *
     * @param  string  $column  Nama kolom tanggal SQL
     * @return string Ekspresi SQL (`STRFTIME` untuk SQLite atau `TO_CHAR` untuk PostgreSQL)
     */
    public static function yearMonth(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "STRFTIME('%Y-%m', {$column})"
            : "TO_CHAR({$column}, 'YYYY-MM')";
    }
}
