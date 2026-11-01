<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Agency client/principal — the LOCAL system of record (self-contained by
 * owner decision 2026-07-15).
 */
class Client extends BaseModel
{
    use LogsActivity, SoftDeletes;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'legal_name', 'billing_address', 'contact_name', 'contact_email', 'contact_phone', 'is_active', 'default_currency', 'payment_terms_days'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Client {$event}");
    }

    protected $fillable = [
        'name', 'legal_name', 'billing_address', 'contact_name',
        'contact_email', 'contact_phone', 'synced_at', 'is_active', 'default_currency', 'payment_terms_days',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'synced_at' => 'datetime',
            'payment_terms_days' => 'integer',
        ];
    }

    public function jobOrders(): HasMany
    {
        return $this->hasMany(JobOrder::class, 'owner_id');
    }
}
