<?php

namespace App\Models;

use App\Support\Audit;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * An invoice built from a job order's job sheet (spec §5.2, §5.3): draft → sent → paid, or sent → void when it is revised.
 *
 * It has no client and no cached total: the client is the job order's and the total is the sum of the lines. A draft holds no
 * number until it is issued (InvoiceLifecycle). What the client received is frozen in `issue_snapshot`, so a PDF downloaded
 * next year still shows the address and the bank account of the day it went out. Only a draft is ever deleted, for good.
 */
class Invoice extends BaseModel
{
    use LogsActivity;

    public const TYPES = ['pre_departure', 'additional'];

    /** Also the currencies of a client, a catalog price and a job order. */
    public const CURRENCIES = ['USD', 'SGD', 'IDR'];

    public const STATUSES = ['draft', 'sent', 'paid', 'void'];

    /** What counts as billed against a job sheet item (spec §5.2). */
    public const BILLED_STATUSES = ['draft', 'sent', 'paid'];

    /** What counts as revenue (spec §5.4). */
    public const REVENUE_STATUSES = ['sent', 'paid'];

    public const ROMAN_MONTHS = [1 => 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

    /** The largest real invoice has 429 lines; dompdf at 500 stays well inside the container's memory and the 45 s proxy limit. */
    public const MAX_LINES = 500;

    protected $fillable = [
        'job_order_id', 'type', 'status', 'invoice_number', 'revision', 'revises_invoice_id', 'currency',
        'invoice_date', 'due_date', 'bank_account_id', 'issued_at', 'issued_by', 'paid_at', 'voided_at', 'void_reason',
        'issue_snapshot', 'notes',
    ];

    protected $hidden = ['issue_snapshot', 'lines_sum'];

    /** `total` reads the lines or the `lines_sum` alias, `billed_to` the job order: eager-load them before serialising a list. */
    protected $appends = ['display_number', 'total', 'billed_to'];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'invoice_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'issued_at' => 'datetime',
            'paid_at' => 'datetime',
            'voided_at' => 'datetime',
            'issue_snapshot' => 'array',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Never issue_snapshot: a copy of the company, the client and the bank account does not belong in the trail.
        return LogOptions::defaults()
            ->logOnly([
                'job_order_id', 'type', 'status', 'invoice_number', 'revision', 'revises_invoice_id', 'currency', 'invoice_date', 'due_date',
                'bank_account_id', 'issued_at', 'issued_by', 'paid_at', 'voided_at', 'void_reason', 'notes',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Invoice {$event}");
    }

    public function jobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('sort_order')->orderBy('id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /** Named `issuer`: a relation called issuedBy would overwrite the `issued_by` key in the JSON. */
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** The version this one replaces. */
    public function revises(): BelongsTo
    {
        return $this->belongsTo(self::class, 'revises_invoice_id');
    }

    /** The version that replaces this one. */
    public function revisedBy(): HasOne
    {
        return $this->hasOne(self::class, 'revises_invoice_id');
    }

    /**
     * The filters of GET invoices and GET invoices/export, already validated (InvoiceController::filterRules). Dates are
     * compared with whereDate, never as strings: SQLite keeps a time part if one was ever written.
     *
     * @param  Builder<Invoice>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<Invoice>
     */
    public function scopeFiltered(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['status'] ?? null, fn ($q, $value) => $q->where('status', $value))
            ->when($filters['type'] ?? null, fn ($q, $value) => $q->where('type', $value))
            ->when($filters['currency'] ?? null, fn ($q, $value) => $q->where('currency', $value))
            ->when($filters['jobOrderId'] ?? null, fn ($q, $value) => $q->where('job_order_id', $value))
            ->when($filters['clientId'] ?? null, fn ($q, $value) => $q->whereHas('jobOrder', fn ($jo) => $jo->where('owner_id', $value)))
            ->when($filters['from'] ?? null, fn ($q, $value) => $q->whereDate('invoice_date', '>=', $value))
            ->when($filters['to'] ?? null, fn ($q, $value) => $q->whereDate('invoice_date', '<=', $value))
            ->when($filters['search'] ?? null, fn ($q, $value) => $q->where(fn ($inner) => $inner
                ->whereLike('invoice_number', "%{$value}%")
                ->orWhereHas('jobOrder', fn ($jo) => $jo
                    ->whereLike('jo_number', "%{$value}%")
                    ->orWhereLike('vessel_name', "%{$value}%")
                    ->orWhereLike('owner_name', "%{$value}%"))));
    }

    /** The number as printed, with -R{revision} from the first revision on. A revision draft already shows it. */
    protected function displayNumber(): Attribute
    {
        return Attribute::get(function (): ?string {
            $number = $this->attributes['invoice_number'] ?? null;

            if ($number === null) {
                return null;
            }

            return $this->revision > 0 ? "{$number}-R{$this->revision}" : $number;
        });
    }

    /** The sum of the lines as a two-decimal string, from the `lines_sum` alias when the query brought it (NULL for no lines). */
    protected function total(): Attribute
    {
        return Attribute::get(fn (): string => Money::format(array_key_exists('lines_sum', $this->attributes)
            ? Money::of($this->attributes['lines_sum'] ?? 0)
            : Money::sum($this->lines->pluck('amount'))));
    }

    /** Who it was printed for once issued; until then the job order's client as it reads now. */
    protected function billedTo(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->issue_snapshot['client']['name'] ?? $this->jobOrder?->owner_name);
    }

    /** The only place the format lives: NNNN/AST.INV/<roman month>/YYYY, four digits that widen past 9999 instead of capping. */
    public static function formatNumber(int $sequence, CarbonInterface $invoiceDate): string
    {
        return sprintf('%04d/AST.INV/%s/%d', $sequence, self::ROMAN_MONTHS[(int) $invoiceDate->format('n')], (int) $invoiceDate->format('Y'));
    }
}
