<?php

namespace Tests\Concerns;

use App\Models\BankAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Services\AppSettings;
use App\Services\CompanyProfile;
use App\Services\PermissionRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** Rows and requests the invoice tests start from. Builds on the job-sheet fixtures. */
trait BuildsInvoices
{
    use BuildsJobSheet;

    /**
     * An item ready to bill, written straight to the model.
     *
     * @param  array<string, mixed>  $attrs
     */
    protected function readyItem(JobOrder $jo, string $amount, array $attrs = []): JobOrderItem
    {
        return $this->itemRow($jo, array_merge(['billing_amount' => $amount], $attrs));
    }

    /** What issuing needs: a company name, and one active default bank account per currency. */
    protected function billingSetup(): void
    {
        app(AppSettings::class)->put(CompanyProfile::SETTING, [
            'name' => 'PT. Agency Test', 'address' => 'Batam', 'npwp' => '01.234.567.8-901.000', 'phone' => '+62 778 000', 'email' => 'finance@example.test',
        ]);

        foreach (Invoice::CURRENCIES as $currency) {
            BankAccount::create([
                'currency' => $currency, 'bank_name' => "Bank {$currency}", 'account_name' => 'PT. Agency Test', 'account_number' => "111-{$currency}",
                'swift_code' => 'TESTIDJA', 'branch' => 'Batam', 'is_default' => true, 'is_active' => true,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $over
     */
    protected function postDraft(JobOrder $jo, array $lines, array $over = []): TestResponse
    {
        return $this->postJson('/api/v1/invoices', array_merge(['jobOrderId' => $jo->id, 'type' => 'pre_departure', 'lines' => $lines], $over));
    }

    /**
     * A draft issued through HTTP. Needs billingSetup() and a role that may do both.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $over
     */
    protected function sentInvoice(JobOrder $jo, array $lines, array $over = []): Invoice
    {
        $id = $this->postDraft($jo, $lines, $over)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/invoices/{$id}/issue")->assertOk();

        return Invoice::findOrFail($id);
    }

    /** @return array<string, mixed> a line that bills `$amount` of `$item`, or everything left when null */
    protected function billLine(JobOrderItem $item, ?string $amount = null): array
    {
        return array_filter(['jobOrderItemId' => $item->id, 'amount' => $amount], fn ($value) => $value !== null);
    }

    protected function invoiceCounter(int $year): ?int
    {
        $last = DB::table('document_counters')->where('scope', 'invoice')->where('year', $year)->value('last');

        return $last === null ? null : (int) $last;
    }

    /**
     * An invoice with one line per entry of `$lines` written straight to the model for fixture setup.
     *
     * @param  list<array{amount: string, item?: ?JobOrderItem, description?: string, category?: ?InvoiceLineCategory}>  $lines
     * @param  array<string, mixed>  $attributes
     */
    protected function invoiceRow(JobOrder $jobOrder, string $status, array $lines, ?string $date = '2026-03-15', array $attributes = []): Invoice
    {
        $invoice = Invoice::create(array_merge([
            'job_order_id' => $jobOrder->id,
            'type' => 'additional',
            'status' => $status,
            'currency' => $jobOrder->currency,
            'invoice_date' => $date,
        ], $attributes));

        foreach (array_values($lines) as $position => $line) {
            $item = $line['item'] ?? null;

            InvoiceLine::create([
                'invoice_id' => $invoice->id,
                'job_order_item_id' => $item?->id,
                'description' => $line['description'] ?? 'Line '.($position + 1),
                'amount' => $line['amount'],
                'category_id' => $item?->category_id ?? ($line['category'] ?? null)?->id,
                'sort_order' => $position,
            ]);
        }

        return $invoice;
    }

    /** An item with a billing amount and a cost, in a named category. @param  array<string, mixed>  $attributes */
    protected function costedItem(JobOrder $jobOrder, string $billing, ?string $cost, string $category = 'Agency Fee', array $attributes = []): JobOrderItem
    {
        return $this->readyItem($jobOrder, $billing, array_merge([
            'cost' => $cost,
            'category_id' => $this->category($category)->id,
            'description' => 'Job sheet item',
        ], $attributes));
    }

    /** Gives `$role` the capability `$capability`, the way an administrator does on the Roles screen. */
    protected function grant(string $role, string $capability): void
    {
        $registry = app(PermissionRegistry::class);
        $matrix = $registry->matrix();
        $matrix[$capability] = array_values(array_unique([...$matrix[$capability], $role]));

        $registry->update($matrix, 'test');
    }
}
