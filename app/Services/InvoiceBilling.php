<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * Class InvoiceBilling
 * ============================================================================
 * Deskripsi: Layanan domain perhitungan penagihan item job sheet (spec §5.2, §5.4):
 *            menghitung nominal tertagih (`draft`, `sent`, `paid`), menjaga aturan
 *            anti over-billing dengan penguncian baris deterministik, menyusun
 *            ringkasan penagihan job order, dan menentukan badge status billing.
 *
 * ALUR KERJA & URUTAN KUNCI (LOCKING ORDER):
 * 1. Urutan kunci konsisten untuk mencegah deadlock: baris `job_order` ->
 *    baris `invoices` (urut ID) -> baris `job_order_items` (urut ID).
 * 2. Kunci baris item diambil terlebih dahulu (`lockItems()`), lalu total tertagih
 *    dibaca dalam statement baru (`billedByItem()`) agar di READ COMMITTED selalu
 *    melihat commit transaksi pesaing yang baru selesai.
 * 3. `summary()` memisahkan angka "billed" (anti over-billing) dan "revenue"
 *    (`sent` + `paid`), serta menyertakan `cost`/`profit` hanya jika `$withCosts`.
 * ============================================================================
 */
final class InvoiceBilling
{
    // ============================================================================
    // 1. PENGHITUNGAN TERTAGIH & PENGUNCIAN ITEM (ANTI OVER-BILLING)
    // ============================================================================

    /**
     * Menghitung total nominal yang sudah tertagih (`draft`, `sent`, `paid`) per ID item.
     * Invoice berstatus `void` dan baris diskon tidak dihitung.
     *
     * @param  list<string>  $itemIds  Daftar UUID item job sheet
     * @param  string|null  $exceptInvoiceId  UUID invoice yang dikecualikan (saat edit/restore draft)
     * @return array<string, BigDecimal> Peta item_id -> nominal tertagih (`BigDecimal`)
     */
    public function billedByItem(array $itemIds, ?string $exceptInvoiceId = null): array
    {
        $billed = array_fill_keys($itemIds, BigDecimal::zero());

        $rows = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->whereIn('invoice_lines.job_order_item_id', $itemIds)
            ->where('invoices.type', '<>', 'proforma')
            ->whereIn('invoices.status', Invoice::BILLED_STATUSES)
            ->when($exceptInvoiceId, fn ($query, $id) => $query->where('invoices.id', '<>', $id))
            ->get(['invoice_lines.job_order_item_id', 'invoice_lines.amount']);

        foreach ($rows as $row) {
            $billed[$row->job_order_item_id] = $billed[$row->job_order_item_id]->plus(Money::of($row->amount));
        }

        return $billed;
    }

