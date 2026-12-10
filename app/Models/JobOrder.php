<?php

namespace App\Models;

use App\Services\DocumentNumbers;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ============================================================================
 * Class JobOrder
 * ============================================================================
 * Deskripsi: Model Eloquent untuk satu kunjungan kapal (vessel attendance)
 *            mengikuti siklus tracker operasional:
 *            `enquiry` -> `ongoing` (kapal tiba) -> `departed`; `lost` = enquiry batal.
 *
 * ALUR KERJA & PENOMORAN (NUMBERING FLOW):
 * 1. Hook `static::creating` otomatis mengalokasikan `jo_number` dari `DocumentNumbers`
 *    (mengabaikan nilai manual; harus dipanggil dalam `DB::transaction`).
 * 2. Format nomor: `NNNN/AST.JO/YYYY` melalui `JobOrder::formatNumber()`.
 * 3. `currencyLocked()` mengunci perubahan mata uang setelah ada item atau invoice.
 * ============================================================================
 */
class JobOrder extends BaseModel
{
    use LogsActivity, SoftDeletes;

    // ============================================================================
    // 1. KONSTANTA, ATRIBUT & AUDIT (CONSTANTS, ATTRIBUTES & AUDIT)
    // ============================================================================

    /** Daftar status siklus hidup job order yang valid. */
    public const STATUSES = ['enquiry', 'appointed', 'ongoing', 'departed', 'lost'];

    /** Daftar jenis pergerakan kunjungan kapal yang valid. */
    public const CALL_TYPES = ['in', 'out', 'in_out', 'shifting'];

    /** Label human-readable jenis kunjungan untuk penyusunan `subject` PDF. */
    private const CALL_TYPE_LABELS = [
        'in' => 'In',
        'out' => 'Out',
        'in_out' => 'In & Out',
        'shifting' => 'Shifting',
    ];

