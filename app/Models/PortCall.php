<?php

namespace App\Models;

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
class PortCall extends BaseModel
{
    use LogsActivity, SoftDeletes;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['vessel_name', 'owner_id', 'owner_name', 'status', 'eta', 'etd', 'location', 'superintendent', 'pic_internal', 'notes'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Port call {$event}");
    }

    public const STATUSES = ['enquiry', 'ongoing', 'departed', 'lost'];

    protected $fillable = [
        'agency_vessel_id', 'vessel_name', 'owner_id', 'owner_name',
        'status', 'eta', 'etd', 'location', 'superintendent', 'pic_internal', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'eta' => 'date:Y-m-d',
            'etd' => 'date:Y-m-d',
        ];
    }

    public function vessel(): BelongsTo
    {
        return $this->belongsTo(AgencyVessel::class, 'agency_vessel_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'owner_id');
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(FollowUp::class)->orderByDesc('follow_up_date');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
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
     * Every port call gets one at creation; a PR request opens another once the
     * previous ones have all been sent.
     */
    public function openDraft(?string $createdBy): Invoice
    {
        $invoice = $this->invoices()->create([
            'invoice_number' => 'DRAFT-'.Str::uuid(),
            'type' => 'proforma',
            'status' => 'draft',
            'currency' => 'USD',
            'total' => 0,
        ]);
        $invoice->created_by = $createdBy;
        $invoice->save();

        return $invoice;
    }
}
