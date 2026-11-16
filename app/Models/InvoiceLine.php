<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One line of an invoice: a portion of a job sheet item (`amount` > 0), or a discount (no item, `amount` < 0).
 *
 * `amount` is the money Finance chose and never changes by itself. `qty`, `unit_price` and `category_id` are copied from the
 * item when the line is saved, and `qty` and `unit_price` once more when the invoice is issued. After that it is a copy.
 * There is no cost here: cost lives on the item and is shown only to roles that hold `costs.view`.
 */
class InvoiceLine extends BaseModel
{
    use LogsActivity;

    protected $fillable = ['invoice_id', 'job_order_item_id', 'description', 'qty', 'unit_price', 'amount', 'category_id', 'sort_order'];

    protected $appends = ['is_discount'];

    protected function casts(): array
    {
        return ['qty' => 'decimal:3', 'unit_price' => 'decimal:2', 'amount' => 'decimal:2', 'sort_order' => 'integer'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['invoice_id', 'job_order_item_id', 'description', 'qty', 'unit_price', 'amount', 'category_id', 'sort_order'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Invoice line {$event}");
    }

    protected function isDiscount(): Attribute
    {
        return Attribute::get(fn (): bool => $this->job_order_item_id === null);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(JobOrderItem::class, 'job_order_item_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(InvoiceLineCategory::class, 'category_id');
    }
}
