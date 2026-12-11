<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * Class InvoiceDrafts
 * ============================================================================
 * Deskripsi: Layanan pembuatan dan pembaruan draft invoice dari job sheet
 *            job order (spec §5.2). Mendukung penagihan sebagian nominal,
 *            persentase, sisa belum tertagih, serta baris diskon negatif.
 *
 * ALUR KERJA (DRAFT AUTHORING FLOW):
 * 1. `create()` : Mengunci baris `JobOrder`, menolak status `lost`, memvalidasi &
 *    menghitung baris via `resolveLines()`, lalu menyimpan draft & barisnya.
 * 2. `update()` : Mengunci baris `Invoice`, memastikan status masih `draft`, lalu
 *    memperbarui header dan menyinkronkan baris tanpa menghasilkan noise audit
 *    pada baris yang tidak berubah (`writeLines()`).
 * ============================================================================
 */
final class InvoiceDrafts
{
    /**
     * Inisialisasi layanan draft dengan kalkulator/pengunci penagihan.
     *
     * @param  InvoiceBilling  $billing  Layanan pengecekan & penguncian penagihan
     */
    public function __construct(private readonly InvoiceBilling $billing) {}

    // ============================================================================
    // 1. PEMBUATAN & PEMBARUAN DRAFT (PUBLIC API)
    // ============================================================================

    /**
     * Membuat draft invoice baru dalam satu transaksi atomik.
     *
     * @param  JobOrder  $jobOrder  Job order sumber penagihan
     * @param  array<string, mixed>  $header  Atribut header snake_case (`type`, `invoice_date`, `notes`)
     * @param  list<array<string, mixed>>  $lines  Payload baris tervalidasi
     * @param  string|null  $by  Nama pembuat untuk kolom `created_by`
     * @return Invoice Model draft invoice tersimpan
     *
     * @throws ValidationException Jika job order berstatus `lost` atau baris tidak valid
     */
    public function create(JobOrder $jobOrder, array $header, array $lines, ?string $by): Invoice
    {
        return DB::transaction(function () use ($jobOrder, $header, $lines, $by) {
            // [Tahap 1] Kunci job order dan pastikan bukan status lost
            $locked = JobOrder::whereKey($jobOrder->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'lost') {
                $this->fail('jobOrderId', 'A lost job order cannot be invoiced.');
            }

            // [Tahap 2] Kunci item job sheet, hitung baris, dan validasi potongan proforma/advance
            $type = $header['type'];
            $rows = $this->resolveLines($locked, null, $lines, $type);
            $header = $this->resolveHeaderAdvance($locked, $type, $header, collect($rows)->pluck('amount')->all());

            // [Tahap 3] Simpan header draft dan tulis baris-baris tagihan
            $invoice = new Invoice([...$header, 'job_order_id' => $locked->id, 'status' => 'draft', 'revision' => 0, 'currency' => $locked->currency]);
            $invoice->created_by = $by;
            $invoice->save();

            $this->writeLines($invoice, $rows);

            return $invoice->fresh();
        });
    }

