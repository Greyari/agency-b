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
 * ============================================================================
 * Class ExportController
 * ============================================================================
 * Deskripsi: Controller ekspor daftar invoice (`GET /api/v1/invoices/export`)
 *            dalam format Excel (`xlsx`, menyertakan baris tagihan) atau PDF
 *            (`pdf`, dibatasi maksimal `agency.invoice_pdf_export_limit` baris
 *            agar muat di memori container dan batas timeout proxy 45s).
 *
 * ALUR KERJA (EXPORT FLOW):
 * 1. Validasi filter yang identik dengan `InvoiceController::filterRules()` + `format`.
 * 2. Tolak ekspor PDF jika jumlah baris melebihi `invoice_pdf_export_limit`.
 * 3. Catat aktivitas ekspor ke `Audit::EXPORT`, lalu alirkan PDF atau `InvoicesExport`.
 * ============================================================================
 */
class ExportController extends Controller
{
    /**
     * Mengekspor daftar invoice terfilter sebagai workbook Excel (`.xlsx`) atau PDF.
     * `GET /api/v1/invoices/export?format=xlsx|pdf`.
     *
     * @param  Request  $request  Parameter filter + `format` (`xlsx` | `pdf`)
     * @return Response Unduhan berkas `invoices.xlsx` atau `invoices.pdf`
     *
     * @throws ValidationException Jika ekspor PDF melebihi batas baris konfigurasi
     */
    public function export(Request $request): Response
    {
        // [Tahap 1] Validasi filter invoice dan format unduhan
        $data = $request->validate(InvoiceController::filterRules() + ['format' => ['nullable', Rule::in(['xlsx', 'pdf'])]]);

        $format = $data['format'] ?? 'xlsx';
        $filters = Arr::except($data, 'format');
        $rows = Invoice::query()->filtered($filters)->count();

        if ($format === 'pdf' && $rows > (int) config('agency.invoice_pdf_export_limit')) {
            throw ValidationException::withMessages(['format' => ['Narrow the filters or export Excel.']]);
        }

        // [Tahap 2] Catat aktivitas ekspor invoice ke jejak audit
        // Invoices are the agency's money: who took a copy out, when and in which format is on the trail.
        Audit::record(Audit::EXPORT, 'invoices.exported', 'Exported the invoices', null, ['format' => $format, 'rows' => $rows], $request->user());

        // [Tahap 3] Render PDF ringkas landscape atau workbook Excel lengkap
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
