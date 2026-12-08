<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Facades\Excel;

/**
 * ============================================================================
 * Class SpreadsheetRows
 * ============================================================================
 * Deskripsi: Pembaca unggahan spreadsheet (`.csv`, `.txt`, `.xlsx`, `.xls`)
 *            menjadi array baris string dengan kunci nomor baris 1-based sesuai
 *            tampilan program spreadsheet (`header = 1`). Baris kosong dibuang
 *            sambil mempertahankan nomor baris lainnya untuk pelaporan error impor.
 *
 * ALUR KERJA (PARSING FLOW):
 * 1. `read()`         : Memilih parser workbook (`xlsx`/`xls`) atau CSV/TXT lalu membuang baris kosong.
 * 2. `fromCsv()`      : Menghapus BOM UTF-8, mendeteksi pemisah (`,` vs `;`), dan mem-parse CSV.
 * 3. `fromWorkbook()` : Membaca sheet pertama Excel melalui Maatwebsite Excel `ToArray`.
 * ============================================================================
 */
final class SpreadsheetRows
{
    // ============================================================================
    // 1. PEMBACA SPREADSHEET PUBLIK (PUBLIC READER)
    // ============================================================================

    /**
     * Membaca berkas unggahan menjadi baris sel tertrim dengan indeks nomor baris 1-based.
     *
     * @param  UploadedFile  $file  Berkas spreadsheet unggahan
     * @return array<int, list<string>> Peta nomor baris -> daftar nilai sel tertrim
     */
    public static function read(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        $rows = in_array($extension, ['xlsx', 'xls'], true) ? self::fromWorkbook($file) : self::fromCsv((string) file_get_contents($file->getRealPath()));

        return array_filter($rows, fn (array $cells) => array_filter($cells, fn (string $c) => $c !== '') !== []);
    }

    // ============================================================================
    // 2. PARSER CSV & WORKBOOK EXCEL (PRIVATE PARSERS)
    // ============================================================================

    /**
     * Mengurai isi berkas CSV/TSV termasuk deteksi pemisah koma vs titik koma (locale ID).
     *
     * @param  string  $content  Isi mentah berkas CSV
     * @return array<int, list<string>> Baris berindeks 1-based
     */
    private static function fromCsv(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        if (trim($content) === '') {
            return [];
        }

        // Indonesian-locale Excel exports "CSV" with semicolons: take whichever separator the header line uses more.
        $header = strtok($content, "\n") ?: '';
        $delimiter = substr_count($header, ';') > substr_count($header, ',') ? ';' : ',';

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $rows = [];
        $line = 0;

        while (($cells = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
            $line++;
            $rows[$line] = array_map(fn ($c) => trim((string) $c), $cells);
        }

        fclose($stream);

        return $rows;
    }

    /**
     * Mengurai sheet pertama berkas `.xlsx`/`.xls` menggunakan Maatwebsite Excel.
     *
     * @param  UploadedFile  $file  Berkas Excel unggahan
     * @return array<int, list<string>> Baris berindeks 1-based
     */
    private static function fromWorkbook(UploadedFile $file): array
    {
        $import = new class implements ToArray
        {
            public array $sheet = [];

            public function array(array $array): void
            {
                $this->sheet = $array;
            }
        };

        $sheets = Excel::toArray($import, $file);
        $rows = [];

        foreach (($sheets[0] ?? []) as $index => $cells) {
            $rows[$index + 1] = array_map(fn ($c) => trim((string) $c), array_values($cells));
        }

        return $rows;
    }
}
