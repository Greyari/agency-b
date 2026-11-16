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
 * How much of a job sheet item has been billed (spec §5.2): the lines on draft, sent and paid invoices. A void version never
 * counts, and a discount line belongs to no item.
 *
 * Whoever decides from these numbers locks first and reads after. Lock the item rows, then read the lines in a NEW statement:
 * at READ COMMITTED that statement sees what another writer committed while this one waited, and that is what stops two drafts
 * billing one item. Every writer takes its locks in the same order, so none can deadlock another: the job order row, then the
 * invoice rows in id order, then the item rows in id order.
 */
final class InvoiceBilling
{
    /**
     * @param  list<string>  $itemIds
     * @return array<string, BigDecimal> every id present, zero when nothing is billed
     */
    public function billedByItem(array $itemIds, ?string $exceptInvoiceId = null): array
    {
        $billed = array_fill_keys($itemIds, BigDecimal::zero());

        $rows = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->whereIn('invoice_lines.job_order_item_id', $itemIds)
            ->whereIn('invoices.status', Invoice::BILLED_STATUSES)
            ->when($exceptInvoiceId, fn ($query, $id) => $query->where('invoices.id', '<>', $id))
            ->get(['invoice_lines.job_order_item_id', 'invoice_lines.amount']);

        foreach ($rows as $row) {
            $billed[$row->job_order_item_id] = $billed[$row->job_order_item_id]->plus(Money::of($row->amount));
        }

        return $billed;
    }

    /**
     * The lock the over-billing rule rests on. Takes the rows in id order, and answers keyed by id.
     * A no-op on SQLite: only tests/Integration can prove it. PostgreSQL refuses FOR UPDATE with an aggregate, so the sums are a
     * separate statement anyway.
     *
     * @param  list<string>  $itemIds
     * @return Collection<string, JobOrderItem>
     */
    public function lockItems(array $itemIds): Collection
    {
        return JobOrderItem::query()->whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * Refuses when any item's billing, with `$extra` added on top, would exceed its billing amount. Used where lines already
     * exist and may no longer fit: at issue, and when a discarded revision gives the previous version its portion back.
     *
     * @param  Collection<string, JobOrderItem>  $lockedItems
     * @param  array<string, BigDecimal>  $extra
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

    /**
     * One answer for the job order card and the invoice builder. Per item, "billed" is the over-billing figure (spec §5.2:
     * draft, sent and paid, so a draft already reserves its portion). Per category, "revenue" is money invoiced (spec §5.4: sent
     * and paid). The two differ on purpose: one protects against billing twice, the other is what the client has been sent.
     *
     * Cost and profit are there only when `$withCosts`. An item's own cost and its fee percentage are never in it.
     * Every figure goes through Money, and leaves as a two-decimal string.
     *
     * @return array<string, mixed>
     */
    public function summary(JobOrder $jobOrder, bool $withCosts): array
    {
        $items = $jobOrder->items()
            ->with(['category:id,name', 'serviceItem:id,pricing_type'])
            ->orderBy('service_date')->orderBy('created_at')->orderBy('id')
            ->get();

        $billed = $this->billedByItem($items->pluck('id')->all());
        $zero = BigDecimal::zero();

        $lines = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoices.job_order_id', $jobOrder->id)
            ->whereIn('invoices.status', Invoice::REVENUE_STATUSES)
            ->get(['invoice_lines.category_id', 'invoice_lines.job_order_item_id', 'invoice_lines.amount', 'invoices.status']);

        /** @var array<string, array{name: string, billing: BigDecimal, unbilled: BigDecimal, revenue: BigDecimal, cost: BigDecimal}> $categories */
        $categories = [];
        $totals = ['billing' => $zero, 'billed' => $zero, 'unbilled' => $zero, 'discounts' => $zero, 'revenue' => $zero, 'paid' => $zero, 'cost' => $zero];
        $awaiting = 0;
        $itemRows = [];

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
     * @param  array{billing: BigDecimal, unbilled: BigDecimal, revenue: BigDecimal, cost: BigDecimal}  $figures
     * @return array<string, mixed>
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

    /**
     * The billing badge of each job order (spec §5.4): `not_billed`, `partial`, `full` or `paid`, for every id asked for.
     *
     * A draft's item lines count as billed, so a job order whose whole sheet sits on an unsent draft reads `full`, as the spec
     * defines it. An item worth zero is fully billed by itself, and a job order holding only those stays `not_billed`.
     *
     * @param  list<string>  $jobOrderIds
     * @return array<string, string>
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
}
