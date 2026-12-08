<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\Invoice;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Brick\Math\BigDecimal;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * ============================================================================
 * Class InvoicePdf
 * ============================================================================
 * Deskripsi: Renderer PDF dokumen invoice menggunakan DomPDF (inline per request,
 *            dibatasi maks 500 baris pada `Invoice::MAX_LINES`). Invoice terbit
 *            (`sent`, `paid`, `void`) membaca `issue_snapshot` beku; `draft` membaca
 *            data live dengan watermark `DRAFT`. Tidak pernah membaca sisi biaya (`cost`).
 *
 * ALUR KERJA (PDF RENDERING FLOW):
 * 1. `data()`     : Mengumpulkan data perusahaan, klien, job order, bank (dari snapshot
 *                   atau live untuk draft), baris terformat, dan total tagihan.
 * 2. `html()`     : Merender Blade view `pdf.invoice` untuk PDF dan assertion pengujian.
 * 3. `download()` : Mengompilasi PDF A4 dengan subsetting font DejaVu Sans tanpa akses remote.
 * ============================================================================
 */
final class InvoicePdf
{
    // ============================================================================
    // 1. KONSTANTA & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Peta label jenis invoice yang dicetak pada dokumen PDF. */
    private const TYPES = ['pre_departure' => 'Pre-Departure', 'additional' => 'Additional'];

    /**
     * Inisialisasi layanan PDF invoice.
     *
     * @param  CompanyProfile  $profile  Layanan profil perusahaan untuk draft
     */
    public function __construct(private readonly CompanyProfile $profile) {}

    // ============================================================================
    // 2. RENDER HTML, NAMA FILE & UNDUHAN PDF (PUBLIC API)
    // ============================================================================

    /**
     * Merender HTML dokumen invoice (dipakai oleh DomPDF maupun test suite).
     *
     * @param  Invoice  $invoice  Model invoice target
     * @return string String HTML lengkap
     */
    public function html(Invoice $invoice): string
    {
        return view('pdf.invoice', $this->data($invoice))->render();
    }

    /**
     * Menghasilkan nama file unduhan PDF yang aman (mengganti `/` dengan `-`).
     *
     * @param  Invoice  $invoice  Model invoice target
     * @return string Nama berkas PDF (mis. `0001-AST.INV-IV-2026.pdf`)
     */
    public function fileName(Invoice $invoice): string
    {
        return $invoice->display_number !== null
            ? str_replace(['/', '\\'], '-', $invoice->display_number).'.pdf'
            : 'invoice-draft-'.substr((string) $invoice->id, 0, 8).'.pdf';
    }

    /**
     * Mengompilasi dan mengembalikan respons unduhan PDF A4 (remote & JS dinonaktifkan).
     *
     * @param  Invoice  $invoice  Model invoice target
     * @return Response Respons HTTP berkas PDF
     */
    public function download(Invoice $invoice): Response
    {
        return Pdf::loadHTML($this->html($invoice))
            ->setPaper('a4')
            ->setOption('isFontSubsettingEnabled', true)
            ->setOption('isRemoteEnabled', false)
            ->setOption('isJavascriptEnabled', false)
            ->download($this->fileName($invoice));
    }

    /**
     * Menyusun seluruh data view untuk template cetak invoice.
     *
     * @param  Invoice  $invoice  Model invoice target
     * @return array<string, mixed> Data terstruktur untuk Blade `pdf.invoice`
     */
    public function data(Invoice $invoice): array
    {
        // [Tahap 1] Muat relasi dasar dan tentukan sumber data (issue_snapshot vs live draft)
        $invoice->loadMissing(['jobOrder', 'lines']);
        $snapshot = $invoice->issue_snapshot;

        if ($snapshot !== null) {
            $company = $snapshot['company'] ?? [];
            $client = $snapshot['client'] ?? [];
            $job = $snapshot['job_order'] ?? [];
            $bank = $snapshot['bank'] ?? null;
        } else {
            $jobOrder = $invoice->jobOrder;
            $company = $this->profile->get();
            $client = InvoiceSnapshot::client($jobOrder, $jobOrder->client()->withTrashed()->first());
            $job = InvoiceSnapshot::jobOrder($jobOrder, $jobOrder->vessel()->withTrashed()->first());
            $account = BankAccount::where('currency', $invoice->currency)->where('is_default', true)->where('is_active', true)->first();
            $bank = $account === null ? null : InvoiceSnapshot::bank($account);
        }

        // [Tahap 2] Tentukan penanda status dokumen (VOID / DRAFT / resmi) dan format view
        $isVoid = $invoice->status === 'void';
        $isDraft = $invoice->status === 'draft';

        return [
            'mark' => $isVoid ? 'VOID' : ($isDraft ? 'DRAFT' : null),
            'statusLine' => $isVoid ? 'VOID: '.$invoice->void_reason : ($isDraft ? 'Not issued' : null),
            'company' => array_filter($company, 'filled'),
            'number' => $invoice->display_number ?? 'Draft',
            'type' => self::TYPES[$invoice->type] ?? $invoice->type,
            'revisionLine' => $invoice->revision > 0 ? "Revision {$invoice->revision} of {$invoice->invoice_number}" : null,
            'date' => $this->date($invoice->invoice_date),
            'dueDate' => $this->date($invoice->due_date),
            'client' => $client,
            'job' => [...$job, 'eta' => $this->date($job['eta'] ?? null), 'etd' => $this->date($job['etd'] ?? null)],
            'lines' => $this->lines($invoice),
            'currency' => $invoice->currency,
            'total' => Money::display(Money::sum($invoice->lines->pluck('amount'))),
            'bank' => $bank,
            'notes' => $invoice->notes,
        ];
    }

    // ============================================================================
    // 3. HELPER FORMAT BARIS & TANGGAL (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memformat baris invoice untuk cetakan PDF. Qty dan harga satuan hanya dicetak
     * apabila hasil perkaliannya tepat sama dengan `amount` (menghindari kebingungan pada
     * termin persen atau item cost-plus).
     *
     * @param  Invoice  $invoice  Invoice target
     * @return list<array{no: int, description: string, qty: ?string, unit_price: ?string, amount: string}> Baris PDF terformat
     */
    private function lines(Invoice $invoice): array
    {
        $rows = [];

        foreach ($invoice->lines->values() as $index => $line) {
            $multiplies = $line->qty !== null && $line->unit_price !== null
                && Money::of(BigDecimal::of((string) $line->qty)->multipliedBy((string) $line->unit_price))
                    ->isEqualTo(Money::of($line->amount));

            $rows[] = [
                'no' => $index + 1,
                'description' => $line->description,
                'qty' => $multiplies ? $this->quantity((string) $line->qty) : null,
                'unit_price' => $multiplies ? Money::display((string) $line->unit_price) : null,
                'amount' => Money::display($line->amount),
            ];
        }

        return $rows;
    }

    /**
     * Menghapus nol trailing di belakang koma pada kuantitas (`2.000` -> `2`, `1.500` -> `1.5`).
     *
     * @param  string  $qty  String angka kuantitas
     * @return string Kuantitas ringkas
     */
    private function quantity(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }

    /**
     * Memformat tanggal dokumen ke format `d M Y` atau `null` bila kosong.
     *
     * @param  mixed  $value  Tanggal mentah
     * @return string|null Tanggal terformat atau `null`
     */
    private function date(mixed $value): ?string
    {
        return blank($value) ? null : Carbon::parse($value)->format('d M Y');
    }
}
