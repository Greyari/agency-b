<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Invoice extends BaseModel
{
    use SoftDeletes, LogsActivity;

    public const TYPES = ['proforma', 'final'];

    public const CURRENCIES = ['USD', 'SGD', 'IDR'];

    public const STATUSES = ['draft', 'sent', 'paid'];

    protected $fillable = [
        'port_call_id', 'client_id', 'invoice_number', 'type', 'currency',
        'invoice_date', 'billed_to', 'status', 'total', 'notes', 'sent_at', 'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date:Y-m-d',
            'total' => 'decimal:2',
            'sent_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function portCall(): BelongsTo
    {
        return $this->belongsTo(PortCall::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('sort_order');
    }

    public function recalculateTotal(): void
    {
        $this->update(['total' => (string) $this->lines()->sum('amount')]);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'total'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    protected static function booted(): void
    {
        static::deleting(function (Invoice $invoice) {
            $invoice->lines()->each(function ($line) {
                $line->delete();
            });
        });

        static::restoring(function (Invoice $invoice) {
            $invoice->lines()->withTrashed()->get()->each(function ($line) {
                $line->restore();
            });
        });
    }
}
