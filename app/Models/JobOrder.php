<?php

namespace App\Models;

use App\Services\DocumentNumbers;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One vessel attendance, mirroring the tracker's lifecycle:
 * enquiry → ongoing (vessel arrived) → departed; lost = enquiry that died.
 */
class JobOrder extends BaseModel
{
    use LogsActivity, SoftDeletes;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['jo_number', 'vessel_name', 'owner_id', 'owner_name', 'status', 'eta', 'etd', 'location', 'superintendent', 'pic_internal', 'notes', 'marketing_pic_id', 'ops_pic_id', 'currency', 'ata', 'atd'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Job order {$event}");
    }

    public const STATUSES = ['enquiry', 'ongoing', 'departed', 'lost'];

    protected $fillable = [
        'agency_vessel_id', 'vessel_name', 'owner_id', 'owner_name', 'status', 'eta', 'etd', 'ata', 'atd',
        'location', 'superintendent', 'notes', 'marketing_pic_id', 'ops_pic_id', 'currency',
    ];

    protected function casts(): array
    {
        return [
            'eta' => 'date:Y-m-d',
            'etd' => 'date:Y-m-d',
            'ata' => 'datetime',
            'atd' => 'datetime',
        ];
    }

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

    /** The only place the format lives: NNNN/AST.JO/YYYY, four digits that widen past 9999 instead of capping. */
    public static function formatNumber(int $sequence, int $year): string
    {
        return sprintf('%04d/AST.JO/%d', $sequence, $year);
    }

    public function vessel(): BelongsTo
    {
        return $this->belongsTo(AgencyVessel::class, 'agency_vessel_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'owner_id');
    }

    public function marketingPic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marketing_pic_id');
    }

    public function opsPic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ops_pic_id');
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(FollowUp::class)->orderByDesc('follow_up_date');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** True once Finance has real work on it: an invoice with lines, or any invoice that left draft. */
    public function hasBillableInvoices(): bool
    {
        return $this->invoices()
            ->where(fn ($q) => $q->where('status', '!=', 'draft')->orWhereHas('lines'))
            ->exists();
    }

    /**
     * The draft PR requests land on: the oldest proforma still in draft. Finance may
     * renumber it at any time, so it is found by status, never by its DRAFT- placeholder.
     */
    public function requestDraft(): ?Invoice
    {
        return $this->invoices()
            ->where('type', 'proforma')
            ->where('status', 'draft')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
    }

    /**
     * Open an empty draft proforma under a placeholder number Finance replaces later.
     * Every job order gets one at creation; a PR request opens another once the
     * previous ones have all been sent.
     */
    public function openDraft(?string $createdBy): Invoice
    {
        $invoice = $this->invoices()->create([
            'invoice_number' => 'DRAFT-'.Str::uuid(),
            'type' => 'proforma',
            'status' => 'draft',
            'currency' => $this->currency ?? 'USD',
            'total' => 0,
        ]);
        $invoice->created_by = $createdBy;
        $invoice->save();

        return $invoice;
    }
}
