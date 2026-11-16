<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Services\AuditQuery;
use Illuminate\Http\JsonResponse;
use Spatie\Activitylog\Models\Activity;

/**
 * The feed on the invoice screen: the rows of this invoice and of its CURRENT lines, newest first, at most 200. A line removed
 * from a draft is summarised by the invoice's own `updated` row and its rows stay on the Admin audit screen.
 *
 * `activity_log.subject_id` is a varchar that holds uuids and bigints, and `subject` is never eager-loaded: old rows name a
 * class that no longer exists (the old invoice-line attachments). Filter by bound values only, never by a join or whereHas against a uuid
 * column: PostgreSQL refuses `varchar = uuid`, SQLite does not.
 */
class InvoiceActivityController extends Controller
{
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
