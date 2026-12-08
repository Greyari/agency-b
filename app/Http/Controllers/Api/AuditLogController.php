<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ParsesLookupParams;
use App\Http\Controllers\Controller;
use App\Jobs\BuildAuditExport;
use App\Models\AuditExport;
use App\Services\AuditQuery;
use App\Services\AuditRetention;
use App\Support\AttachmentStorage;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ============================================================================
 * Class AuditLogController
 * ============================================================================
 * Deskripsi: Controller penampil, ekspor asinkron/sinkron, dan pengaturan retensi
 *            jejak audit (`audit.view`). Bersifat strictly read-only terhadap baris
 *            audit; aktivitas ekspor maupun pengunduhan ikut dicatat ke audit log.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. Daftar & Filter : `index()` & `events()` membaca jejak audit terfilter dan tersensor.
 * 2. Ekspor Audit    : `export()` membuat `AuditExport`, mengeksekusi `BuildAuditExport`
 *                      secara sinkron (di bawah batas `sync_export_limit`) atau antrean,
 *                      lalu `exportStatus()` & `exportDownload()` melayani polling dan unduhan.
 * 3. Retensi         : `settings()` & `updateSettings()` membaca/mengubah masa simpan audit.
 * ============================================================================
 */
class AuditLogController extends Controller
{
    use ParsesLookupParams;

    /**
     * Inisialisasi controller dengan layanan query audit.
     *
     * @param  AuditQuery  $audit  Layanan penyusun query dan presenter audit
     */
    public function __construct(private readonly AuditQuery $audit) {}

    // ============================================================================
    // 1. DAFTAR LOG & DAFTAR EVENT FILTER (READ ENDPOINTS)
    // ============================================================================

    /**
     * Menampilkan log audit berhalaman sesuai filter dan scope (`activity` atau `admin`).
     *
     * @param  Request  $request  Parameter filter dan paginasi
     * @return JsonResponse Paginator berisi item audit terformat
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate(AuditQuery::filterRules());

        $page = $this->audit->query($this->audit->filtersFrom($request))->paginate($this->perPage($request, 25, 100));
        $page->setCollection($page->getCollection()->map(fn (Activity $a) => $this->audit->present($a)));

        return response()->json($page);
    }

    /**
     * Mengembalikan daftar nama event unik dalam satu scope untuk opsi dropdown filter.
     *
     * @param  Request  $request  Parameter query `scope`
     * @return JsonResponse Respons JSON `{ data: [...] }`
     */
    public function events(Request $request): JsonResponse
    {
        $request->validate(['scope' => ['nullable', Rule::in(AuditQuery::SCOPES)]]);

        $events = $this->audit->query(['scope' => $request->input('scope', 'activity')])
            ->reorder()->whereNotNull('event')->distinct()->orderBy('event')->pluck('event');

        return response()->json(['data' => $events]);
    }

    // ============================================================================
    // 2. EKSPOR AUDIT LOG (CSV / PDF)
    // ============================================================================

    /**
     * Menginisiasi ekspor jejak audit ke CSV atau PDF (sinkron untuk jumlah kecil,
     * antrean untuk jumlah besar) dan mengembalikan status awal 202 Accepted.
     *
     * @param  Request  $request  Parameter filter + `format` (`csv` | `pdf`)
     * @return JsonResponse Status ekspor `AuditExport::toStatus()` (202 Accepted)
     */
    public function export(Request $request): JsonResponse
    {
        // [Tahap 1] Validasi filter dan format ekspor
        $request->validate(AuditQuery::filterRules() + ['format' => ['required', Rule::in(['csv', 'pdf'])]]);

        $filters = $this->audit->filtersFrom($request);
        $rows = $this->audit->query($filters)->count();

        // [Tahap 2] Catat permintaan ekspor dan rekam aktivitas ekspor ke audit trail
        $export = AuditExport::create([
            'user_id' => $request->user()->id,
            'format' => $request->input('format'),
            'scope' => $filters['scope'] ?? 'activity',
            'filters' => array_diff_key($filters, ['scope' => 1]),
            'status' => 'queued',
        ]);

        Audit::record(Audit::EXPORT, 'audit.exported', 'Exported the audit trail', null, ['format' => $export->format, 'scope' => $export->scope, 'filters' => $export->filters, 'rows' => $rows], $request->user());

        // [Tahap 3] Jalankan sinkron bila di bawah ambang batas, atau kirim ke worker antrean
        // Small files are ready before the response is; big ones go to the queue worker and the SPA polls.
        $rows <= (int) config('agency.audit.sync_export_limit')
            ? BuildAuditExport::dispatchSync($export->id)
            : BuildAuditExport::dispatch($export->id);

        return response()->json($export->fresh()->toStatus(), 202);
    }

