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
 * The audit trail screens (audit.view). Strictly read-only: there is no route that updates or deletes a row.
 * Exporting is itself recorded, and what an export contains goes through the same secret redaction as the screen.
 */
class AuditLogController extends Controller
{
    use ParsesLookupParams;

    public function __construct(private readonly AuditQuery $audit) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(AuditQuery::filterRules());

        $page = $this->audit->query($this->audit->filtersFrom($request))->paginate($this->perPage($request, 25, 100));
        $page->setCollection($page->getCollection()->map(fn (Activity $a) => $this->audit->present($a)));

        return response()->json($page);
    }

    /** Event names that exist in a scope, for the filter dropdown. */
    public function events(Request $request): JsonResponse
    {
        $request->validate(['scope' => ['nullable', Rule::in(AuditQuery::SCOPES)]]);

        $events = $this->audit->query(['scope' => $request->input('scope', 'activity')])
            ->reorder()->whereNotNull('event')->distinct()->orderBy('event')->pluck('event');

        return response()->json(['data' => $events]);
    }

    /* ── exports ───────────────────────────────────────────────────────────────── */

    public function export(Request $request): JsonResponse
    {
        $request->validate(AuditQuery::filterRules() + ['format' => ['required', Rule::in(['csv', 'pdf'])]]);

        $filters = $this->audit->filtersFrom($request);
        $rows = $this->audit->query($filters)->count();

        $export = AuditExport::create([
            'user_id' => $request->user()->id,
            'format' => $request->input('format'),
            'scope' => $filters['scope'] ?? 'activity',
            'filters' => array_diff_key($filters, ['scope' => 1]),
            'status' => 'queued',
        ]);

        Audit::record(Audit::EXPORT, 'audit.exported', 'Exported the audit trail', null, ['format' => $export->format, 'scope' => $export->scope, 'filters' => $export->filters, 'rows' => $rows], $request->user());

        // Small files are ready before the response is; big ones go to the queue worker and the SPA polls.
        $rows <= (int) config('agency.audit.sync_export_limit')
            ? BuildAuditExport::dispatchSync($export->id)
            : BuildAuditExport::dispatch($export->id);

        return response()->json($export->fresh()->toStatus(), 202);
    }

    public function exportStatus(AuditExport $export): JsonResponse
    {
        return response()->json($export->toStatus());
    }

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

    /* ── retention ─────────────────────────────────────────────────────────────── */

    public function settings(AuditRetention $retention): JsonResponse
    {
        return response()->json(['retention' => $retention->get(), 'defaults' => $retention->defaults(), 'limits' => [
            'activity_min' => AuditRetention::MIN_ACTIVITY_DAYS, 'admin_min' => AuditRetention::MIN_ADMIN_DAYS, 'max' => AuditRetention::MAX_DAYS,
        ]]);
    }

    public function updateSettings(Request $request, AuditRetention $retention): JsonResponse
    {
        $data = $request->validate([
            'activity_days' => ['required', 'integer', 'min:'.AuditRetention::MIN_ACTIVITY_DAYS, 'max:'.AuditRetention::MAX_DAYS],
            'admin_days' => ['required', 'integer', 'min:'.AuditRetention::MIN_ADMIN_DAYS, 'max:'.AuditRetention::MAX_DAYS],
        ]);

        $before = $retention->get();
        $retention->set((int) $data['activity_days'], (int) $data['admin_days'], $request->user()->email);

        Audit::record(Audit::ADMIN, 'audit.settings_changed', 'Changed the audit retention', null, ['changes' => [
            'activity_days' => ['old' => $before['activity_days'], 'new' => (int) $data['activity_days']],
            'admin_days' => ['old' => $before['admin_days'], 'new' => (int) $data['admin_days']],
        ]], $request->user());

        return $this->settings($retention);
    }
}