    /**
     * Memperbarui header dan/atau baris pada draft invoice yang sudah ada.
     *
     * @param  Invoice  $invoice  Draft invoice target
     * @param  array<string, mixed>  $header  Atribut header snake_case
     * @param  list<array<string, mixed>>|null  $lines  Payload baris baru, atau null untuk mempertahankan baris lama
     * @param  string|null  $by  Nama pengubah untuk kolom `updated_by`
     * @return Invoice Model draft terbaru
     *
     * @throws ValidationException Jika invoice bukan draft atau baris tidak valid
     */
    public function update(Invoice $invoice, array $header, ?array $lines, ?string $by): Invoice
    {
        return DB::transaction(function () use ($invoice, $header, $lines, $by) {
            // [Tahap 1] Kunci invoice dan pastikan status masih draft
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                $this->fail('invoice', 'Only a draft can be changed.');
            }

            // [Tahap 2] Validasi & hitung baris baru bila dikirimkan, lalu validasi advance/proforma
            $type = $header['type'] ?? $locked->type;
            $rows = $lines === null ? null : $this->resolveLines($locked->jobOrder, $locked, $lines, $type);
            $amounts = $rows !== null
                ? collect($rows)->pluck('amount')->all()
                : $locked->lines()->pluck('amount')->all();

            $mergedHeader = [
                'less_proforma_id' => array_key_exists('less_proforma_id', $header) ? $header['less_proforma_id'] : $locked->less_proforma_id,
                'advance_deduction' => array_key_exists('advance_deduction', $header) ? $header['advance_deduction'] : $locked->advance_deduction,
                ...$header,
            ];
            $resolvedHeader = $this->resolveHeaderAdvance($locked->jobOrder, $type, $mergedHeader, $amounts);

            // [Tahap 3] Simpan perubahan header dan sinkronkan baris bila ada
            $locked->fill($resolvedHeader);
            $locked->updated_by = $by;
            $locked->save();

            if ($rows !== null) {
                $this->writeLines($locked, $rows);
            }

            return $locked->fresh();
        });
    }

    /**
     * Membuat versi baru (`v2`, `v3`, ...) dari invoice yang sudah ada pada job order yang sama.
     *
     * @param  Invoice  $source  Invoice versi sebelumnya
     * @param  array<string, mixed>  $header  Atribut header snake_case
     * @param  list<array<string, mixed>>  $lines  Payload baris baru
     * @param  string|null  $by  Nama pembuat versi
     * @return Invoice Model versi baru tersimpan
     */
    public function createVersion(Invoice $source, array $header, array $lines, ?string $by): Invoice
    {
        return DB::transaction(function () use ($source, $header, $lines, $by) {
            $lockedJob = JobOrder::whereKey($source->job_order_id)->lockForUpdate()->firstOrFail();

            if ($lockedJob->status === 'lost') {
                $this->fail('jobOrderId', 'A lost job order cannot be invoiced.');
            }

            // Cari angka revision tertinggi pada rantai versi ini
            $allInJob = Invoice::where('job_order_id', $lockedJob->id)
                ->get(['id', 'revision', 'revises_invoice_id', 'invoice_number'])
                ->keyBy('id');

            $maxRev = $source->revision;
            foreach ($allInJob as $row) {
                if ($source->invoice_number !== null && $row->invoice_number === $source->invoice_number) {
                    $maxRev = max($maxRev, $row->revision);
                } elseif ($row->revises_invoice_id === $source->id || $row->id === $source->revises_invoice_id) {
                    $maxRev = max($maxRev, $row->revision);
                }
            }
            $nextRevision = $maxRev + 1;

            $type = $header['type'] ?? $source->type;
            $rows = $this->resolveLines($lockedJob, null, $lines, $type);
            $resolvedHeader = $this->resolveHeaderAdvance($lockedJob, $type, $header, collect($rows)->pluck('amount')->all());

            $invoice = new Invoice([
                ...$resolvedHeader,
                'job_order_id' => $lockedJob->id,
                'revises_invoice_id' => $source->id,
                'invoice_number' => $header['invoice_number'] ?? $source->invoice_number,
                'status' => 'draft',
                'revision' => $nextRevision,
                'currency' => $lockedJob->currency,
            ]);
            $invoice->created_by = $by;
            $invoice->save();

            $this->writeLines($invoice, $rows);

            return $invoice->fresh();
        });
    }

    // ============================================================================
    // 2. RESOLUSI & PENYIMPANAN BARIS TAGIHAN (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Mengubah payload mentah menjadi baris siap simpan setelah mengunci item
     * job sheet dan memverifikasi sisa belum tertagih (anti over-billing), mendukung
     * baris hierarkis (`group_header`, `item`, `sub_item`, `handling_fee`, `note`, `discount`)
     * dan pemisahan otomatis `handling_fee_mode = 'separate_line'`.
     *
     * @param  JobOrder  $jobOrder  Job order induk
     * @param  Invoice|null  $invoice  Invoice yang sedang diedit (null saat create)
     * @param  list<array<string, mixed>>  $lines  Payload baris masukan
     * @param  string  $type  Jenis invoice (`pre_departure`, `additional`, `proforma`)
     * @return list<array<string, mixed>> Baris ternormalisasi siap simpan
     */
    private function resolveLines(JobOrder $jobOrder, ?Invoice $invoice, array $lines, string $type): array
    {
        ksort($lines, SORT_NUMERIC);
        $lines = array_values($lines);

        // [Tahap 1] Kumpulkan ID item & pasangannya (`jobOrderItemId|lineKind`), tolak duplikasi
        $itemIds = [];
        $seenPairs = [];
        $explicitHandlingFeeItems = [];

        foreach ($lines as $i => $line) {
            $id = $line['jobOrderItemId'] ?? null;

            if (blank($id)) {
                continue;
            }

            $kind = $line['lineKind'] ?? 'item';

            if (! in_array($kind, ['item', 'sub_item', 'handling_fee'], true)) {
                $this->fail("lines.$i.lineKind", 'A job sheet line must be item, sub_item, or handling_fee.');
            }

            $pair = "{$id}|{$kind}";

            if (isset($seenPairs[$pair])) {
                $this->fail("lines.$i.jobOrderItemId", 'This item is already on this invoice.');
            }

            $seenPairs[$pair] = true;

            if ($kind === 'handling_fee') {
                $explicitHandlingFeeItems[$id] = true;
            }

            if (! in_array($id, $itemIds, true)) {
                $itemIds[] = $id;
            }
        }

        // [Tahap 2] Kunci baris item dan pastikan setiap item milik job order & siap ditagih
        $items = $this->billing->lockItems($itemIds)->load('serviceItem:id,pricing_type');

        foreach ($lines as $i => $line) {
            $id = $line['jobOrderItemId'] ?? null;

            if (blank($id)) {
                continue;
            }

            $item = $items->get($id);

            if ($item === null || $item->job_order_id !== $jobOrder->id) {
                $this->fail("lines.$i.jobOrderItemId", 'This item is not on this job order.');
            }

            // Not billing_amount alone: a cost-plus item waiting for its cost is not billable whatever its amount says.
            if ($item->pricing_status !== 'ready') {
                $this->fail("lines.$i.jobOrderItemId", 'This item has no billing amount yet.');
            }
        }

        // [Tahap 3] Hitung nominal tiap baris (non-item hierarkis/diskon, termin persen, nominal, atau auto separate_line)
        $billed = $type === 'proforma'
            ? array_fill_keys($itemIds, BigDecimal::zero())
            : $this->billing->billedByItem($itemIds, $invoice?->id);
        $descriptions = $invoice?->lines()->whereNotNull('job_order_item_id')->pluck('description', 'job_order_item_id') ?? collect();
        $rows = [];
        $inputIndexToRow = [];
        $itemCumulative = array_fill_keys($itemIds, BigDecimal::zero());

        foreach ($lines as $i => $line) {
            // Validation lets '' and null through `nullable`, so both mean "not sent".
            $hasAmount = isset($line['amount']) && $line['amount'] !== '';
            $hasPercent = isset($line['percent']) && $line['percent'] !== '';
            $parentIdx = $line['parentIndex'] ?? null;

            if (blank($line['jobOrderItemId'] ?? null)) {
                $kind = $line['lineKind'] ?? 'discount';

                if (in_array($kind, ['group_header', 'note'], true)) {
                    if (in_array($kind, ['item', 'sub_item', 'handling_fee'], true)) {
                    if (blank($line['description'] ?? null)) {
                        $this->fail("lines.$i.description", 'A tariff line needs a description.');
                    }

                    if (! $hasAmount || Money::of($line['amount'])->isNegative()) {
                        $this->fail("lines.$i.amount", 'A tariff line must have a non-negative amount.');
                    }

                    $rowIdx = count($rows);
                    $inputIndexToRow[$i] = $rowIdx;
                    $qtyVal = isset($line['qty']) && $line['qty'] !== '' ? (string) $line['qty'] : '1.000';
                    $unitPriceVal = isset($line['unitPrice']) && $line['unitPrice'] !== ''
                        ? Money::format(Money::of($line['unitPrice']))
                        : Money::format(Money::of($line['amount']));

                    $rows[] = [
                        'job_order_item_id' => null,
                        'parent_line_id' => $line['parentLineId'] ?? null,
                        '_parent_row' => $parentIdx !== null ? ($inputIndexToRow[$parentIdx] ?? null) : null,
                        'line_kind' => $kind,
                        'service_date' => $line['serviceDate'] ?? null,
                        'crew_name' => $line['crewName'] ?? null,
                        'formula_text' => $line['formulaText'] ?? null,
                        'discount_pct' => $line['discountPct'] ?? null,
                        'description' => $line['description'],
                        'qty' => $qtyVal,
                        'unit_price' => $unitPriceVal,
                        'amount' => Money::format(Money::of($line['amount'])),
                        'category_id' => $line['categoryId'] ?? null,
                        'sort_order' => $rowIdx,
                    ];

                    continue;
                }

                if ($hasPercent) {
                        $this->fail("lines.$i.percent", 'A section header or note cannot carry a percentage.');
                    }

                    if (blank($line['description'] ?? null)) {
                        $this->fail("lines.$i.description", 'A section header or note needs a description.');
                    }

                    if ($hasAmount && ! Money::of($line['amount'])->isZero()) {
                        $this->fail("lines.$i.amount", 'A section header or note must have zero amount.');
                    }

                    $rowIdx = count($rows);
                    $inputIndexToRow[$i] = $rowIdx;
                    $rows[] = [
                        'job_order_item_id' => null,
                        'parent_line_id' => $line['parentLineId'] ?? null,
                        '_parent_row' => $parentIdx !== null ? ($inputIndexToRow[$parentIdx] ?? null) : null,
                        'line_kind' => $kind,
                        'service_date' => $line['serviceDate'] ?? null,
                        'crew_name' => $line['crewName'] ?? null,
                        'formula_text' => $line['formulaText'] ?? null,
                        'discount_pct' => $line['discountPct'] ?? null,
                        'description' => $line['description'],
                        'qty' => null,
                        'unit_price' => null,
                        'amount' => '0.00',
                        'category_id' => null,
                        'sort_order' => $rowIdx,
                    ];

                    continue;
                }

                if (in_array($kind, ['item', 'sub_item', 'handling_fee'], true)) {
                    if (blank($line['description'] ?? null)) {
                        $this->fail("lines.$i.description", 'A tariff line needs a description.');
                    }

                    if (! $hasAmount || Money::of($line['amount'])->isNegative()) {
                        $this->fail("lines.$i.amount", 'A tariff line must have a non-negative amount.');
                    }

                    $rowIdx = count($rows);
                    $inputIndexToRow[$i] = $rowIdx;
                    $qtyVal = isset($line['qty']) && $line['qty'] !== '' ? (string) $line['qty'] : '1.000';
                    $unitPriceVal = isset($line['unitPrice']) && $line['unitPrice'] !== ''
                        ? Money::format(Money::of($line['unitPrice']))
                        : Money::format(Money::of($line['amount']));

                    $rows[] = [
                        'job_order_item_id' => null,
                        'parent_line_id' => $line['parentLineId'] ?? null,
                        '_parent_row' => $parentIdx !== null ? ($inputIndexToRow[$parentIdx] ?? null) : null,
                        'line_kind' => $kind,
                        'service_date' => $line['serviceDate'] ?? null,
                        'crew_name' => $line['crewName'] ?? null,
                        'formula_text' => $line['formulaText'] ?? null,
                        'discount_pct' => $line['discountPct'] ?? null,
                        'description' => $line['description'],
                        'qty' => $qtyVal,
                        'unit_price' => $unitPriceVal,
                        'amount' => Money::format(Money::of($line['amount'])),
                        'category_id' => $line['categoryId'] ?? null,
                        'sort_order' => $rowIdx,
                    ];

                    continue;
                }

                if ($hasPercent) {
                    $this->fail("lines.$i.percent", 'A discount is entered as an amount.');
                }

                if (blank($line['description'] ?? null)) {
                    $this->fail("lines.$i.description", 'A discount needs a description.');
                }

                if (! $hasAmount || ! Money::of($line['amount'])->isNegative()) {
                    $this->fail("lines.$i.amount", 'A line without a job sheet item must be a discount: a negative amount.');
                }

                $rowIdx = count($rows);
                $inputIndexToRow[$i] = $rowIdx;
                $rows[] = [
                    'job_order_item_id' => null,
                    'parent_line_id' => $line['parentLineId'] ?? null,
                    '_parent_row' => $parentIdx !== null ? ($inputIndexToRow[$parentIdx] ?? null) : null,
                    'line_kind' => 'discount',
                    'service_date' => $line['serviceDate'] ?? null,
                    'crew_name' => $line['crewName'] ?? null,
                    'formula_text' => $line['formulaText'] ?? null,
                    'discount_pct' => $line['discountPct'] ?? null,
                    'description' => $line['description'],
                    'qty' => null,
                    'unit_price' => null,
                    'amount' => Money::format(Money::of($line['amount'])),
                    'category_id' => null,
                    'sort_order' => $rowIdx,
                ];

                continue;
            }

            $item = $items[$line['jobOrderItemId']];
            $billing = Money::of($item->billing_amount);
            $left = $billing->minus($billed[$item->id])->minus($itemCumulative[$item->id]);
            $kind = $line['lineKind'] ?? 'item';

            if ($hasAmount && $hasPercent) {
                $this->fail("lines.$i.percent", 'Send an amount or a percentage, not both.');
            }

            // Emisi otomatis cost + separate handling_fee line bila handling_fee_mode === 'separate_line'
            $canAutoSplit = ! $hasAmount
                && ! $hasPercent
                && $kind === 'item'
                && ! isset($explicitHandlingFeeItems[$item->id])
                && ($item->handling_fee_mode ?? 'inline') === 'separate_line'
                && $item->cost !== null
                && $item->fee_pct !== null
                && BigDecimal::of($item->fee_pct)->isPositive()
                && $left->isEqualTo($billing)
                && Money::of($item->cost)->isPositive()
                && Money::of($item->cost)->isLessThan($billing);

            if ($canAutoSplit) {
                $costAmount = Money::of($item->cost);
                $feeAmount = $billing->minus($costAmount);
                $itemCumulative[$item->id] = $itemCumulative[$item->id]->plus($billing);

                $primaryIdx = count($rows);
                $inputIndexToRow[$i] = $primaryIdx;
                $rows[] = [
                    'job_order_item_id' => $item->id,
                    'parent_line_id' => $line['parentLineId'] ?? null,
                    '_parent_row' => $parentIdx !== null ? ($inputIndexToRow[$parentIdx] ?? null) : null,
                    'line_kind' => 'item',
                    'service_date' => $line['serviceDate'] ?? $item->service_date?->format('Y-m-d'),
                    'crew_name' => $line['crewName'] ?? $item->crew_name,
                    'formula_text' => $line['formulaText'] ?? $item->formula_text,
                    'discount_pct' => $line['discountPct'] ?? $item->discount_pct,
                    'description' => $this->description($line, $descriptions->get($item->id), $item->description, false),
                    'qty' => $item->qty,
                    'unit_price' => $item->unit_price,
                    'amount' => Money::format($costAmount),
                    'category_id' => $item->category_id,
                    'sort_order' => $primaryIdx,
                ];

                $feeIdx = count($rows);
                $feeLabel = rtrim(rtrim((string) BigDecimal::of($item->fee_pct)->toScale(2), '0'), '.');
                $rows[] = [
                    'job_order_item_id' => $item->id,
                    'parent_line_id' => null,
                    '_parent_row' => $primaryIdx,
                    'line_kind' => 'handling_fee',
                    'service_date' => $line['serviceDate'] ?? $item->service_date?->format('Y-m-d'),
                    'crew_name' => null,
                    'formula_text' => null,
                    'discount_pct' => null,
                    'description' => "{$feeLabel}% agent handling charges from total cost",
                    'qty' => null,
                    'unit_price' => null,
                    'amount' => Money::format($feeAmount),
                    'category_id' => $item->category_id,
                    'sort_order' => $feeIdx,
                ];

                continue;
            }

            if ($hasPercent) {
                // Both factors have two decimals, so the division by 100 is exact; the single rounding comes last.
                $amount = $billing->multipliedBy(Money::of($line['percent']))->dividedByExact(100)->toScale(2, RoundingMode::HalfUp);

                // 50% + 50% of 100.01 is 50.01 + 50.00: a term that only overshoots by its own rounding takes what is left.
                if ($amount->isGreaterThan($left) && $left->isPositive() && $amount->minus($left)->isLessThanOrEqualTo('0.01')) {
                    $amount = $left;
                }

                $key = "lines.$i.percent";
            } elseif ($hasAmount) {
                $amount = Money::of($line['amount']);
                $key = "lines.$i.amount";
            } else {
                $amount = $left;
                $key = "lines.$i.amount";
            }

            if (! $amount->isPositive()) {
                $this->fail($key, $left->isPositive() ? 'The amount must be more than zero.' : 'Nothing is left to bill on this item.');
            }

            if ($amount->isGreaterThan($left)) {
                $this->fail($key, 'Only '.Money::format($left).' is left to bill on this item.');
            }

            $itemCumulative[$item->id] = $itemCumulative[$item->id]->plus($amount);
            $rowIdx = count($rows);
            $inputIndexToRow[$i] = $rowIdx;

            $rows[] = [
                'job_order_item_id' => $item->id,
                'parent_line_id' => $line['parentLineId'] ?? null,
                '_parent_row' => $parentIdx !== null ? ($inputIndexToRow[$parentIdx] ?? null) : null,
                'line_kind' => $kind,
                'service_date' => $line['serviceDate'] ?? $item->service_date?->format('Y-m-d'),
                'crew_name' => $line['crewName'] ?? $item->crew_name,
                'formula_text' => $line['formulaText'] ?? $item->formula_text,
                'discount_pct' => $line['discountPct'] ?? $item->discount_pct,
                'description' => $this->description($line, $descriptions->get($item->id), $item->description, $hasPercent),
                'qty' => $kind === 'handling_fee' ? null : $item->qty,
                'unit_price' => $kind === 'handling_fee' ? null : $item->unit_price,
                'amount' => Money::format($amount),
                'category_id' => $item->category_id,
                'sort_order' => $rowIdx,
            ];
        }

        if (count($rows) > Invoice::MAX_LINES) {
            $this->fail('lines', 'An invoice may have at most '.Invoice::MAX_LINES.' lines.');
        }

        return $rows;
    }

    /**
     * Memvalidasi dan menormalkan `less_proforma_id` & `advance_deduction` terhadap subtotal invoice.
     *
     * @param  JobOrder  $jobOrder  Job order induk
     * @param  string  $type  Jenis invoice (`pre_departure`, `additional`, `proforma`)
     * @param  array<string, mixed>  $header  Atribut header
     * @param  list<string>  $lineAmounts  Daftar nominal baris
     * @return array<string, mixed> Atribut header ternormalisasi
     */
    private function resolveHeaderAdvance(JobOrder $jobOrder, string $type, array $header, array $lineAmounts): array
    {
        if ($type === 'proforma') {
            if (($header['less_proforma_id'] ?? null) !== null) {
                $this->fail('lessProformaId', 'A proforma invoice cannot deduct another proforma.');
            }

            if (($header['advance_deduction'] ?? null) !== null && Money::of($header['advance_deduction'])->isPositive()) {
                $this->fail('advanceDeduction', 'A proforma invoice cannot carry an advance deduction.');
            }

            $header['less_proforma_id'] = null;
            $header['advance_deduction'] = null;

            return $header;
        }

        $proformaId = $header['less_proforma_id'] ?? null;

        if ($proformaId !== null) {
            $proforma = Invoice::whereKey($proformaId)->first();

            if ($proforma === null || $proforma->job_order_id !== $jobOrder->id || $proforma->type !== 'proforma' || $proforma->status === 'void') {
                $this->fail('lessProformaId', 'Select an active proforma invoice on this job order.');
            }

            if (($header['advance_deduction'] ?? null) === null) {
                $header['advance_deduction'] = Money::format(Money::sum($proforma->lines()->pluck('amount')));
            }
        }

        $rawAdvance = $header['advance_deduction'] ?? null;

        if ($rawAdvance === null) {
            return $header;
        }

        $advance = Money::of($rawAdvance);

        if (! $advance->isPositive()) {
            $header['advance_deduction'] = null;

            return $header;
        }

        $subtotal = Money::sum($lineAmounts);

        if (! $advance->isLessThan($subtotal)) {
            $this->fail('advanceDeduction', 'Advance deduction must be less than the invoice subtotal.');
        }

        $header['advance_deduction'] = Money::format($advance);

        return $header;
    }

    /**
     * Menentukan deskripsi baris: teks dari klien menang, lalu deskripsi tersimpan,
     * atau deskripsi item (dengan akhiran persentase bila ditagih per termin persen).
     *
     * @param  array<string, mixed>  $line  Payload baris
     * @param  string|null  $existing  Deskripsi baris yang sudah ada sebelumnya
     * @param  string  $fromItem  Deskripsi item job sheet
     * @param  bool  $hasPercent  Apakah penagihan menggunakan persentase
     * @return string Deskripsi final baris
     */
    private function description(array $line, ?string $existing, string $fromItem, bool $hasPercent): string
    {
        if (! blank($line['description'] ?? null)) {
            return $line['description'];
        }

        // The text this service wrote itself: the item's words, with or without a percentage suffix. Anything else was typed by a person.
        $automatic = $existing !== null && preg_match('/^'.preg_quote($fromItem, '/').'( \(\d+(\.\d+)?%\))?$/u', $existing) === 1;

        if ($existing !== null && ! $automatic) {
            return $existing;
        }

        // Not a percentage any more (a typed amount, or what is left): the automatic suffix goes.
        if (! $hasPercent) {
            return $fromItem;
        }

        return $fromItem.' ('.rtrim(rtrim(Money::format(Money::of($line['percent'])), '0'), '.').'%)';
    }

    /**
     * Menyimpan baris secara in-place (dicocokkan menurut `job_order_item_id` atau
     * urutan baris diskon) agar baris yang tidak berubah tidak membanjiri audit log.
     *
     * @param  Invoice  $invoice  Invoice target
     * @param  list<array<string, mixed>>  $rows  Baris ternormalisasi
     */
    private function writeLines(Invoice $invoice, array $rows): void
    {
        $existing = $invoice->lines()->get();
        $byPair = $existing->whereNotNull('job_order_item_id')->keyBy(
            fn (InvoiceLine $line) => $line->job_order_item_id.'|'.($line->line_kind ?? 'item')
        );
        $nonItemPool = $existing->whereNull('job_order_item_id')->values();
        $kept = [];
        $saved = [];

        foreach ($rows as $idx => $row) {
            $data = $row;
            unset($data['_parent_row']);

            $line = $data['job_order_item_id'] !== null
                ? $byPair->get($data['job_order_item_id'].'|'.($data['line_kind'] ?? 'item'))
                : $nonItemPool->shift();
            $line ??= new InvoiceLine(['invoice_id' => $invoice->id]);
            $line->fill($data)->save();
            $kept[] = $line->id;
            $saved[$idx] = $line;
        }

        foreach ($rows as $idx => $row) {
            $parentIdx = $row['_parent_row'] ?? null;

            if ($parentIdx !== null && isset($saved[$parentIdx])) {
                $parentId = $saved[$parentIdx]->id;

                if ($saved[$idx]->parent_line_id !== $parentId) {
                    $saved[$idx]->parent_line_id = $parentId;
                    $saved[$idx]->save();
                }
            }
        }

        $existing->whereNotIn('id', $kept)->each->delete();
    }

    /**
     * Melempar `ValidationException` dengan satu pesan kesalahan untuk field tertentu.
     *
     * @param  string  $key  Kunci field validasi
     * @param  string  $message  Pesan kesalahan validasi
     */
    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => [$message]]);
    }
}
