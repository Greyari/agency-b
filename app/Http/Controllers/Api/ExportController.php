<?php

namespace App\Http\Controllers\Api;

use App\Exports\InvoicesExport;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class ExportController extends Controller
{
    /**
     * GET /api/v1/invoices/export
     */
    public function export(Request $request)
    {
        $format = $request->query('format', 'xlsx');

        if ($format === 'pdf') {
            $invoices = Invoice::with(['lines.category', 'client'])->get();
            $pdf = Pdf::loadView('exports.invoices', compact('invoices'));

            return $pdf->download('invoices.pdf');
        }

        // Default to xlsx
        return Excel::download(new InvoicesExport, 'invoices.xlsx');
    }
}
