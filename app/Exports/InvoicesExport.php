<?php

namespace App\Exports;

use App\Models\Invoice;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class InvoicesExport implements FromCollection, WithHeadings, WithMapping
{
    public function collection()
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
            'Lines (Category: Amount)'
        ];
    }

    public function map($invoice): array
    {
        $linesStr = $invoice->lines->map(function($line) {
            return $line->description . ' (' . ($line->category->name ?? 'Uncategorized') . '): ' . $line->amount;
        })->implode(', ');

        return [
            $invoice->invoice_number,
            $invoice->status,
            $invoice->currency,
            $invoice->total,
            $invoice->client ? $invoice->client->name : $invoice->billed_to,
            $linesStr
        ];
    }
}
