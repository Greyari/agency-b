<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A dated price (or fee) for a catalog item: for one client, or for everyone when client_id is NULL, in one currency.
 * Periods are inclusive; a NULL valid_to is open-ended.
 *
 * valid_from / valid_to are `date` columns. The `date:Y-m-d` cast stores a plain 'Y-m-d' on the normal write path, but a
 * value written with a time part (a raw insert, an imported row) is kept as that text on SQLite. Compare them only
 * through whereDate(), never a raw `<=`: against such a value a raw comparison loses the boundary day on SQLite while
 * PostgreSQL passes.
 */
class ServiceItemPrice extends BaseModel
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['service_item_id', 'client_id', 'currency', 'unit_price', 'fee_pct', 'valid_from', 'valid_to', 'notes'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Service item price {$event}");
    }

    protected $fillable = ['service_item_id', 'client_id', 'currency', 'unit_price', 'fee_pct', 'valid_from', 'valid_to', 'notes'];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'fee_pct' => 'decimal:2',
            'valid_from' => 'date:Y-m-d',
            'valid_to' => 'date:Y-m-d',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ServiceItem::class, 'service_item_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }
}