    /** @var list<string> */
    protected $fillable = [
        'agency_vessel_id', 'vessel_name', 'secondary_vessel_id', 'secondary_vessel_name',
        'call_type', 'subject', 'owner_id', 'owner_name', 'status', 'appointed_at', 'eta', 'etd', 'ata', 'atd',
        'location', 'superintendent', 'notes', 'marketing_pic_id', 'ops_pic_id', 'currency',
    ];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'appointed_at' => 'datetime',
            'eta' => 'date:Y-m-d',
            'etd' => 'date:Y-m-d',
            'ata' => 'datetime',
            'atd' => 'datetime',
        ];
    }

    /**
     * Konfigurasi pencatatan audit Spatie Activitylog untuk job order.
     *
     * @return LogOptions Opsi logging perubahan atribut kotor
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'jo_number', 'vessel_name', 'secondary_vessel_id', 'secondary_vessel_name',
                'call_type', 'subject', 'owner_id', 'owner_name', 'status', 'appointed_at', 'eta', 'etd',
                'location', 'superintendent', 'pic_internal', 'notes', 'marketing_pic_id',
                'ops_pic_id', 'currency', 'ata', 'atd',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Job order {$event}");
    }

    // ============================================================================
    // 2. MODEL HOOKS & PENOMORAN (LIFECYCLE HOOKS)
    // ============================================================================

    /**
     * Mendaftarkan hook pembuatan model untuk pengisian nomor JO otomatis.
     */
    protected static function booted(): void
    {
        // Every job order is numbered by the counter, whoever creates it: the API, the E2E seeder, a test. A
        // supplied value is overwritten (numbers only come from document_counters). The hook joins the caller's
        // transaction when there is one, so call create() inside DB::transaction: a failed insert outside one burns
        // its number. Raw inserts bypass it; none exist.
        static::creating(function (JobOrder $jobOrder): void {
            $year = DocumentNumbers::yearOf($jobOrder->created_at ?? now());

            $jobOrder->jo_number = self::formatNumber(app(DocumentNumbers::class)->next(DocumentNumbers::JOB_ORDER, $year), $year);
        });
    }

    /**
     * Memformat nomor urut job order: `NNNN/AST.JO/YYYY` (melebar otomatis di atas 9999).
     *
     * @param  int  $sequence  Nomor urut counter tahunan
     * @param  int  $year  Tahun kalender 4 digit
     * @return string Nomor job order terformat
     */
    public static function formatNumber(int $sequence, int $year): string
    {
        return sprintf('%04d/AST.JO/%d', $sequence, $year);
    }

    // ============================================================================
    // 3. RELASI ELOQUENT & HELPER DOMAIN (RELATIONSHIPS & HELPERS)
    // ============================================================================

    /**
     * Kapal yang berkunjung pada job order ini.
     *
     * @return BelongsTo<AgencyVessel, $this>
     */
    public function vessel(): BelongsTo
    {
        return $this->belongsTo(AgencyVessel::class, 'agency_vessel_id');
    }

    /**
     * Kapal kedua / tongkang (towed barge) pada kombinasi tug + barge.
     *
     * @return BelongsTo<AgencyVessel, $this>
     */
    public function secondaryVessel(): BelongsTo
    {
        return $this->belongsTo(AgencyVessel::class, 'secondary_vessel_id');
    }

    /**
     * Menyusun teks `subject` standar dari nama kapal utama, tongkang, dan tipe call.
     *
     * @param  string|null  $vesselName  Nama kapal utama
     * @param  string|null  $secondaryVesselName  Nama tongkang/kapal kedua opsional
     * @param  string|null  $callType  Jenis call (`in`, `out`, `in_out`, `shifting`)
     * @return string|null Subjek terkomposisi atau `null` bila nama kapal kosong
     */
    public static function composeSubject(?string $vesselName, ?string $secondaryVesselName = null, ?string $callType = null): ?string
    {
        $primary = trim((string) $vesselName);

        if ($primary === '') {
            return null;
        }

        $secondary = filled($secondaryVesselName) ? trim((string) $secondaryVesselName) : null;
        $base = $secondary !== null ? "{$primary} / {$secondary}" : $primary;
        $label = $callType !== null ? (self::CALL_TYPE_LABELS[$callType] ?? null) : null;

        return $label !== null ? "{$base} ({$label})" : $base;
    }

    /**
     * Klien/principal pemilik job order.
     *
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'owner_id');
    }

    /**
     * PIC marketing internal yang menangani job order.
     *
     * @return BelongsTo<User, $this>
     */
    public function marketingPic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marketing_pic_id');
    }

    /**
     * PIC operasional internal yang menangani job order.
     *
     * @return BelongsTo<User, $this>
     */
    public function opsPic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ops_pic_id');
    }

    /**
     * Catatan follow-up terbaru terlebih dahulu.
     *
     * @return HasMany<FollowUp, $this>
     */
    public function followUps(): HasMany
    {
        return $this->hasMany(FollowUp::class)->orderByDesc('follow_up_date');
    }

    /**
     * Seluruh invoice yang terhubung dengan job order ini.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Seluruh item job sheet pada job order ini.
     *
     * @return HasMany<JobOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(JobOrderItem::class)->orderBy('sort_order')->orderBy('service_date')->orderBy('created_at')->orderBy('id');
    }

    /**
     * Daftar kru kapal (`job_order_crew`) yang tercatat pada kunjungan kapal ini.
     *
     * @return HasMany<JobOrderCrew, $this>
     */
    public function crew(): HasMany
    {
        return $this->hasMany(JobOrderCrew::class)->orderBy('sort_order')->orderBy('created_at')->orderBy('id');
    }

    /**
     * Menentukan apakah mata uang job order sudah terkunci karena memiliki item
     * job sheet atau invoice (termasuk status `void` karena sudah tercetak).
     *
     * @return bool True jika mata uang tidak lagi dapat diubah
     */
    public function currencyLocked(): bool
    {
        return $this->items()->exists() || $this->invoices()->exists();
    }
}
