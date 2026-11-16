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
 * The PDF of one invoice, rendered inside the request (no queue): a line count is capped at 500 (Invoice::MAX_LINES), and the
 * largest real invoice, 429 lines, takes 2 to 4 seconds and about 100 MB. Static Web Apps cuts a request at 45 s and the
 * container holds 512 MB.
 *
 * What is printed depends on the status. An issued invoice (sent, paid, or a void version) reads `issue_snapshot` and its frozen
 * lines, so what the client received never changes. A draft reads live data and says DRAFT. Nothing from the job sheet's cost
 * side is ever read here: a PDF is for the client.
 *
 * The font is DejaVu Sans, with subsetting: without it the file is 860 to 925 KB instead of about 90. DejaVu covers Latin, Greek
 * and Cyrillic; Chinese, Japanese and Korean print as empty boxes, without an error, and no such font is added (it would be 8 MB
 * per weight in the image). Remote files and scripts are off.
 */
final class InvoicePdf
{
    private const TYPES = ['pre_departure' => 'Pre-Departure', 'additional' => 'Additional'];

    public function __construct(private readonly CompanyProfile $profile) {}

    /** The rendered HTML: what tests read, since dompdf compresses its text. */
    public function html(Invoice $invoice): string
    {
        return view('pdf.invoice', $this->data($invoice))->render();
    }

    /** The display number with every slash made a dash (a slash is not allowed in a file name), or `invoice-draft-{id}` before it has one. */
    public function fileName(Invoice $invoice): string
    {
        return $invoice->display_number !== null
            ? str_replace(['/', '\\'], '-', $invoice->display_number).'.pdf'
            : 'invoice-draft-'.substr((string) $invoice->id, 0, 8).'.pdf';
    }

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
     * Everything the template prints.
     *
     * @return array<string, mixed>
     */
    public function data(Invoice $invoice): array
    {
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

    /**
     * Quantity and unit price are printed only when they multiply to the amount: a 50% term or a cost-plus line would otherwise
     * show two numbers that do not give the third. Amounts always keep their two decimals and thousands separators, IDR too.
     *
     * @return list<array{no: int, description: string, qty: ?string, unit_price: ?string, amount: string}>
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

    /** 2.000 reads 2 and 1.500 reads 1.5. */
    private function quantity(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }

    private function date(mixed $value): ?string
    {
        return blank($value) ? null : Carbon::parse($value)->format('d M Y');
    }
}
