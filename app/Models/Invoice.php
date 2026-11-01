<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Invoice extends BaseModel
{
    use LogsActivity, SoftDeletes;

    public const TYPES = ['proforma', 'final'];

    public const CURRENCIES = ['USD', 'SGD', 'IDR'];

    public const STATUSES = ['draft', 'sent', 'paid'];

    /**
     * The date an invoice is reported under. invoice_date is optional, so an undated
     * invoice falls back to when it was sent, then to when it was created.
     */
    public const REPORT_DATE_SQL = 'DATE(COALESCE(invoices.invoice_date, invoices.sent_at, invoices.created_at))';

    protected $fillable = [
        'job_order_id', 'client_id', 'invoice_number', 'type', 'currency',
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

    public function jobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class);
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

    /** REPORT_DATE_SQL as a YYYY-MM month bucket, per database driver. */
    public static function reportMonthSql(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "STRFTIME('%Y-%m', ".self::REPORT_DATE_SQL.')'
            : 'TO_CHAR('.self::REPORT_DATE_SQL.", 'YYYY-MM')";
    }

    /**
     * Invoices that count as revenue: anything sent or paid, except a proforma whose
     * final (same AST.INV number, convert-to-final keeps it) has gone out — the final
     * supersedes it, and counting both would double the job.
     */
    public function scopeCountedAsRevenue(Builder $query): void
    {
        $query->where('invoices.status', '!=', 'draft')
            ->whereNot(fn (Builder $q) => $q
                ->where('invoices.type', 'proforma')
                ->whereExists(fn ($finals) => $finals->selectRaw('1')
                    ->from('invoices as finals')
                    ->whereColumn('finals.invoice_number', 'invoices.invoice_number')
                    ->where('finals.type', 'final')
                    ->where('finals.status', '!=', 'draft')
                    ->whereNull('finals.deleted_at')));
    }

    /** Restrict to a reporting period (inclusive Y-m-d bounds, either optional). */
    public function scopeInPeriod(Builder $query, ?string $from, ?string $to): void
    {
        $query->when($from, fn ($q, $v) => $q->whereRaw(self::REPORT_DATE_SQL.' >= ?', [$v]))
            ->when($to, fn ($q, $v) => $q->whereRaw(self::REPORT_DATE_SQL.' <= ?', [$v]));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'total'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA);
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
