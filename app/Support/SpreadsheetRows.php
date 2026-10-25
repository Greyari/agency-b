<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Reads an uploaded .csv/.txt/.xlsx/.xls into plain rows of strings, keyed by the line number the person sees
 * in their spreadsheet program (header = 1). Empty lines are dropped but keep the numbering of the rest.
 */
final class SpreadsheetRows
{
    /** @return array<int, list<string>> */
    public static function read(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        $rows = in_array($extension, ['xlsx', 'xls'], true) ? self::fromWorkbook($file) : self::fromCsv((string) file_get_contents($file->getRealPath()));

        return array_filter($rows, fn (array $cells) => array_filter($cells, fn (string $c) => $c !== '') !== []);
    }

    /** @return array<int, list<string>> */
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

    /** @return array<int, list<string>> */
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
