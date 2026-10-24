<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Finance reporting. Money is ALWAYS grouped per currency — USD/SGD/IDR are
 * never summed together (there is no FX table; that is a deliberate deferral).
 */
class ReportController extends Controller
{
    /**
     * GET /api/v1/reports/revenue?from&to&clientId — per-currency ledger:
     * invoiced / sent-outstanding / paid totals, plus an optional per-client
     * breakdown. Drafts, and proformas superseded by their final, are excluded
     * (Invoice::scopeCountedAsRevenue).
     */
    public function revenue(Request $request): JsonResponse
    {
        $base = Invoice::query()
            ->countedAsRevenue()
            ->inPeriod($request->input('from'), $request->input('to'))
            ->when($request->input('clientId'), fn ($q, $v) => $q->where('client_id', $v));

        $byCurrency = (clone $base)
            ->selectRaw('currency')
            ->selectRaw('COUNT(*) as invoices')
            ->selectRaw('COALESCE(SUM(total), 0) as invoiced')
            ->selectRaw("COALESCE(SUM(total) FILTER (WHERE status = 'sent'), 0) as outstanding")
            ->selectRaw("COALESCE(SUM(total) FILTER (WHERE status = 'paid'), 0) as paid")
            ->groupBy('currency')
            ->orderBy('currency')
            ->get();

        $byClient = (clone $base)
            ->leftJoin('clients', 'invoices.client_id', '=', 'clients.id')
            ->selectRaw("COALESCE(clients.name, invoices.billed_to, '—') as client")
            ->selectRaw('invoices.currency')
            ->selectRaw('COALESCE(SUM(invoices.total), 0) as invoiced')
            ->selectRaw("COALESCE(SUM(invoices.total) FILTER (WHERE invoices.status = 'sent'), 0) as outstanding")
            ->selectRaw("COALESCE(SUM(invoices.total) FILTER (WHERE invoices.status = 'paid'), 0) as paid")
            ->groupBy('client', 'invoices.currency')
            ->orderBy('client')
            ->get();

        return response()->json([
            'byCurrency' => $byCurrency,
            'byClient' => $byClient,
        ]);
    }

    /**
     * GET /api/v1/reports/profit?from&to — Profit analytics grouped by category.
     * Profit = amount - cost, over the same invoices the revenue report counts.
     */
    public function profit(Request $request): JsonResponse
    {
        $counted = Invoice::query()
            ->countedAsRevenue()
            ->inPeriod($request->input('from'), $request->input('to'))
            ->select('invoices.id');

        $base = InvoiceLine::query()
            ->join('invoices', 'invoice_lines.invoice_id', '=', 'invoices.id')
            ->leftJoin('invoice_line_categories', 'invoice_lines.category_id', '=', 'invoice_line_categories.id')
            ->whereNull('invoices.deleted_at')
            ->whereIn('invoice_lines.invoice_id', $counted);

        $byCategory = (clone $base)
            ->selectRaw("COALESCE(invoice_line_categories.name, 'Uncategorized') as category")
            ->selectRaw('invoices.currency')
            ->selectRaw('COALESCE(SUM(invoice_lines.amount), 0) as total_amount')
            ->selectRaw('COALESCE(SUM(invoice_lines.cost), 0) as total_cost')
            ->selectRaw('COALESCE(SUM(invoice_lines.amount - invoice_lines.cost), 0) as profit')
            ->groupBy('category', 'invoices.currency')
            ->orderBy('category')
            ->get();

        return response()->json([
            'data' => $byCategory,
        ]);
    }
}
