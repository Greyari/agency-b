<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Support\Money;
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

            // [Tahap 2] Kunci item job sheet dan hitung nominal tiap baris
            $rows = $this->resolveLines($locked, null, $lines);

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

            // [Tahap 2] Validasi & hitung baris baru bila dikirimkan
            $rows = $lines === null ? null : $this->resolveLines($locked->jobOrder, $locked, $lines);

            // [Tahap 3] Simpan perubahan header dan sinkronkan baris bila ada
            $locked->fill($header);
            $locked->updated_by = $by;
            $locked->save();

            if ($rows !== null) {
                $this->writeLines($locked, $rows);
            }

            return $locked->fresh();
        });
    }

    // ============================================================================
    // 2. RESOLUSI & PENYIMPANAN BARIS TAGIHAN (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Mengubah payload mentah menjadi baris siap simpan setelah mengunci item
     * job sheet dan memverifikasi sisa belum tertagih (anti over-billing).
     *
     * @param  JobOrder  $jobOrder  Job order induk
     * @param  Invoice|null  $invoice  Invoice yang sedang diedit (null saat create)
     * @param  list<array<string, mixed>>  $lines  Payload baris masukan
     * @return list<array<string, mixed>> Baris ternormalisasi siap simpan
     */
    private function resolveLines(JobOrder $jobOrder, ?Invoice $invoice, array $lines): array
    {
        // [Tahap 1] Kumpulkan ID item unik dan tolak duplikasi item dalam satu invoice
        $itemIds = [];

        foreach ($lines as $i => $line) {
            $id = $line['jobOrderItemId'] ?? null;

            if (blank($id)) {
                continue;
            }

            if (in_array($id, $itemIds, true)) {
                $this->fail("lines.$i.jobOrderItemId", 'This item is already on this invoice.');
            }

            $itemIds[] = $id;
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

        // [Tahap 3] Hitung nominal tiap baris (diskon negatif, persentase, nominal manual, atau sisa penuh)
        $billed = $this->billing->billedByItem($itemIds, $invoice?->id);
        $descriptions = $invoice?->lines()->whereNotNull('job_order_item_id')->pluck('description', 'job_order_item_id') ?? collect();
        $rows = [];

        foreach ($lines as $i => $line) {
            // Validation lets '' and null through `nullable`, so both mean "not sent".
            $hasAmount = isset($line['amount']) && $line['amount'] !== '';
            $hasPercent = isset($line['percent']) && $line['percent'] !== '';

            if (blank($line['jobOrderItemId'] ?? null)) {
                if ($hasPercent) {
                    $this->fail("lines.$i.percent", 'A discount is entered as an amount.');
                }

                if (blank($line['description'] ?? null)) {
                    $this->fail("lines.$i.description", 'A discount needs a description.');
                }

                if (! $hasAmount || ! Money::of($line['amount'])->isNegative()) {
                    $this->fail("lines.$i.amount", 'A line without a job sheet item must be a discount: a negative amount.');
                }

                $rows[] = [
                    'job_order_item_id' => null, 'description' => $line['description'], 'qty' => null, 'unit_price' => null,
                    'amount' => Money::format(Money::of($line['amount'])), 'category_id' => null, 'sort_order' => $i,
                ];

                continue;
            }

            $item = $items[$line['jobOrderItemId']];
            $billing = Money::of($item->billing_amount);
            $left = $billing->minus($billed[$item->id]);

            if ($hasAmount && $hasPercent) {
                $this->fail("lines.$i.percent", 'Send an amount or a percentage, not both.');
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

            $rows[] = [
                'job_order_item_id' => $item->id,
                'description' => $this->description($line, $descriptions->get($item->id), $item->description, $hasPercent),
                'qty' => $item->qty,
                'unit_price' => $item->unit_price,
                'amount' => Money::format($amount),
                'category_id' => $item->category_id,
                'sort_order' => $i,
            ];
        }

        return $rows;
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
        $byItem = $existing->whereNotNull('job_order_item_id')->keyBy('job_order_item_id');
        $discounts = $existing->whereNull('job_order_item_id')->values();
        $kept = [];

        foreach ($rows as $row) {
            $line = $row['job_order_item_id'] !== null ? $byItem->get($row['job_order_item_id']) : $discounts->shift();
            $line ??= new InvoiceLine(['invoice_id' => $invoice->id]);
            $line->fill($row)->save();
            $kept[] = $line->id;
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
