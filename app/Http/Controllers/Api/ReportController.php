<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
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
     * breakdown. Draft invoices are excluded from "invoiced".
     */
    public function revenue(Request $request): JsonResponse
    {
        $base = Invoice::query()
            ->when($request->input('from'), fn ($q, $v) => $q->whereDate('invoice_date', '>=', $v))
            ->when($request->input('to'), fn ($q, $v) => $q->whereDate('invoice_date', '<=', $v))
            ->when($request->input('clientId'), fn ($q, $v) => $q->where('client_id', $v))
            ->where('status', '!=', 'draft');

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
}