    /**
     * Mengembalikan status progres pembangunan berkas ekspor audit untuk polling SPA.
     *
     * @param  AuditExport  $export  Model permintaan ekspor audit
     * @return JsonResponse Ringkasan status ekspor
     */
    public function exportStatus(AuditExport $export): JsonResponse
    {
        return response()->json($export->toStatus());
    }

    /**
     * Mengalirkan berkas ekspor audit yang sudah berstatus `ready` ke klien dan
     * mencatat event pengunduhan ke audit trail.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  AuditExport  $export  Model permintaan ekspor audit
     * @return StreamedResponse Stream unduhan berkas CSV/PDF
     *
     * @throws ValidationException Jika berkas belum siap atau sudah kedaluwarsa
     */
    public function exportDownload(Request $request, AuditExport $export): StreamedResponse
    {
        if ($export->status !== 'ready' || ! $export->path || ! AttachmentStorage::disk()->exists($export->path)) {
            throw ValidationException::withMessages(['export' => ['This export is not ready, or it has expired.']]);
        }

        Audit::record(Audit::EXPORT, 'audit.export_downloaded', 'Downloaded an audit export', null, ['export' => $export->id, 'format' => $export->format], $request->user());

        $name = 'audit-'.$export->scope.'-'.$export->created_at->format('Ymd-His').'.'.$export->format;

        return response()->streamDownload(function () use ($export) {
            $stream = AttachmentStorage::disk()->readStream($export->path);
            fpassthru($stream);
            fclose($stream);
        }, $name, ['Content-Type' => $export->format === 'pdf' ? 'application/pdf' : 'text/csv; charset=UTF-8']);
    }

    // ============================================================================
    // 3. PENGATURAN RETENSI AUDIT (RETENTION SETTINGS)
    // ============================================================================

    /**
     * Mengembalikan konfigurasi masa retensi aktif, nilai bawaan, dan batas validasi.
     *
     * @param  AuditRetention  $retention  Layanan kebijakan retensi audit
     * @return JsonResponse Respons JSON pengaturan retensi
     */
    public function settings(AuditRetention $retention): JsonResponse
    {
        return response()->json(['retention' => $retention->get(), 'defaults' => $retention->defaults(), 'limits' => [
            'activity_min' => AuditRetention::MIN_ACTIVITY_DAYS, 'admin_min' => AuditRetention::MIN_ADMIN_DAYS, 'max' => AuditRetention::MAX_DAYS,
        ]]);
    }

    /**
     * Memperbarui masa retensi log aktivitas dan log admin serta mencatat perubahannya.
     *
     * @param  Request  $request  Payload `{ activity_days, admin_days }`
     * @param  AuditRetention  $retention  Layanan kebijakan retensi audit
     * @return JsonResponse Respons JSON pengaturan retensi terbaru
     */
    public function updateSettings(Request $request, AuditRetention $retention): JsonResponse
    {
        // [Tahap 1] Validasi batas minimal & maksimal hari retensi
        $data = $request->validate([
            'activity_days' => ['required', 'integer', 'min:'.AuditRetention::MIN_ACTIVITY_DAYS, 'max:'.AuditRetention::MAX_DAYS],
            'admin_days' => ['required', 'integer', 'min:'.AuditRetention::MIN_ADMIN_DAYS, 'max:'.AuditRetention::MAX_DAYS],
        ]);

        // [Tahap 2] Simpan pengaturan baru dan catat perubahan sebelum/sesudah ke log admin
        $before = $retention->get();
        $retention->set((int) $data['activity_days'], (int) $data['admin_days'], $request->user()->email);

        Audit::record(Audit::ADMIN, 'audit.settings_changed', 'Changed the audit retention', null, ['changes' => [
            'activity_days' => ['old' => $before['activity_days'], 'new' => (int) $data['activity_days']],
            'admin_days' => ['old' => $before['admin_days'], 'new' => (int) $data['admin_days']],
        ]], $request->user());

        return $this->settings($retention);
    }
}
