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
 * Writing a draft invoice from a job order's job sheet (spec §5.2).
 *
 * An item line bills a portion of an item: a typed amount, a percentage of its billing amount, or, with neither, everything
 * still unbilled. The portion is stored as the nominal: a percentage leaves no trace but the default description, and a later
 * change of the item's price never edits a draft behind Finance's back. A discount line has no item and a negative amount.
 *
 * Both methods are one transaction and answer a mistake with a ValidationException. Locks per InvoiceBilling: creating takes the
 * job order row (the one a currency change holds), updating takes the invoice row, and both then lock the items they bill.
 */
final class InvoiceDrafts
{
    public function __construct(private readonly InvoiceBilling $billing) {}

    /**
     * @param  array<string, mixed>  $header  snake_case keys that are present: type, invoice_date, notes
     * @param  list<array<string, mixed>>  $lines  the validated payload
     */
    public function create(JobOrder $jobOrder, array $header, array $lines, ?string $by): Invoice
    {
        return DB::transaction(function () use ($jobOrder, $header, $lines, $by) {
            $locked = JobOrder::whereKey($jobOrder->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'lost') {
                $this->fail('jobOrderId', 'A lost job order cannot be invoiced.');
            }

            $rows = $this->resolveLines($locked, null, $lines);

            $invoice = new Invoice([...$header, 'job_order_id' => $locked->id, 'status' => 'draft', 'revision' => 0, 'currency' => $locked->currency]);
            $invoice->created_by = $by;
            $invoice->save();

            $this->writeLines($invoice, $rows);

            return $invoice->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $header  snake_case keys that are present: type, invoice_date, notes
     * @param  list<array<string, mixed>>|null  $lines  the validated payload; null when the key was not sent, so the lines stay
     */
    public function update(Invoice $invoice, array $header, ?array $lines, ?string $by): Invoice
    {
        return DB::transaction(function () use ($invoice, $header, $lines, $by) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                $this->fail('invoice', 'Only a draft can be changed.');
            }

            $rows = $lines === null ? null : $this->resolveLines($locked->jobOrder, $locked, $lines);

            $locked->fill($header);
            $locked->updated_by = $by;
            $locked->save();

            if ($rows !== null) {
                $this->writeLines($locked, $rows);
            }

            return $locked->fresh();
        });
    }

    /**
     * Turns the payload into the rows to write, or refuses. The items are locked first and what they have billed is read after,
     * so this sees what another writer committed while it waited.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function resolveLines(JobOrder $jobOrder, ?Invoice $invoice, array $lines): array
    {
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
     * The sent words win; a kept line keeps its own; a new line takes the item's, naming the percentage it bills.
     *
     * @param  array<string, mixed>  $line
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
     * Saves the rows over the lines the invoice already has. The payload carries no line id: item lines are matched by item and
     * discount lines by position, so an unchanged line stays the same row and writes no audit row. The largest real invoice has
     * 429 lines; replacing them all on every save would flood the trail.
     *
     * @param  list<array<string, mixed>>  $rows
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

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => [$message]]);
    }
}
