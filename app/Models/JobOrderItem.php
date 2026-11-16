<?php

namespace App\Models;

use App\Enums\JobOrderItemSource;
use App\Enums\PriceSource;
use App\Enums\ServicePricingType;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One line of a job order's job sheet: a thing the agency does or buys for the call, priced from the catalog when it was
 * added (a snapshot: the catalog and the service date are not consulted again), with the receipts behind its cost.
 *
 * `billing_amount` is what B6 will bill. For a fixed-unit or cost-plus item it is computed (JobSheetPricing) until a person
 * types another amount, which sets `billing_overridden`; for an ad-hoc item or one without a catalog item it is always typed.
 *
 * Cost and fee are for roles that hold `costs.view`: a controller that answers with an item hides them for everyone else
 * (JobOrderItemController). The audit trail keeps both, but it is Admin-only, and Admin always holds costs.view.
 */
class JobOrderItem extends BaseModel
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'job_order_id', 'service_item_id', 'category_id', 'description', 'source', 'service_date', 'qty', 'unit_price', 'cost',
                'fee_pct', 'billing_amount', 'billing_overridden', 'price_source', 'price_override_reason', 'requested_by', 'created_by',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Job sheet item {$event}");
    }

    protected $fillable = [
        'job_order_id', 'service_item_id', 'category_id', 'description', 'source', 'service_date', 'qty', 'unit_price', 'cost',
        'fee_pct', 'billing_amount', 'billing_overridden', 'price_source', 'price_override_reason', 'requested_by', 'created_by',
    ];

    protected $appends = ['pricing_status'];

    protected function casts(): array
    {
        return [
            'source' => JobOrderItemSource::class,
            'price_source' => PriceSource::class,
            'service_date' => 'date:Y-m-d',
            'qty' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'cost' => 'decimal:2',
            'fee_pct' => 'decimal:2',
            'billing_amount' => 'decimal:2',
            'billing_overridden' => 'boolean',
        ];
    }

    /**
     * Where the item stands on its way to a bill: `awaiting_cost` (a cost-plus item Finance has not costed yet),
     * `awaiting_price` (nothing to bill yet), or `ready`.
     */
    protected function pricingStatus(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->serviceItem?->pricing_type === ServicePricingType::CostPlusPercent && $this->cost === null) {
                return 'awaiting_cost';
            }

            return $this->billing_amount === null ? 'awaiting_price' : 'ready';
        });
    }

    public function jobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class);
    }

    public function serviceItem(): BelongsTo
    {
        return $this->belongsTo(ServiceItem::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(InvoiceLineCategory::class, 'category_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(JobOrderItemAttachment::class)->orderBy('created_at')->orderBy('id');
    }

    /** Every line that names this item, on invoices of any status: while one exists the item cannot be deleted. */
    public function invoiceLines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
