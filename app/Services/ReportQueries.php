<?php

namespace App\Services;

use App\Models\Invoice;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ============================================================================
 * Class ReportQueries
 * ============================================================================
 * Deskripsi: Sumber query dasar tunggal untuk laporan pendapatan (`revenue`),
 *            laporan profit, dan dashboard eksekutif (spec §5.4) agar seluruh
 *            laporan konsisten dalam mendefinisikan revenue dan cost.
 *
 * ATURAN PELAPORAN (REPORTING RULES):
 * 1. `revenueLines()` : Baris invoice berstatus `sent` / `paid` (termasuk diskon),
 *    dikelompokkan berdasarkan `invoices.invoice_date`.
 * 2. `costItems()`    : Item job sheet dengan biaya tercatat (`cost IS NOT NULL`)
 *    pada job order aktif, dikelompokkan berdasarkan `service_date`.
 * 3. Filter tanggal selalu memakai `whereDate()` demi akurasi lintas PostgreSQL/SQLite.
 * ============================================================================
 */
final class ReportQueries
{
    /**
     * Membangun query builder baru untuk baris pendapatan invoice terbit (`sent` / `paid`).
     *
     * @param  string|null  $from  Tanggal mulai inklusif (`Y-m-d`)
     * @param  string|null  $to  Tanggal akhir inklusif (`Y-m-d`)
     * @param  string|null  $clientId  UUID klien opsional
     * @return Builder Query builder `invoice_lines`
     */
    public function revenueLines(?string $from, ?string $to, ?string $clientId = null): Builder
    {
        return DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->join('job_orders', 'job_orders.id', '=', 'invoices.job_order_id')
            ->where('invoices.type', '<>', 'proforma')
            ->whereIn('invoices.status', Invoice::REVENUE_STATUSES)
            ->when($from, fn ($query, $value) => $query->whereDate('invoices.invoice_date', '>=', $value))
            ->when($to, fn ($query, $value) => $query->whereDate('invoices.invoice_date', '<=', $value))
            ->when($clientId, fn ($query, $value) => $query->where('job_orders.owner_id', $value));
    }

    /**
     * Membangun query builder baru untuk biaya item job sheet non-terhapus (`cost IS NOT NULL`).
     *
     * @param  string|null  $from  Tanggal mulai layanan inklusif (`Y-m-d`)
     * @param  string|null  $to  Tanggal akhir layanan inklusif (`Y-m-d`)
     * @return Builder Query builder `job_order_items`
     */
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
