<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class InvoiceLine extends BaseModel
{
    use LogsActivity, SoftDeletes;

    protected $fillable = ['invoice_id', 'description', 'amount', 'sort_order', 'category_id', 'cost'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'sort_order' => 'integer', 'cost' => 'decimal:2'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function category()
    {
        return $this->belongsTo(InvoiceLineCategory::class, 'category_id');
    }

    public function attachments()
    {
        return $this->hasMany(InvoiceLineAttachment::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['amount', 'cost', 'category_id', 'invoice_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA);
    }
}
