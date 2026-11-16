<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The status moves of an invoice (spec §5.3): issue, mark paid, revise, discard. Each is one transaction that starts by locking
 * the invoice row, so two of them on one invoice cannot both read the old status. Locks per InvoiceBilling.
 */
final class InvoiceLifecycle
{
    public function __construct(
        private readonly InvoiceBilling $billing,
        private readonly DocumentNumbers $numbers,
        private readonly CompanyProfile $profile,
    ) {}

    /**
     * Draft to sent. A refusal must not burn a number, so everything that can refuse comes first and the number comes last; its
     * counter row stays locked until the commit, and a rollback gives the number back.
     *
     * A revision keeps the number it was born with, even when its date moved to another month: only the date, the due date, the
     * bank, the snapshot and the issuer are written fresh.
     */
    public function issue(Invoice $invoice, User $by): Invoice
    {
        return DB::transaction(function () use ($invoice, $by) {
            $locked = $this->lock($invoice);

            if ($locked->status !== 'draft') {
                $this->fail('status', 'Only a draft can be issued.');
            }

            $lines = $locked->lines()->get();
            $itemLines = $lines->whereNotNull('job_order_item_id');

            if ($itemLines->isEmpty()) {
                $this->fail('lines', 'An invoice needs at least one job sheet item.');
            }

            if (! Money::sum($lines->pluck('amount'))->isPositive()) {
                $this->fail('lines', 'The total of an invoice must be more than zero.');
            }

            $profile = $this->profile->get();

            if (blank($profile['name'])) {
                $this->fail('company_profile', 'Fill in the company profile first: Settings, Billing.');
            }

            $bank = BankAccount::where('currency', $locked->currency)->where('is_default', true)->where('is_active', true)->first();

            if ($bank === null) {
                $this->fail('bank_account', "No default bank account for {$locked->currency}. An administrator adds one under Settings, Billing.");
            }

            $items = $this->billing->lockItems($itemLines->pluck('job_order_item_id')->all());
            // This invoice's own lines are in the sum already, because a draft counts.
            $this->billing->assertFits($items, [], null, 'lines');

            $jobOrder = $locked->jobOrder;
            $client = $jobOrder->client()->withTrashed()->first();
            $vessel = $jobOrder->vessel()->withTrashed()->first();

            $date = $locked->invoice_date ?? Carbon::parse(Carbon::now(DocumentNumbers::TIMEZONE)->toDateString());
            $days = $client?->payment_terms_days;

            foreach ($itemLines as $line) {
                $item = $items[$line->job_order_item_id];
                $line->qty = $item->qty;
                $line->unit_price = $item->unit_price;
                $line->save();
            }

            // The last call before the save. The year of the counter is the year of the invoice date, back-dated or not.
            if ($locked->invoice_number === null) {
                $locked->invoice_number = Invoice::formatNumber(
                    $this->numbers->next(DocumentNumbers::INVOICE, (int) $date->format('Y')),
                    $date,
                );
            }

            $locked->status = 'sent';
            $locked->invoice_date = $date;
            $locked->due_date = $days === null ? null : $date->copy()->addDays($days);
            $locked->bank_account_id = $bank->id;
            $locked->issued_at = now();
            $locked->issued_by = $by->id;
            $locked->updated_by = $by->name;
            $locked->issue_snapshot = [
                'company' => $profile,
                'client' => InvoiceSnapshot::client($jobOrder, $client),
                'job_order' => InvoiceSnapshot::jobOrder($jobOrder, $vessel),
                'bank' => InvoiceSnapshot::bank($bank),
            ];
            $locked->save();

            Audit::record(Audit::DATA, 'invoice.issued', 'Invoice issued', $locked, ['display_number' => $locked->display_number], $by);

            return $locked->fresh();
        });
    }

    /**
     * Sent to paid; there is no way back (a payments ledger is B11). A given date is stored as noon in Jakarta, which keeps it the
     * same calendar day for a viewer within five hours either way.
     */
    public function markPaid(Invoice $invoice, ?string $paidAt, User $by): Invoice
    {
        return DB::transaction(function () use ($invoice, $paidAt, $by) {
            $locked = $this->lock($invoice);

            if ($locked->status !== 'sent') {
                $this->fail('status', 'Only a sent invoice can be marked paid.');
            }

            if ($paidAt !== null) {
                if ($paidAt < $locked->invoice_date->toDateString()) {
                    $this->fail('paidAt', 'The payment date cannot be before the invoice date.');
                }

                if ($paidAt > Carbon::now(DocumentNumbers::TIMEZONE)->toDateString()) {
                    $this->fail('paidAt', 'The payment date cannot be in the future.');
                }
            }

            $locked->status = 'paid';
            $locked->paid_at = $paidAt === null ? now() : Carbon::parse($paidAt.' 12:00:00', DocumentNumbers::TIMEZONE)->utc();
            $locked->updated_by = $by->name;
            $locked->save();

            Audit::record(Audit::DATA, 'invoice.paid', 'Invoice marked paid', $locked, ['display_number' => $locked->display_number], $by);

            return $locked->fresh();
        });
    }

