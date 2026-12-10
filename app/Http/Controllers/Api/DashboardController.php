<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\JobOrder;
use Illuminate\Http\JsonResponse;

/**
 * ============================================================================
 * Class DashboardController
 * ============================================================================
 * Deskripsi: Controller ringkasan antrean kerja operasional (`GET /dashboard`)
 *            yang dapat dilihat oleh seluruh role terautentikasi. Hanya berisi
 *            hitungan jumlah tanpa angka moneter atau biaya.
 * ============================================================================
 */
class DashboardController extends Controller
{
    /**
     * Mengembalikan metrik jumlah job order aktif, berangkat bulan ini, belum
     * ditagihkan, serta invoice draft dan belum lunas.
     *
     * @return JsonResponse Payload metrik ringkasan operasional
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'enquiries' => JobOrder::where('status', 'enquiry')->count(),
            'appointed' => JobOrder::where('status', 'appointed')->count(),
            'ongoing' => JobOrder::where('status', 'ongoing')->count(),
            'departedThisMonth' => JobOrder::where('status', 'departed')
                ->whereMonth('etd', now()->month)->whereYear('etd', now()->year)->count(),
            // Finance signal: departed job orders nobody has started to invoice. Proformas are non-final estimations
            // and an empty draft is not work done.
            'uninvoiced' => JobOrder::where('status', 'departed')
                ->whereDoesntHave('invoices', fn ($q) => $q->where('type', '<>', 'proforma')->where('status', '<>', 'void')->has('lines'))->count(),
            'unpaidInvoices' => Invoice::where('type', '<>', 'proforma')->where('status', 'sent')->count(),
            'draftInvoices' => Invoice::where('status', 'draft')->has('lines')->count(),
        ]);
    }
}
