<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\JobOrder;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'enquiries' => JobOrder::where('status', 'enquiry')->count(),
            'ongoing' => JobOrder::where('status', 'ongoing')->count(),
            'departedThisMonth' => JobOrder::where('status', 'departed')
                ->whereMonth('etd', now()->month)->whereYear('etd', now()->year)->count(),
            // Finance signal: departed calls with no invoice yet — the work queue. Every
            // call is born with an empty master draft, so an invoice only counts once it
            // has a line.
            'uninvoiced' => JobOrder::where('status', 'departed')
                ->whereDoesntHave('invoices', fn ($q) => $q->has('lines'))->count(),
            // Same rule as the revenue report: a proforma superseded by its final is not
            // a second receivable.
            'unpaidInvoices' => Invoice::countedAsRevenue()->where('invoices.status', 'sent')->count(),
            'draftInvoices' => Invoice::where('status', 'draft')->has('lines')->count(),
        ]);
    }
}
