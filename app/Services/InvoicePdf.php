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

    /** Peta label mata uang untuk blok informasi bank pada PDF AST. */
    private const CURRENCY_NAMES = [
        'USD' => 'USD ( United States Dollar )',
        'SGD' => 'SGD ( Singapore Dollar )',
        'IDR' => 'IDR ( Indonesia Rupiah )',
    ];

    /** Catatan standar 5 poin sesuai dokumen tagihan resmi PT. AST. */
    private const ADDITIONAL_INFO = [
        'If vessel delay to depart from the date of port dues that we charges on above proforma invoice/invoice, there will be additional cost for port dues which will be counted until vessel departure',
        'Assist tug cost on above invoice is estimation only. The price may changes and amount would be charges to the Owner based on paid receipt we get from BP Batam.',
        'Other cost (if any) will be send on the final/separate invoice',
        'Port clearance valid for 24 hours only since the date of issued',
        'For re-apply port clearance (if vessel cancel to depart and previous port clearance has been expired) will rise the cost of outward clearance',
    ];

    /** Cache data URI logo agar tidak membaca disk berulang dalam satu proses. */
    private static ?string $logoUriCache = null;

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
        if ($invoice->type === 'proforma') {
            $suffix = $invoice->revision > 0 ? "-R{$invoice->revision}" : '';

            return 'proforma-'.substr((string) $invoice->id, 0, 8).$suffix.'.pdf';
        }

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
        // [Tahap 1] Muat relasi dasar (termasuk tanggal layanan item & catatan pembayaran) & sumber snapshot
        $invoice->loadMissing(['jobOrder', 'lines.item:id,service_date', 'payments']);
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

        // [Tahap 2] Hitung subtotal, potongan uang muka, total netto, terbilang, serta metadata AST
        $isProforma = $invoice->type === 'proforma';
        $isVoid = $invoice->status === 'void';
        $isDraft = $invoice->status === 'draft';
        $subtotal = Money::sum($invoice->lines->pluck('amount'));
        $advance = (! $isProforma && $invoice->advance_deduction !== null) ? Money::of($invoice->advance_deduction) : BigDecimal::zero();
        $netTotal = $subtotal->minus($advance);
        $paid = Money::sum($invoice->payments->pluck('amount'));
        $balance = $netTotal->minus($paid);
        $hasPartialPayments = $paid->isPositive() && $balance->isPositive();
        $currency = $invoice->currency;
        [$rows, $lineMeta] = $this->linesAndMeta($invoice);

        return [
            'logo' => $this->logoDataUri(),
            'isProforma' => $isProforma,
            'docTitle' => $isProforma ? 'PROFORMA INVOICE' : 'INVOICE',
            'mark' => $isVoid ? 'VOID' : ($isDraft ? 'DRAFT' : null),
            'statusLine' => $isVoid ? 'VOID: '.$invoice->void_reason : ($isDraft ? 'Not issued' : null),
            'company' => array_filter($company, 'filled'),
            'number' => $invoice->display_number ?? ($isProforma ? 'Proforma' : 'Draft'),
            'revisionLine' => $invoice->revision > 0 && $invoice->invoice_number !== null ? "Revision {$invoice->revision} of {$invoice->invoice_number}" : null,
            'date' => $this->ordinalDate($invoice->invoice_date),
            'subject' => $job['subject'] ?? $job['vessel_name'] ?? null,
            'client' => $client,
            'lines' => $rows,
            'lineMeta' => $lineMeta,
            'currency' => $currency,
            'subtotal' => Money::display($subtotal),
            'advanceDeduction' => $advance->isPositive() ? Money::display($advance) : null,
            'paidAmount' => $hasPartialPayments ? Money::display($paid) : null,
            'balanceDue' => $hasPartialPayments ? Money::display($balance) : null,
            'total' => Money::display($netTotal),
            'totalWords' => Money::toWords($netTotal, $currency),
            'bank' => $bank,
            'bankLocation' => $this->bankLocation($bank),
            'bankCurrencyLabel' => self::CURRENCY_NAMES[$bank['currency'] ?? $currency] ?? ($bank['currency'] ?? $currency),
            'notes' => $invoice->notes,
            'additionalInfo' => self::ADDITIONAL_INFO,
        ];
    }

    // ============================================================================
    // 3. HELPER FORMAT BARIS, LOGO & TANGGAL (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memformat baris invoice ke struktur 4 kolom resmi AST (`No | Date | Description | Amount`)
     * serta menyusun metadata hierarki terpisah (`lineMeta`) agar baris utama tetap kompatibel.
     *
     * @param  Invoice  $invoice  Invoice target
     * @return array{0: list<array{no: int|string, date: string, description: string, amount: string}>, 1: list<array<string, mixed>>}
     */
    private function linesAndMeta(Invoice $invoice): array
    {
        $rows = [];
        $meta = [];
        $seq = 0;

        foreach ($invoice->lines->values() as $line) {
            $kind = $line->line_kind ?? 'item';
            $isUnnumbered = in_array($kind, ['group_header', 'note', 'sub_item', 'handling_fee'], true);
            $serviceDate = $line->service_date ?? ($line->job_order_item_id !== null ? $line->item?->service_date : null);

            $rows[] = [
                'no' => $isUnnumbered ? '' : ++$seq,
                'date' => $serviceDate !== null ? $serviceDate->format('d.m.Y') : '',
                'description' => $line->description,
                'amount' => Money::display($line->amount),
            ];

            $meta[] = [
                'line_kind' => $kind,
                'crew_name' => $line->crew_name,
                'formula_text' => $line->formula_text,
                'discount_pct' => $line->discount_pct,
            ];
        }

        return [$rows, $meta];
    }

    /**
     * Menggabungkan cabang dan negara bank secara bersih tanpa duplikasi teks.
     *
     * @param  array<string, mixed>|null  $bank
     */
    private function bankLocation(?array $bank): ?string
    {
        if ($bank === null) {
            return null;
        }

        $branch = filled($bank['branch'] ?? null) ? trim((string) $bank['branch']) : null;
        $location = filled($bank['location'] ?? null) ? trim((string) $bank['location']) : null;

        if ($branch !== null && $location !== null) {
            return str_contains(strtolower($branch), strtolower($location)) ? $branch : "{$branch}, {$location}";
        }

        return $branch ?? $location;
    }

    /**
     * Memformat tanggal ke format ordinal Inggris bergaya dokumen AST (`14th Aug 2026`).
     *
     * @param  mixed  $value  Tanggal mentah
     * @return string|null Tanggal terformat atau `null`
     */
    private function ordinalDate(mixed $value): ?string
    {
        return blank($value) ? null : Carbon::parse($value)->format('dS M Y');
    }

    /**
     * Membaca berkas logo AST lokal sebagai base64 data URI agar kompatibel dengan DomPDF `isRemoteEnabled=false`.
     */
    private function logoDataUri(): ?string
    {
        if (self::$logoUriCache !== null) {
            return self::$logoUriCache;
        }

        $path = public_path('images/ast-logo.png');

        if (! is_file($path)) {
            return null;
        }

        $bytes = file_get_contents($path);

        return $bytes === false ? null : (self::$logoUriCache = 'data:image/png;base64,'.base64_encode($bytes));
    }
}
