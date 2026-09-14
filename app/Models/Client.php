<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Agency client/principal — the LOCAL system of record (self-contained by
 * owner decision 2026-07-15). `master_owner_id` is a leftover of the Master
 * Data hub retired on 2026-09-10; nothing writes it any more.
 */
class Client extends BaseModel
{
    use SoftDeletes;

    protected $fillable = [
        'name', 'legal_name', 'billing_address', 'contact_name',
        'contact_email', 'contact_phone', 'master_owner_id', 'synced_at', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    public function portCalls(): HasMany
    {
        return $this->hasMany(PortCall::class, 'owner_id');
    }
}
