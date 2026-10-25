<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * Reads one invoice sheet of a PT. AST invoice workbook (the layout of the files in
 * Agency/sample-invoice): a "To :" / "Attn :" header in columns A–B, Invoice No. / Date /
 * Subject in C–D, then a No | Date | Description | Amount table that ends at GRAND TOTAL.
 *
 * Every row with an amount in column D becomes one line, its description built from the
 * rows around it exactly as written:
 *   - a numbered row (column A) opens an item, a dated row (column B) opens a sub-line;
 *   - text rows before the amount belong to that line, text rows after it ("after disc.
 *     5%", notes) to the line just written;
 *   - a numbered row with neither amount nor date is a heading ("Hotel Accomodation at …
 *     for :", "TOWING JOB") and is put in front of each of its sub-lines;
 *   - the row date, when there is one, opens the description as "[dd.mm.yyyy]".
 * The lines must add up to the sheet's GRAND TOTAL at two decimals, or reading fails.
 */
class SampleInvoiceReader
{
    /**
     * @return array{
     *     client: array{name: string, address: ?string, contact_name: ?string, contact_phone: ?string},
     *     vessel: ?string, invoice_number: ?string, invoice_date: ?string, currency: ?string,
     *     grand_total: float, lines: list<array{description: string, amount: float}>
     * }
     */
    public function read(string $path, string $sheetName): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $sheet = $reader->load($path)->getSheetByName($sheetName)
            ?? throw new RuntimeException("Sheet \"{$sheetName}\" not found in ".basename($path).'.');

        $rows = $this->rows($sheet);
        $tableStart = $this->findRow($rows, fn ($r) => $r['A'] === 'No' && $r['C'] === 'Description')
            ?? throw new RuntimeException('No "No | Date | Description | Amount" table header found.');

        $header = $this->header(array_slice($rows, 0, $tableStart));
        [$lines, $grandTotal, $currency] = $this->lines(array_slice($rows, $tableStart + 1));

        $sum = round(array_sum(array_map(fn ($l) => round($l['amount'], 2), $lines)), 2);
        if ($sum !== round($grandTotal, 2)) {
            throw new RuntimeException(sprintf('Lines add up to %.2f but GRAND TOTAL is %.2f.', $sum, $grandTotal));
        }

        return [...$header, 'currency' => $currency, 'grand_total' => $grandTotal, 'lines' => $lines];
    }

    /**
     * Non-empty rows as ['A' => …, 'B' => …, 'C' => …, 'D' => …], strings trimmed.
     *
     * @return list<array{A: mixed, B: mixed, C: mixed, D: mixed}>
     */
    private function rows(Worksheet $sheet): array
    {
        $rows = [];
        foreach ($sheet->getRowIterator() as $row) {
            $r = $row->getRowIndex();
            $cells = [];
            foreach (['A', 'B', 'C', 'D'] as $col) {
                $v = $sheet->getCell("{$col}{$r}")->getCalculatedValue();
                $cells[$col] = is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
            }
            if (array_filter($cells, fn ($v) => $v !== null) !== []) {
                $rows[] = $cells;
            }
        }

        return $rows;
    }

    private function findRow(array $rows, callable $match): ?int
    {
        foreach ($rows as $i => $row) {
            if ($match($row)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @return array{client: array{name: string, address: ?string, contact_name: ?string, contact_phone: ?string},
     *     vessel: ?string, invoice_number: ?string, invoice_date: ?string}
     */
    private function header(array $rows): array
    {
        $to = $this->findRow($rows, fn ($r) => is_string($r['A']) && str_starts_with($r['A'], 'To'))
            ?? throw new RuntimeException('No "To :" row found.');

        $address = $phones = [];
        $contact = null;
        for ($i = $to + 1; $i < count($rows) && ! is_string($rows[$i]['A']); $i++) {
            $text = (string) $rows[$i]['B'];
            preg_match('/^(Tel|Fax|M\s*:|Phone|HP)/i', $text) ? $phones[] = $text : $address[] = $text;
        }
        if (isset($rows[$i]) && str_starts_with((string) $rows[$i]['A'], 'Attn')) {
            $contact = $rows[$i]['B'];
        }

        $field = function (string $label) use ($rows): ?int {
            return $this->findRow($rows, fn ($r) => is_string($r['C']) && str_starts_with($r['C'], $label));
        };
        $value = fn (?int $i) => $i === null ? null : trim(ltrim((string) $rows[$i]['D'], ': '));

        $subjectRow = $field('Subject');
        $subject = $value($subjectRow);
        for ($i = (int) $subjectRow + 1; $subjectRow !== null && $i < count($rows) && $rows[$i]['C'] === null && is_string($rows[$i]['D']); $i++) {
            $subject .= ' '.$rows[$i]['D'];
        }
        $vessel = $subject === null ? null : trim(preg_replace('/\s*\((In|Out)\)\s*$/i', '', preg_replace('/\s+/', ' ', $subject)));

        $date = $value($field('Date'));

        return [
            'client' => [
                'name' => (string) $rows[$to]['B'],
                'address' => $address === [] ? null : implode("\n", $address),
                'contact_name' => $contact,
                'contact_phone' => $phones === [] ? null : implode(' / ', $phones),
            ],
            'vessel' => $vessel,
            'invoice_number' => $value($field('Invoice No')),
            'invoice_date' => $date === null ? null : Carbon::parse($date)->toDateString(),
        ];
    }

    /**
     * @return array{0: list<array{description: string, amount: float}>, 1: float, 2: ?string}
     */
    private function lines(array $rows): array
    {
        $lines = [];
        $currency = null;
        $heading = null;     // an item heading with no amount of its own, put before its sub-lines
        $block = null;       // the line being collected: ['date' => ?string, 'texts' => list<string>]
        $last = null;        // index of the line just written, for trailing text rows

        foreach ($rows as $row) {
            [$a, $b, $c, $d] = [$row['A'], $row['B'], $row['C'], $row['D']];

            if (is_string($a) && str_starts_with($a, 'GRAND TOTAL')) {
                return [$lines, (float) $d, $currency];
            }
            if ($c === null && is_string($d) && preg_match('/\(\s*([A-Z]{3})\s*\)/', $d, $m)) {
                $currency = $m[1];

                continue;
            }

            $date = $this->date($b);
            $hasAmount = is_int($d) || is_float($d);

            if (is_numeric($a)) {
                $last = null;
                // Neither amount nor date: a heading over sub-lines ("… for :", "TOWING JOB").
                if (! $hasAmount && $date === null) {
                    $heading = $c === null ? null : (string) $c;
                    $block = null;

                    continue;
                }
                $heading = null;
                $block = ['date' => $date, 'texts' => []];
            } elseif ($date !== null) {
                // An item whose text never reached an amount heads the dated sub-lines below it.
                if ($block !== null && $block['texts'] !== []) {
                    $heading = implode("\n", $block['texts']);
                }
                $block = ['date' => $date, 'texts' => []];
                $last = null;
            } elseif ($block === null && ! $hasAmount && $last !== null) {
                if ($c !== null) {
                    $lines[$last]['description'] .= "\n".$c;
                }

                continue;
            }

            $block ??= ['date' => null, 'texts' => []];
            if ($c !== null) {
                $block['texts'][] = (string) $c;
            }

            if (! $hasAmount) {
                continue;
            }

            $texts = $heading === null ? $block['texts'] : [$heading, ...$block['texts']];
            $lines[] = [
                'description' => ($block['date'] !== null ? "[{$block['date']}] " : '').implode("\n", $texts),
                'amount' => (float) $d,
            ];
            $last = array_key_last($lines);
            $block = null;
        }

        throw new RuntimeException('No GRAND TOTAL row found.');
    }

    /** Column B holds dd.mm.yyyy text, occasionally an Excel serial date. */
    private function date(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $value)) {
            return $value;
        }
        if ((is_int($value) || is_float($value)) && $value > 20000) {
            return ExcelDate::excelToDateTimeObject($value)->format('d.m.Y');
        }

        return null;
    }
}
