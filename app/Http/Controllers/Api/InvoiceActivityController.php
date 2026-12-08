<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Services\AuditQuery;
use Illuminate\Http\JsonResponse;
use Spatie\Activitylog\Models\Activity;

/**
 * ============================================================================
 * Class InvoiceActivityController
 * ============================================================================
 * Deskripsi: Controller umpan aktivitas pada halaman detail invoice: menampilkan
 *            maksimal 200 baris riwayat terbaru untuk invoice tersebut dan baris
 *            tagihannya saat ini. Tidak melakukan eager-load `subject` karena
 *            `subject_id` adalah `varchar` campuran UUID/bigint dan baris historis
 *            dapat merujuk ke model lama yang sudah dihapus.
 *
 * ALUR KERJA (ACTIVITY FEED FLOW):
 * 1. Ambil daftar ID baris `InvoiceLine` aktif milik `$invoice`.
 * 2. Kueri `Activity` menggunakan nilai terikat (`where` / `whereIn`) pada kolom
 *    `subject_type` dan `subject_id` (aman terhadap perbandingan `varchar = uuid` di PostgreSQL).
 * 3. Format pasangan perubahan field melalui `AuditQuery::changes()`.
 * ============================================================================
 */
class InvoiceActivityController extends Controller
{
    /**
     * Mengembalikan riwayat aktivitas terbaru untuk satu invoice dan baris aktifnya.
     *
     * @param  Invoice  $invoice  Model invoice target
     * @param  AuditQuery  $audit  Layanan ekstraksi perubahan field audit
     * @return JsonResponse Respons JSON `{ data: [...] }`
     */
    public function index(Invoice $invoice, AuditQuery $audit): JsonResponse
    {
        $lineIds = $invoice->lines()->pluck('id')->all();

        $rows = Activity::query()
            ->with('causer:id,name')
            ->where(fn ($query) => $query
                ->where(fn ($own) => $own->where('subject_type', Invoice::class)->where('subject_id', $invoice->id))
                ->orWhere(fn ($lines) => $lines->where('subject_type', InvoiceLine::class)->whereIn('subject_id', $lineIds)))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(200)
            ->get();

        return response()->json(['data' => $rows->map(fn (Activity $activity) => [
            'id' => $activity->id,
            'event' => $activity->event,
            'description' => $activity->description,
            'created_at' => $activity->created_at?->toIso8601String(),
            'causer' => $activity->causer ? ['name' => $activity->causer->name] : null,
            'changes' => $audit->changes($activity),
        ])->all()]);
    }
}
