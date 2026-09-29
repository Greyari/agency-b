<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\PortCall;
use App\Models\InvoiceLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExecutiveDashboardController extends Controller
{
    /**
     * GET /api/v1/dashboard/executive
     */
    public function index(Request $request): JsonResponse
    {
        // 1. Count of Active Port Calls (enquiry, ongoing)
        $activePortCalls = PortCall::whereIn('status', ['enquiry', 'ongoing'])->count();

        // 2. Count of Unpaid Invoices (sent)
        $unpaidInvoices = Invoice::where('status', 'sent')->count();

        // 3. Total Profit per month
        $driver = DB::connection()->getDriverName();
        $monthSelect = $driver === 'sqlite' 
            ? "STRFTIME('%Y-%m', invoices.invoice_date)" 
            : "TO_CHAR(invoices.invoice_date, 'YYYY-MM')";

        $profitPerMonth = InvoiceLine::query()
            ->join('invoices', 'invoice_lines.invoice_id', '=', 'invoices.id')
            ->where('invoices.status', '!=', 'draft')
            ->selectRaw("$monthSelect as month")
            ->selectRaw('invoices.currency')
            ->selectRaw('COALESCE(SUM(invoice_lines.amount - invoice_lines.cost), 0) as profit')
            ->groupByRaw("$monthSelect, invoices.currency")
            ->orderBy('month')
            ->get();

        return response()->json([
            'activePortCalls' => $activePortCalls,
            'unpaidInvoices'  => $unpaidInvoices,
            'profitPerMonth'  => $profitPerMonth,
        ]);
    }
}
