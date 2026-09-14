<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One vessel attendance, mirroring the tracker's lifecycle:
 * enquiry → ongoing (vessel arrived) → departed; lost = enquiry that died.
 */
class PortCall extends BaseModel
{
    use SoftDeletes;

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
}
