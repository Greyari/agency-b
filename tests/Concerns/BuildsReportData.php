<?php

namespace Tests\Concerns;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Services\PermissionRegistry;

/**
 * Rows the report, dashboard and billing-summary tests start from. Invoices are written straight to the models, so a test
 * picks the status and the date without going through the lifecycle (which is covered by its own suites).
 */
trait BuildsReportData
{
    use BuildsInvoices;

    /**
     * An invoice with one line per entry of `$lines`: `amount`, and either an `item` (the line takes its category) or nothing at
     * all, which is a discount line. A `category` names the category of a line without an item.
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
