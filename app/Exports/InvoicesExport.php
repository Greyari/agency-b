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
 * ============================================================================
 * Class InvoicesExport
 * ============================================================================
 * Deskripsi: Definisi ekspor Excel daftar invoice (satu baris per invoice, urut
 *            terbaru) menggunakan filter yang sama dengan `GET /invoices`.
 *            Kolom baris tagihan dipotong aman di bawah batas 32.767 karakter sel
 *            Excel dan teks bebas disanitasi melalui `CsvSafe::cell()`.
 *
 * ALUR KERJA (EXCEL EXPORT FLOW):
 * 1. `collection()` : Mengambil invoice terfilter beserta relasi `lines.category` dan `jobOrder`.
 * 2. `headings()`   : Menentukan judul kolom lembar kerja.
 * 3. `map()`        : Memetakan entitas invoice menjadi baris Excel aman dari formula injection.
 * ============================================================================
 */
class InvoicesExport implements FromCollection, WithHeadings, WithMapping
{
    // ============================================================================
    // 1. KONSTANTA & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Below the cell limit (32,767), with room for Str::limit ellipsis and CsvSafe leading apostrophe. */
    private const CELL_LIMIT = 32000;

    /**
     * Inisialisasi ekspor dengan filter tervalidasi.
     *
     * @param  array<string, mixed>  $filters  Filter tervalidasi (`InvoiceController::filterRules`)
     */
    public function __construct(private readonly array $filters = []) {}

    // ============================================================================
    // 2. IMPLEMENTASI KONTRAK MAATWEBSITE EXCEL (EXPORT HOOKS)
    // ============================================================================

    // maatwebsite/excel 4 types this contract (`collection(): Enumerable`, `map(mixed $row): array`); the untyped
    // declarations this class used to have are a fatal "must be compatible" error on PHP 8.x, so the Excel export crashed.

    /**
     * Mengambil koleksi invoice terfilter beserta relasi yang dibutuhkan untuk pemetaan.
     *
     * @return Enumerable<int, Invoice> Koleksi invoice urut terbaru
     */
    public function collection(): Enumerable
    {
        return Invoice::query()
            ->filtered($this->filters)
            ->with(['lines.category:id,name', 'jobOrder:id,jo_number,vessel_name,owner_name'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get();
    }

    /**
     * Mengembalikan daftar header kolom spreadsheet.
     *
     * @return list<string> Nama kolom baris pertama
     */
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

    /**
     * Memetakan satu model `Invoice` menjadi baris array spreadsheet yang aman.
     *
     * @param  mixed  $invoice  Model `Invoice`
     * @return list<mixed> Nilai kolom terurut
     */
    public function map(mixed $invoice): array
    {
        // [Tahap 1] Gabungkan rincian baris invoice menjadi ringkasan teks tunggal
        $lines = $invoice->lines
            ->map(fn ($line) => $line->description.' ('.($line->category->name ?? 'Discount').'): '.$line->amount)
            ->implode(', ');

        // [Tahap 2] Sanitasi teks bebas melalui CsvSafe agar aman dari formula injection Excel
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
