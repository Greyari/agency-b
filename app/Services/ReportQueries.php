<?php

namespace App\Services;

use App\Models\Invoice;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The two bases every money report is built on (spec §5.4), so the revenue report, the profit report and the executive
 * dashboard cannot disagree about what counts.
 *
 *  - Revenue is the lines of the invoices that went out (`sent`, `paid`), dated by the invoice date. Discount lines are in it.
 *  - Cost is the cost of the job sheet items, dated by the service date, in the currency of the item's job order.
 *
 * Each amount lands in exactly one period, so months add up to the whole. Cost may precede revenue: an item performed in
 * March and invoiced in April is a March cost and an April revenue.
 *
 * Both return a fresh builder every call. Dates go through whereDate, never a string compare: SQLite keeps a time part if
 * one was written.
 */
final class ReportQueries
{
    public function revenueLines(?string $from, ?string $to, ?string $clientId = null): Builder
    {
        return DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->join('job_orders', 'job_orders.id', '=', 'invoices.job_order_id')
            ->whereIn('invoices.status', Invoice::REVENUE_STATUSES)
            ->when($from, fn ($query, $value) => $query->whereDate('invoices.invoice_date', '>=', $value))
            ->when($to, fn ($query, $value) => $query->whereDate('invoices.invoice_date', '<=', $value))
            ->when($clientId, fn ($query, $value) => $query->where('job_orders.owner_id', $value));
    }

    public function costItems(?string $from, ?string $to): Builder
    {
        return DB::table('job_order_items')
            ->join('job_orders', 'job_orders.id', '=', 'job_order_items.job_order_id')
            ->join('invoice_line_categories', 'invoice_line_categories.id', '=', 'job_order_items.category_id')
            ->whereNull('job_orders.deleted_at')
            ->whereNotNull('job_order_items.cost')
            ->when($from, fn ($query, $value) => $query->whereDate('job_order_items.service_date', '>=', $value))
            ->when($to, fn ($query, $value) => $query->whereDate('job_order_items.service_date', '<=', $value));
    }
}
