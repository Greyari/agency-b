<?php

namespace App\Support;

/**
 * ============================================================================
 * Class CsvSafe
 * ============================================================================
 * Deskripsi: Pelindung dari spreadsheet formula injection pada ekspor CSV/XLSX.
 *            Sel yang diawali `=`, `+`, `-`, `@`, `\t`, atau `\r` dapat dieksekusi
 *            sebagai rumus oleh Excel/LibreOffice sehingga diawali tanda petik tunggal.
 * ============================================================================
 */
final class CsvSafe
{
    /**
     * Menambahkan awalan apostrof (`'`) jika nilai string dimulai karakter formula.
     *
     * @param  mixed  $value  Nilai sel mentah
     * @return mixed Nilai sel aman untuk spreadsheet
     */
    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
