<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ============================================================================
 * Class InvoicePayment
 * ============================================================================
 * Deskripsi: Model Eloquent untuk catatan pembayaran cicilan/termin invoice
 *            (`invoice_payments`). Mendukung pembayaran parsial multi-termin
 *            (mis. 50% DP + 50% pelunasan, atau 3+ cicilan) dengan sinkronisasi
 *            otomatis `paid_amount`, `balance_due`, dan status `paid` pada invoice.
 * ============================================================================
 */
class InvoicePayment extends BaseModel
{
    use LogsActivity;

    /** @var list<string> */
    protected $fillable = [
        'invoice_id',
        'payment_date',
        'amount',
        'bank_account_id',
        'reference',
        'notes',
        'recorded_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['invoice_id', 'payment_date', 'amount', 'bank_account_id', 'reference', 'notes', 'recorded_by'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Invoice payment {$event}");
    }

    /**
     * Invoice induk yang dibayar.
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Rekening bank penerima pembayaran (opsional).
     *
     * @return BelongsTo<BankAccount, $this>
     */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /**
     * Pengguna internal yang mencatat pembayaran ini.
     *
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
