<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\PortCall;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExecutiveDashboardController extends Controller
{
    /**
     * GET /api/v1/dashboard/executive
     */
    public function index(Request $request): JsonResponse
    {
        // 1. Count of Active Port Calls (enquiry, ongoing)
        $activePortCalls = PortCall::whereIn('status', ['enquiry', 'ongoing'])->count();

        // 2. Count of Unpaid Invoices (sent), counted like the revenue report
        $unpaidInvoices = Invoice::countedAsRevenue()->where('invoices.status', 'sent')->count();

        // 3. Total Profit per month, over the same invoices the revenue report counts
        // and bucketed by the same report date.
        $monthSelect = Invoice::reportMonthSql();

        $profitPerMonth = InvoiceLine::query()
            ->join('invoices', 'invoice_lines.invoice_id', '=', 'invoices.id')
            ->whereNull('invoices.deleted_at')
            ->whereIn('invoice_lines.invoice_id', Invoice::query()->countedAsRevenue()->select('invoices.id'))
            ->selectRaw("$monthSelect as month")
            ->selectRaw('invoices.currency')
            ->selectRaw('COALESCE(SUM(invoice_lines.amount - invoice_lines.cost), 0) as profit')
            ->groupByRaw("$monthSelect, invoices.currency")
            ->orderBy('month')
            ->get();

        return response()->json([
            'activePortCalls' => $activePortCalls,
            'unpaidInvoices' => $unpaidInvoices,
            'profitPerMonth' => $profitPerMonth,
        ]);
    }
}
