<?php

namespace App\Models;

use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Illuminate\Database\Eloquent\SoftDeletes;

class InvoiceLine extends BaseModel
{
    use LogsActivity, SoftDeletes;
    protected $fillable = ['invoice_id', 'description', 'amount', 'sort_order', 'category_id', 'cost'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'sort_order' => 'integer', 'cost' => 'decimal:2'];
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
            ->dontLogEmptyChanges();
    }
}
