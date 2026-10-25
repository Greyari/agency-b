<?php

namespace App\Exports;

use App\Models\Invoice;
use Illuminate\Support\Enumerable;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class InvoicesExport implements FromCollection, WithHeadings, WithMapping
{
    // maatwebsite/excel 4 types this contract (`collection(): Enumerable`, `map(mixed $row): array`); the untyped
    // declarations this class used to have are a fatal "must be compatible" error on PHP 8.x, so the Excel export crashed.
    public function collection(): Enumerable
    {
        return Invoice::with(['lines.category', 'client'])->get();
    }

    public function headings(): array
    {
        return [
            'Invoice Number',
            'Status',
            'Currency',
            'Total',
            'Client',
            'Lines (Category: Amount)',
        ];
    }

    public function map(mixed $invoice): array
    {
        $linesStr = $invoice->lines->map(function ($line) {
            return $line->description.' ('.($line->category->name ?? 'Uncategorized').'): '.$line->amount;
        })->implode(', ');

        return [
            $invoice->invoice_number,
            $invoice->status,
            $invoice->currency,
            $invoice->total,
            $invoice->client ? $invoice->client->name : $invoice->billed_to,
            $linesStr,
        ];
    }
}