    /**
     * A sent invoice is never edited: this version goes void with the reason, and a new draft carries the same number with the next
     * revision and a copy of the lines. What only an issue writes (due date, bank, issuer, snapshot) starts empty. Billed does not
     * move: the draft bills what the void version no longer does. Emptying that draft is how an invoice is cancelled.
     */
    public function revise(Invoice $invoice, string $reason, User $by): Invoice
    {
        return DB::transaction(function () use ($invoice, $reason, $by) {
            $locked = $this->lock($invoice);

            if ($locked->status === 'paid') {
                $this->fail('status', 'A paid invoice cannot be revised.');
            }

            if ($locked->status !== 'sent') {
                $this->fail('status', 'Only a sent invoice can be revised.');
            }

            $lines = $locked->lines()->get();
            $this->billing->lockItems($lines->whereNotNull('job_order_item_id')->pluck('job_order_item_id')->all());

            $locked->updated_by = $by->name;
            $locked->update(['status' => 'void', 'voided_at' => now(), 'void_reason' => $reason]);

            $draft = new Invoice([
                ...$locked->only(['job_order_id', 'type', 'currency', 'invoice_date', 'notes']),
                'status' => 'draft',
                'invoice_number' => $locked->invoice_number,
                'revision' => $locked->revision + 1,
                'revises_invoice_id' => $locked->id,
            ]);
            $draft->created_by = $by->name;
            $draft->save();

            foreach ($lines as $line) {
                $draft->lines()->create($line->only(['job_order_item_id', 'description', 'qty', 'unit_price', 'amount', 'category_id', 'sort_order']));
            }

            Audit::record(Audit::DATA, 'invoice.revised', 'Invoice revised', $locked, [
                'reason' => $reason,
                'display_number' => $locked->display_number,
                'revision_display_number' => $draft->display_number,
            ], $by);

            return $draft->fresh();
        });
    }

    /**
     * Deletes a draft, for good. Discarding a revision draft gives the previous version back as `sent`, untouched but for the void
     * fields. While the revision was open its portion may have gone on another invoice, or the price may have dropped, and restoring
     * blindly would over-bill: then this refuses, naming the items, and nothing changes.
     */
    public function discardDraft(Invoice $invoice, User $by): void
    {
        DB::transaction(function () use ($invoice, $by) {
            $rows = Invoice::whereIn('id', array_filter([$invoice->id, $invoice->revises_invoice_id]))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $draft = $rows->get($invoice->id) ?? throw (new ModelNotFoundException)->setModel(Invoice::class, [$invoice->id]);

            if ($draft->status !== 'draft') {
                $this->fail('status', 'Only a draft can be deleted.');
            }

            $parent = $draft->revises_invoice_id === null ? null : $rows->get($draft->revises_invoice_id);

            if ($draft->revises_invoice_id !== null && $parent?->status !== 'void') {
                $this->fail('invoice', 'The previous version of this draft is not void, so it cannot be restored.');
            }

            if ($parent !== null) {
                $parentLines = $parent->lines()->whereNotNull('job_order_item_id')->get();

                /** @var array<string, BigDecimal> $amounts */
                $amounts = $parentLines->mapWithKeys(fn (InvoiceLine $line) => [$line->job_order_item_id => Money::of($line->amount)])->all();

                // The check sees billed without this draft (and without the void parent), plus what the parent would bill again.
                $this->billing->assertFits($this->billing->lockItems(array_keys($amounts)), $amounts, $draft->id, 'invoice');
            }

            $draft->lines()->get()->each->delete();
            $draft->delete();

            if ($parent !== null) {
                $parent->updated_by = $by->name;
                $parent->update(['status' => 'sent', 'voided_at' => null, 'void_reason' => null]);

                Audit::record(Audit::DATA, 'invoice.revision_discarded', 'Revision draft discarded', $parent, ['display_number' => $parent->display_number], $by);
            }
        });
    }

    private function lock(Invoice $invoice): Invoice
    {
        return Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => [$message]]);
    }
}
