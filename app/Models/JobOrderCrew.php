<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ============================================================================
 * Class JobOrderCrew
 * ============================================================================
 * Deskripsi: Model Eloquent untuk daftar kru kapal (`job_order_crew`) yang
 *            tercatat pada satu kunjungan kapal (`JobOrder`), dipakai sebagai
 *            sumber pilih-banyak saat membuat baris tagihan crewing secara massal.
 * ============================================================================
 */
class JobOrderCrew extends BaseModel
{
    use LogsActivity;

    /** Daftar peran kru yang umum digunakan pada keagenan pelabuhan. */
    public const ROLE_TYPES = ['on_signer', 'off_signer', 'visitor', 'other'];

    /** @var string */
    protected $table = 'job_order_crew';

    /** @var list<string> */
    protected $fillable = [
        'job_order_id',
        'name',
        'role_type',
        'nationality',
        'passport_no',
        'notes',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['job_order_id', 'name', 'role_type', 'nationality', 'passport_no', 'notes', 'sort_order'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Job order crew {$event}");
    }

    /**
     * Job order pemilik daftar kru ini.
     *
     * @return BelongsTo<JobOrder, $this>
     */
    public function jobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class);
    }
}
