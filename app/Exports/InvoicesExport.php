<?php

namespace App\Exports;

use App\Models\Invoice;
use App\Support\CsvSafe;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * One row per invoice, newest first like the screen it is exported from, narrowed by the same filters as GET invoices. The
 * lines are one cell. A spreadsheet cell holds 32,767 characters and the largest real invoice has 429 lines, so the cell is cut:
 * a cell beyond the limit is cut by PhpSpreadsheet without a word. Free text goes through CsvSafe, because Excel reads a
 * leading = + - or @ as a formula.
 */
class InvoicesExport implements FromCollection, WithHeadings, WithMapping
{
    /** Below the cell limit, with room for the three dots Str::limit adds and the apostrophe CsvSafe may put in front. */
    private const CELL_LIMIT = 32000;

    /** @param  array<string, mixed>  $filters  already validated (InvoiceController::filterRules) */
    public function __construct(private readonly array $filters = []) {}

    // maatwebsite/excel 4 types this contract (`collection(): Enumerable`, `map(mixed $row): array`); the untyped
    // declarations this class used to have are a fatal "must be compatible" error on PHP 8.x, so the Excel export crashed.
    public function collection(): Enumerable
    {
        return Invoice::query()
            ->filtered($this->filters)
            ->with(['lines.category:id,name', 'jobOrder:id,jo_number,vessel_name,owner_name'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get();
    }

    public function headings(): array
    {
        return [
            'Invoice Number',
            'Type',
            'Status',
            'Currency',
            'Total',
            'Client',
            'Job Order',
            'Vessel',
            'Invoice Date',
            'Due Date',
            'Lines (Category: Amount)',
        ];
    }

    public function map(mixed $invoice): array
    {
        $lines = $invoice->lines
            ->map(fn ($line) => $line->description.' ('.($line->category->name ?? 'Discount').'): '.$line->amount)
            ->implode(', ');

        return [
            $invoice->display_number,
            $invoice->type,
            $invoice->status,
            $invoice->currency,
            $invoice->total,
            CsvSafe::cell($invoice->billed_to),
            $invoice->jobOrder?->jo_number,
            CsvSafe::cell($invoice->jobOrder?->vessel_name),
            $invoice->invoice_date?->format('Y-m-d'),
            $invoice->due_date?->format('Y-m-d'),
            CsvSafe::cell(Str::limit($lines, self::CELL_LIMIT)),
        ];
    }
}
