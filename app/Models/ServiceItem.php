<?php

namespace App\Models;

use App\Enums\ServicePricingType;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One thing the agency sells (a launch boat trip, a visa, a crew change) and how it is priced. Prices live in
 * service_item_prices; the code is stable, the name may change.
 */
class ServiceItem extends BaseModel
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['category_id', 'code', 'name', 'pricing_type', 'unit', 'default_fee_pct', 'is_active'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Service item {$event}");
    }

    protected $fillable = ['category_id', 'code', 'name', 'pricing_type', 'unit', 'default_fee_pct', 'is_active'];

    protected function casts(): array
    {
        return [
            'pricing_type' => ServicePricingType::class,
            'is_active' => 'boolean',
            'default_fee_pct' => 'decimal:2',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(InvoiceLineCategory::class, 'category_id');
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ServiceItemPrice::class);
    }
}
