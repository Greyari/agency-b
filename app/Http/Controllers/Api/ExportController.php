<?php

namespace App\Http\Controllers\Api;

use App\Exports\InvoicesExport;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Support\Audit;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "Export data" button on the invoices page: one row per invoice, narrowed by the same filters as the list.
 *
 * The PDF has no line text and is capped at `agency.invoice_pdf_export_limit` rows (a real invoice has up to 429 lines, and a PDF
 * of all of them would not fit in the container or in the 45 s the proxy gives a request). Excel keeps the lines, in one cell.
 */
class ExportController extends Controller
{
    /**
     * GET /api/v1/invoices/export?format=xlsx|pdf plus the filters of GET /invoices
     */
    public function export(Request $request): Response
    {
        $data = $request->validate(InvoiceController::filterRules() + ['format' => ['nullable', Rule::in(['xlsx', 'pdf'])]]);

        $format = $data['format'] ?? 'xlsx';
        $filters = Arr::except($data, 'format');
        $rows = Invoice::query()->filtered($filters)->count();

        if ($format === 'pdf' && $rows > (int) config('agency.invoice_pdf_export_limit')) {
            throw ValidationException::withMessages(['format' => ['Narrow the filters or export Excel.']]);
        }

        // Invoices are the agency's money: who took a copy out, when and in which format is on the trail.
        Audit::record(Audit::EXPORT, 'invoices.exported', 'Exported the invoices', null, ['format' => $format, 'rows' => $rows], $request->user());

        if ($format === 'pdf') {
            $invoices = Invoice::query()
                ->filtered($filters)
                ->with('jobOrder:id,jo_number,vessel_name,owner_name')
                ->withSum('lines as lines_sum', 'amount')
                ->orderByDesc('created_at')->orderByDesc('id')
                ->get();

            return Pdf::loadView('exports.invoices', compact('invoices'))
                ->setPaper('a4', 'landscape')
                ->setOption('isFontSubsettingEnabled', true)
                ->setOption('isRemoteEnabled', false)
                ->setOption('isJavascriptEnabled', false)
                ->download('invoices.pdf');
        }

        return Excel::download(new InvoicesExport($filters), 'invoices.xlsx');
    }
}
