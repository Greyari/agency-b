<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\JobOrder;
use Illuminate\Http\JsonResponse;

/** The work queue every signed-in role sees: counts only, no money. */
class DashboardController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'enquiries' => JobOrder::where('status', 'enquiry')->count(),
            'ongoing' => JobOrder::where('status', 'ongoing')->count(),
            'departedThisMonth' => JobOrder::where('status', 'departed')
                ->whereMonth('etd', now()->month)->whereYear('etd', now()->year)->count(),
            // Finance signal: departed job orders nobody has started to invoice. An invoice counts once it is not void and
            // holds a line: an empty draft (or an emptied revision) is not work done.
            'uninvoiced' => JobOrder::where('status', 'departed')
                ->whereDoesntHave('invoices', fn ($q) => $q->where('status', '<>', 'void')->has('lines'))->count(),
            'unpaidInvoices' => Invoice::where('status', 'sent')->count(),
            'draftInvoices' => Invoice::where('status', 'draft')->has('lines')->count(),
        ]);
    }
}
