<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\PortCall;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'enquiries' => PortCall::where('status', 'enquiry')->count(),
            'ongoing' => PortCall::where('status', 'ongoing')->count(),
            'departedThisMonth' => PortCall::where('status', 'departed')
                ->whereMonth('etd', now()->month)->whereYear('etd', now()->year)->count(),
            // Finance signal: departed calls with no invoice yet — the work queue.
            'uninvoiced' => PortCall::where('status', 'departed')
                ->whereDoesntHave('invoices')->count(),
            'unpaidInvoices' => Invoice::where('status', 'sent')->count(),
            'draftInvoices' => Invoice::where('status', 'draft')->count(),
        ]);
    }
}
