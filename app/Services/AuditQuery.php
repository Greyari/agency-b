<?php

namespace App\Services;

use App\Models\User;
use App\Support\Audit;
use App\Support\UserAgentParser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Spatie\Activitylog\Models\Activity;

/**
 * The audit trail as the admin screens and exports see it. Two scopes, never mixed:
 *   activity – sign-ins, record changes, exports (auth, data, export and the pre-existing 'default' rows)
 *   admin    – administration of users, roles and permissions
 * Read-only by construction: nothing in the API updates or deletes a row; only `audit:archive` removes
 * rows, and only after they have been written to an archive file.
 */
class AuditQuery
{
    public const SCOPES = ['activity', 'admin'];

    /**
     * Audit rows are never rewritten, so rows written before B3 still carry the class and the wording of the
     * time: App\Models\PortCall, "Port call updated". They are shown under the name the record has today.
     */
    private const LEGACY_JOB_ORDER = 'App\Models\PortCall';

    /** @return array<string, mixed> */
    public static function filterRules(): array
    {
        return [
            'scope' => ['nullable', Rule::in(self::SCOPES)],
            'user' => ['nullable', 'integer'],
            'event' => ['nullable', 'string', 'max:100'],
            'module' => ['nullable', Rule::in(['auth', 'data', 'export', 'admin'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Activity>
     */
    public function query(array $filters): Builder
    {
        $scope = $filters['scope'] ?? 'activity';

        return Activity::query()
            ->with('causer:id,name,email')
            ->when($scope === 'admin', fn (Builder $q) => $q->where('log_name', Audit::ADMIN))
            ->when($scope !== 'admin', fn (Builder $q) => $q->whereIn('log_name', Audit::ACTIVITY_LOGS))
            ->when(filled($filters['module'] ?? null), fn (Builder $q) => $q->whereIn('log_name', $filters['module'] === 'data' ? ['data', 'default'] : [$filters['module']]))
            ->when(filled($filters['user'] ?? null), fn (Builder $q) => $q->where('causer_type', User::class)->where('causer_id', (int) $filters['user']))
            ->when(filled($filters['event'] ?? null), fn (Builder $q) => $q->where('event', $filters['event']))
            ->when(filled($filters['from'] ?? null), fn (Builder $q) => $q->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay()))
            ->when(filled($filters['to'] ?? null), fn (Builder $q) => $q->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay()))
            ->when(filled($filters['search'] ?? null), fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereLike('description', '%'.$filters['search'].'%')
                ->orWhereLike('ip_address', '%'.$filters['search'].'%')
                ->orWhereLike('event', '%'.$filters['search'].'%')))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /** The filters present in a request, in the shape query() takes. @return array<string, mixed> */
    public function filtersFrom(Request $request): array
    {
        return array_filter($request->only(array_keys(self::filterRules())), fn ($v) => filled($v));
    }

    /** @return array<string, mixed> */
    public function present(Activity $activity): array
    {
        $device = UserAgentParser::parse($activity->user_agent);

        return [
            'id' => $activity->id,
            'module' => $activity->log_name === 'default' ? Audit::DATA : $activity->log_name,
            'event' => $activity->event,
            'description' => $activity->subject_type === self::LEGACY_JOB_ORDER
                ? (string) preg_replace('/^Port call\b/', 'Job order', $activity->description)
                : $activity->description,
            'causer' => $activity->causer ? ['id' => $activity->causer->id, 'name' => $activity->causer->name, 'email' => $activity->causer->email] : null,
            'subject_type' => match ($activity->subject_type) {
                null => null,
                self::LEGACY_JOB_ORDER => 'JobOrder',
                default => class_basename($activity->subject_type),
            },
            'subject_id' => $activity->subject_id,
            'ip_address' => $activity->ip_address,
            'browser' => $activity->user_agent ? $device['browser'].' · '.$device['platform'] : null,
            'changes' => $this->changes($activity),
            'properties' => Audit::sanitize($activity->properties?->except('changes')->toArray() ?? []),
            'created_at' => $activity->created_at?->toIso8601String(),
        ];
    }

    /**
     * Before/after pairs from either shape: this app's `properties.changes` ({field: {old,new}}) or spatie's own
     * `attribute_changes` ({attributes, old}) written by the models' LogsActivity trait.
     *
     * @return list<array{field: string, old: mixed, new: mixed}>
     */
    public function changes(Activity $activity): array
    {
        $out = [];

        foreach (($activity->properties['changes'] ?? []) as $field => $pair) {
            if (is_array($pair) && array_key_exists('new', $pair)) {
                $out[] = ['field' => (string) $field, 'old' => $pair['old'] ?? null, 'new' => $pair['new']];
            } elseif (is_array($pair) && (isset($pair['added']) || isset($pair['removed']))) {
                // The permission matrix: which roles gained or lost a capability.
                $out[] = ['field' => (string) $field, 'old' => $pair['removed'] ?? [], 'new' => $pair['added'] ?? []];
            }
        }

        $attributes = $activity->attribute_changes['attributes'] ?? [];
        $old = $activity->attribute_changes['old'] ?? [];
        foreach ($attributes as $field => $value) {
            $out[] = ['field' => (string) $field, 'old' => $old[$field] ?? null, 'new' => $value];
        }

        // A field that looks like a secret never shows its values, whichever shape the change came in.
        return array_map(
            fn (array $c) => Audit::isSecretKey($c['field']) ? ['field' => $c['field'], 'old' => '[redacted]', 'new' => '[redacted]'] : $c,
            $out,
        );
    }
}
