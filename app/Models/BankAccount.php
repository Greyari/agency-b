<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * An account an invoice can be paid into. At most one default per currency (a partial unique index). Issuing takes the active
 * default of the invoice's currency and freezes a copy of it on the invoice (`issue_snapshot`).
 */
class BankAccount extends BaseModel
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['currency', 'bank_name', 'account_name', 'account_number', 'swift_code', 'branch', 'is_default', 'is_active'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Bank account {$event}");
    }

    protected $fillable = ['currency', 'bank_name', 'account_name', 'account_number', 'swift_code', 'branch', 'is_default', 'is_active'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'is_active' => 'boolean'];
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
