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
 * ============================================================================
 * Class AuditQuery
 * ============================================================================
 * Deskripsi: Layanan query dan presenter jejak audit (read-only) untuk layar
 *            administrasi serta ekspor. Memisahkan dua lingkup secara tegas:
 *            - `activity`: login, perubahan data, ekspor (`auth`, `data`, `export`, `default`)
 *            - `admin`   : administrasi pengguna, role, dan izin.
 *
 * ALUR KERJA (QUERY & PRESENTATION FLOW):
 * 1. `filterRules()` / `filtersFrom()` : Validasi & ekstraksi parameter filter API.
 * 2. `query()`   : Membangun query `Activity` terfilter menurut scope, modul, user, tanggal, dan cari.
 * 3. `present()` : Menormalkan entri legacy (`PortCall` -> `JobOrder`), mem-parse browser,
 *                  mengekstrak `changes`, dan menyensor kunci rahasia melalui `Audit::sanitize()`.
 * ============================================================================
 */
class AuditQuery
{
    // ============================================================================
    // 1. KONSTANTA & ATURAN FILTER (CONSTANTS & VALIDATION)
    // ============================================================================

    /** Lingkup log audit yang terpisah. */
    public const SCOPES = ['activity', 'admin'];

    /**
     * Nama model lama pra-B3 yang masih tersimpan di baris audit historis (ditampilkan sebagai `JobOrder`).
     */
    private const LEGACY_JOB_ORDER = 'App\Models\PortCall';

    /**
     * Mengembalikan aturan validasi Laravel untuk parameter filter daftar & ekspor audit.
     *
     * @return array<string, mixed> Aturan validasi filter
     */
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

    // ============================================================================
    // 2. PENYUSUNAN QUERY & EKSTRAKSI FILTER (QUERY BUILDER)
    // ============================================================================

    /**
     * Menyusun query builder `Activity` berurutan terbaru berdasarkan filter.
     *
     * @param  array<string, mixed>  $filters  Filter tervalidasi
     * @return Builder<Activity> Query builder Spatie Activity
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

    /**
     * Mengekstrak hanya parameter filter yang terisi dari request dalam format `query()`.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return array<string, mixed> Filter aktif
     */
    public function filtersFrom(Request $request): array
    {
        return array_filter($request->only(array_keys(self::filterRules())), fn ($v) => filled($v));
    }

    // ============================================================================
    // 3. PRESENTASI BARIS & PERUBAHAN FIELD (PRESENTATION)
    // ============================================================================

    /**
     * Mengubah model `Activity` menjadi array JSON standar untuk API dan ekspor.
     *
     * @param  Activity  $activity  Model Spatie Activity
     * @return array<string, mixed> Representasi terstruktur entri audit
     */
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
     * Mengambil pasangan nilai sebelum/sesudah baik dari `properties.changes` maupun
     * `attribute_changes` milik trait `LogsActivity`, lalu menyensor field rahasia.
     *
     * @param  Activity  $activity  Entri log
     * @return list<array{field: string, old: mixed, new: mixed}> Daftar perubahan field
     */
    public function changes(Activity $activity): array
    {
        $out = [];

        // [Tahap 1] Baca perubahan eksplisit dari properties.changes (termasuk diff matrix izin)
        foreach (($activity->properties['changes'] ?? []) as $field => $pair) {
            if (is_array($pair) && array_key_exists('new', $pair)) {
                $out[] = ['field' => (string) $field, 'old' => $pair['old'] ?? null, 'new' => $pair['new']];
            } elseif (is_array($pair) && (isset($pair['added']) || isset($pair['removed']))) {
                // The permission matrix: which roles gained or lost a capability.
                $out[] = ['field' => (string) $field, 'old' => $pair['removed'] ?? [], 'new' => $pair['added'] ?? []];
            }
        }

        // [Tahap 2] Gabungkan perubahan atribut Eloquent dari LogsActivity trait
        $attributes = $activity->attribute_changes['attributes'] ?? [];
        $old = $activity->attribute_changes['old'] ?? [];
        foreach ($attributes as $field => $value) {
            $out[] = ['field' => (string) $field, 'old' => $old[$field] ?? null, 'new' => $value];
        }

        // [Tahap 3] Pastikan nilai kolom sensitif selalu tersensor
        // A field that looks like a secret never shows its values, whichever shape the change came in.
        return array_map(
            fn (array $c) => Audit::isSecretKey($c['field']) ? ['field' => $c['field'], 'old' => '[redacted]', 'new' => '[redacted]'] : $c,
            $out,
        );
    }
}