    /**
     * Mengunci baris `JobOrderItem` secara berurutan menurut ID (`FOR UPDATE` di PostgreSQL).
     *
     * @param  list<string>  $itemIds  Daftar UUID item yang akan dikunci
     * @return Collection<string, JobOrderItem> Koleksi item terkunci berindeks ID
     */
    public function lockItems(array $itemIds): Collection
    {
        return JobOrderItem::query()->whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * Memastikan penambahan nominal `$extra` pada item terkunci tidak melebihi `billing_amount`.
     *
     * @param  Collection<string, JobOrderItem>  $lockedItems  Koleksi item yang sudah dikunci
     * @param  array<string, BigDecimal>  $extra  Nominal tambahan per item ID
     * @param  string|null  $exceptInvoiceId  UUID invoice yang dikecualikan
     * @param  string  $errorKey  Kunci error validasi jika melebihi batas
     *
     * @throws ValidationException Jika ada item melebihi `billing_amount`
     */
    public function assertFits(Collection $lockedItems, array $extra, ?string $exceptInvoiceId, string $errorKey): void
    {
        $billed = $this->billedByItem($lockedItems->keys()->all(), $exceptInvoiceId);

        $over = $lockedItems->filter(function (JobOrderItem $item) use ($billed, $extra) {
            $total = $billed[$item->id]->plus($extra[$item->id] ?? BigDecimal::zero());

            return $total->isGreaterThan(Money::of($item->billing_amount ?? 0));
        });

        if ($over->isNotEmpty()) {
            throw ValidationException::withMessages([
                $errorKey => ['These items would be billed for more than their billing amount: '.$over->pluck('description')->implode(', ').'.'],
            ]);
        }
    }

    // ============================================================================
    // 2. RINGKASAN PENAGIHAN & STATUS BADGE JOB ORDER (SUMMARIES)
    // ============================================================================

    /**
     * Menyusun ringkasan penagihan lengkap untuk kartu job order dan builder invoice.
     * Menjaga pemisahan antara "billed" (draft+sent+paid) dan "revenue" (sent+paid).
     * Kolom `cost` dan `profit` hanya disertakan apabila `$withCosts` bernilai true.
     *
     * @param  JobOrder  $jobOrder  Job order target
     * @param  bool  $withCosts  Apakah pemanggil memegang kapabilitas `costs.view`
     * @return array<string, mixed> Payload ringkasan penagihan terformat `Money`
     */
    public function summary(JobOrder $jobOrder, bool $withCosts): array
    {
        // [Tahap 1] Muat seluruh item job sheet beserta status penagihan masing-masing
        $items = $jobOrder->items()
            ->with(['category:id,name', 'serviceItem:id,pricing_type'])
            ->orderBy('service_date')->orderBy('created_at')->orderBy('id')
            ->get();

        $billed = $this->billedByItem($items->pluck('id')->all());
        $zero = BigDecimal::zero();

        $lines = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoices.job_order_id', $jobOrder->id)
            ->where('invoices.type', '<>', 'proforma')
            ->whereIn('invoices.status', Invoice::REVENUE_STATUSES)
            ->get(['invoice_lines.category_id', 'invoice_lines.job_order_item_id', 'invoice_lines.amount', 'invoices.status']);

        /** @var array<string, array{name: string, billing: BigDecimal, unbilled: BigDecimal, revenue: BigDecimal, cost: BigDecimal}> $categories */
        $categories = [];
        $totals = ['billing' => $zero, 'billed' => $zero, 'unbilled' => $zero, 'discounts' => $zero, 'revenue' => $zero, 'paid' => $zero, 'cost' => $zero];
        $awaiting = 0;
        $itemRows = [];

        // [Tahap 2] Agregasikan nilai billing, unbilled, dan cost per item dan per kategori
        foreach ($items as $item) {
            $amount = $item->billing_amount === null ? null : Money::of($item->billing_amount);
            $itemBilled = $billed[$item->id];
            // A price still to come bills nothing and leaves nothing unbilled: there is no amount to be short of.
            $short = $amount === null ? $zero : $amount->minus($itemBilled);
            $unbilled = $short->isNegative() ? $zero : $short;
            $cost = $item->cost === null ? $zero : Money::of($item->cost);

            $categories[$item->category_id] ??= ['name' => (string) $item->category?->name, 'billing' => $zero, 'unbilled' => $zero, 'revenue' => $zero, 'cost' => $zero];
            $categories[$item->category_id]['billing'] = $categories[$item->category_id]['billing']->plus($amount ?? $zero);
            $categories[$item->category_id]['unbilled'] = $categories[$item->category_id]['unbilled']->plus($unbilled);
            $categories[$item->category_id]['cost'] = $categories[$item->category_id]['cost']->plus($cost);

            $totals['billing'] = $totals['billing']->plus($amount ?? $zero);
            $totals['billed'] = $totals['billed']->plus($itemBilled);
            $totals['unbilled'] = $totals['unbilled']->plus($unbilled);
            $totals['cost'] = $totals['cost']->plus($cost);
            $awaiting += $amount === null ? 1 : 0;

            $itemRows[] = [
                'id' => $item->id,
                'description' => $item->description,
                'category' => $item->category === null ? null : ['id' => $item->category->id, 'name' => $item->category->name],
                'qty' => $item->qty,
                'unit_price' => $item->unit_price,
                'billing_amount' => $amount === null ? null : Money::format($amount),
                'billed' => Money::format($itemBilled),
                'unbilled' => Money::format($unbilled),
                'pricing_status' => $item->pricing_status,
            ];
        }

        // [Tahap 3] Agregasikan revenue (sent/paid) dan baris diskon dari invoice_lines
        $discount = $zero;
        $hasDiscount = false;
        $unknown = [];

        foreach ($lines as $line) {
            $amount = Money::of($line->amount);
            $totals['revenue'] = $totals['revenue']->plus($amount);
            $totals['paid'] = $line->status === 'paid' ? $totals['paid']->plus($amount) : $totals['paid'];

            if ($line->job_order_item_id === null) {
                $discount = $discount->plus($amount);
                $hasDiscount = true;
                $totals['discounts'] = $totals['discounts']->plus($amount);

                continue;
            }

            // The category of a line is its item's (it cannot change once billed), so it is known; this only guards a missing one.
            if (! isset($categories[$line->category_id])) {
                $unknown[] = $line->category_id;
                $categories[$line->category_id] = ['name' => '', 'billing' => $zero, 'unbilled' => $zero, 'revenue' => $zero, 'cost' => $zero];
            }

            $categories[$line->category_id]['revenue'] = $categories[$line->category_id]['revenue']->plus($amount);
        }

        if ($unknown !== []) {
            foreach (InvoiceLineCategory::whereIn('id', $unknown)->pluck('name', 'id') as $id => $name) {
                $categories[$id]['name'] = $name;
            }
        }

        // [Tahap 4] Urutkan kategori, bentuk baris output, dan lampirkan daftar invoice terkait
        uasort($categories, fn (array $a, array $b) => [mb_strtolower($a['name']), $a['name']] <=> [mb_strtolower($b['name']), $b['name']]);

        $categoryRows = [];

        foreach ($categories as $id => $category) {
            $categoryRows[] = $this->categoryRow($id, $category['name'], false, $category, $withCosts);
        }

        if ($hasDiscount) {
            $categoryRows[] = $this->categoryRow(null, 'Discount', true, ['billing' => $zero, 'unbilled' => $zero, 'revenue' => $discount, 'cost' => $zero], $withCosts);
        }

        $totalsOut = [];

        foreach (['billing', 'billed', 'unbilled', 'discounts', 'revenue', 'paid'] as $key) {
            $totalsOut[$key] = Money::format($totals[$key]);
        }

        if ($withCosts) {
            $totalsOut['cost'] = Money::format($totals['cost']);
            $totalsOut['profit'] = Money::format($totals['revenue']->minus($totals['cost']));
        }

        $invoices = $jobOrder->invoices()
            ->withSum('lines as lines_sum', 'amount')
            ->orderBy('created_at')->orderBy('id')
            ->get();

        return [
            'job_order_id' => $jobOrder->id,
            'currency' => $jobOrder->currency,
            'billing_status' => $this->statusesFor([$jobOrder->id])[$jobOrder->id],
            'awaiting_count' => $awaiting,
            'totals' => $totalsOut,
            'categories' => $categoryRows,
            'items' => $itemRows,
            'invoices' => $invoices->map(fn (Invoice $invoice) => [
                'id' => $invoice->id,
                'display_number' => $invoice->display_number,
                'type' => $invoice->type,
                'status' => $invoice->status,
                'revision' => $invoice->revision,
                'invoice_date' => $invoice->invoice_date?->format('Y-m-d'),
                'total' => $invoice->total,
            ])->all(),
        ];
    }

    /**
     * Menghitung badge status penagihan (`not_billed`, `partial`, `full`, `paid`)
     * secara batch untuk daftar ID job order (spec §5.4).
     *
     * @param  list<string>  $jobOrderIds  Daftar UUID job order
     * @return array<string, string> Peta job_order_id -> status badge billing
     */
    public function statusesFor(array $jobOrderIds): array
    {
        $items = DB::table('job_order_items')
            ->whereIn('job_order_id', $jobOrderIds)
            ->get(['id', 'job_order_id', 'billing_amount'])
            ->groupBy('job_order_id');

        $billed = $this->billedByItem($items->flatten(1)->pluck('id')->all());

        $active = DB::table('invoices')
            ->whereIn('job_order_id', $jobOrderIds)
            ->where('type', '<>', 'proforma')
            ->where('status', '<>', 'void')
            ->get(['job_order_id', 'status'])
            ->groupBy('job_order_id');

        $statuses = [];

        foreach ($jobOrderIds as $id) {
            $sum = BigDecimal::zero();
            $short = false;

            foreach ($items->get($id, []) as $item) {
                $sum = $sum->plus($billed[$item->id]);
                $short = $short || $item->billing_amount === null || $billed[$item->id]->isLessThan(Money::of($item->billing_amount));
            }

            $statuses[$id] = match (true) {
                ! $sum->isPositive() => 'not_billed',
                $short => 'partial',
                $active->get($id, collect())->every(fn ($invoice) => $invoice->status === 'paid') => 'paid',
                default => 'full',
            };
        }

        return $statuses;
    }

    // ============================================================================
    // 3. HELPER FORMAT KATEGORI (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memformat satu baris kategori (atau baris diskon) untuk payload `summary()`.
     *
     * @param  string|null  $id  UUID kategori atau null
     * @param  string  $name  Nama kategori
     * @param  bool  $isDiscount  Penanda baris diskon
     * @param  array{billing: BigDecimal, unbilled: BigDecimal, revenue: BigDecimal, cost: BigDecimal}  $figures  Angka agregasi
     * @param  bool  $withCosts  Sertakan `cost` dan `profit`
     * @return array<string, mixed> Baris kategori terformat
     */
    private function categoryRow(?string $id, string $name, bool $isDiscount, array $figures, bool $withCosts): array
    {
        $row = [
            'category_id' => $id,
            'name' => $name,
            'is_discount' => $isDiscount,
            'billing' => Money::format($figures['billing']),
            'revenue' => Money::format($figures['revenue']),
            'unbilled' => Money::format($figures['unbilled']),
        ];

        if ($withCosts) {
            $row['cost'] = Money::format($figures['cost']);
            $row['profit'] = Money::format($figures['revenue']->minus($figures['cost']));
        }

        return $row;
    }
}
