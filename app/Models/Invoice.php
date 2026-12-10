<?php

namespace App\Models;

use App\Support\Audit;
use App\Support\Money;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ============================================================================
 * Class Invoice
 * ============================================================================
 * Deskripsi: Model Eloquent untuk tagihan/invoice yang disusun dari job sheet
 *            job order (spec §5.2, §5.3): `draft` -> `sent` -> `paid`, atau
 *            `sent` -> `void` saat direvisi.
 *
 * ALUR KERJA & ATURAN DOMAIN (INVOICE LIFECYCLE):
 * 1. Tidak menyimpan kolom `client_id` atau `total` tercache: klien diambil dari
 *    `jobOrder` dan total dihitung dari penjumlahan baris (`lines` / `lines_sum`).
 * 2. Draft belum memiliki `invoice_number` hingga diterbitkan (`InvoiceLifecycle`).
 * 3. Saat terbit, snapshot perusahaan, klien, dan rekening bank dibekukan pada
 *    `issue_snapshot` agar PDF di masa depan identik dengan dokumen yang dikirim.
 * 4. Hanya invoice berstatus `draft` yang boleh dihapus permanen.
 * ============================================================================
 */
class Invoice extends BaseModel
{
    use LogsActivity;

    // ============================================================================
    // 1. KONSTANTA DOMAIN (CONSTANTS)
    // ============================================================================

    /** Jenis invoice yang didukung sistem (`proforma` dikecualikan dari revenue & kunci over-billing). */
    public const TYPES = ['pre_departure', 'additional', 'proforma'];

    /** Mata uang resmi untuk klien, harga katalog, job order, dan invoice. */
    public const CURRENCIES = ['USD', 'SGD', 'IDR'];

    /** Daftar status siklus hidup invoice. */
    public const STATUSES = ['draft', 'sent', 'paid', 'void'];

    /** Status yang dihitung sebagai sudah ditagihkan terhadap item job sheet (spec §5.2). */
    public const BILLED_STATUSES = ['draft', 'sent', 'paid'];

    /** Status yang dihitung sebagai pendapatan/revenue (spec §5.4). */
    public const REVENUE_STATUSES = ['sent', 'paid'];

    /** Peta bulan Romawi untuk format nomor invoice resmi. */
    public const ROMAN_MONTHS = [1 => 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

    /** Batas baris maksimal per invoice (mendukung invoice operasional & anak handling fee). */
    public const MAX_LINES = 1000;

    // ============================================================================
    // 2. KONFIGURASI ATRIBUT, CASTING & AUDIT (ATTRIBUTES, CASTS & AUDIT)
    // ============================================================================

    /** @var list<string> */
    protected $fillable = [
        'job_order_id', 'type', 'status', 'invoice_number', 'revision', 'revises_invoice_id', 'currency',
        'invoice_date', 'due_date', 'bank_account_id', 'less_proforma_id', 'advance_deduction',
        'issued_at', 'issued_by', 'paid_at', 'voided_at', 'void_reason', 'issue_snapshot', 'notes',
    ];

    /** @var list<string> */
    protected $hidden = ['issue_snapshot', 'lines_sum', 'payments_sum'];

    /** `subtotal` & `total` read `lines`/`lines_sum` (`total` = net after `advance_deduction`); `paid_amount` & `balance_due` read `payments`/`payments_sum`. */
    protected $appends = ['display_number', 'subtotal', 'total', 'paid_amount', 'balance_due', 'billed_to'];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'advance_deduction' => 'decimal:2',
            'invoice_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'issued_at' => 'datetime',
            'paid_at' => 'datetime',
            'voided_at' => 'datetime',
            'issue_snapshot' => 'array',
        ];
    }

    /**
     * Konfigurasi pencatatan audit Spatie Activitylog untuk invoice.
     *
     * @return LogOptions Opsi logging tanpa menyertakan payload besar `issue_snapshot`
     */
    public function getActivitylogOptions(): LogOptions
    {
        // Never issue_snapshot: a copy of the company, the client and the bank account does not belong in the trail.
        return LogOptions::defaults()
            ->logOnly([
                'job_order_id', 'type', 'status', 'invoice_number', 'revision', 'revises_invoice_id', 'currency', 'invoice_date', 'due_date',
                'bank_account_id', 'less_proforma_id', 'advance_deduction', 'issued_at', 'issued_by', 'paid_at', 'voided_at', 'void_reason', 'notes',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Invoice {$event}");
    }

    // ============================================================================
    // 3. RELASI ELOQUENT (RELATIONSHIPS)
    // ============================================================================

    /**
     * Job order induk tempat invoice ini dibuat.
     *
     * @return BelongsTo<JobOrder, $this>
     */
    public function jobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class);
    }

    /**
     * Baris-baris tagihan dan diskon pada invoice ini, urut berdasarkan `sort_order`.
     *
     * @return HasMany<InvoiceLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Rekening bank tujuan pembayaran yang dipilih untuk invoice ini.
     *
     * @return BelongsTo<BankAccount, $this>
     */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /**
     * Pengguna yang menerbitkan invoice.
     * Named `issuer`: a relation called issuedBy would overwrite the `issued_by` key in the JSON.
     *
     * @return BelongsTo<User, $this>
     */
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /**
     * Invoice versi sebelumnya yang digantikan oleh revisi ini.
     *
     * @return BelongsTo<self, $this>
     */
    public function revises(): BelongsTo
    {
        return $this->belongsTo(self::class, 'revises_invoice_id');
    }

    /**
     * Invoice revisi baru yang menggantikan invoice ini.
     *
     * @return HasOne<self, $this>
     */
    public function revisedBy(): HasOne
    {
        return $this->hasOne(self::class, 'revises_invoice_id');
    }

    /**
     * Proforma invoice sumber uang muka yang dipotongkan pada invoice final ini.
     *
     * @return BelongsTo<self, $this>
     */
    public function lessProforma(): BelongsTo
    {
        return $this->belongsTo(self::class, 'less_proforma_id');
    }

    /**
     * Menandakan apakah invoice ini bertipe proforma (non-pendapatan & tanpa nomor seri AST.INV).
     */
    public function isProforma(): bool
    {
        return $this->type === 'proforma';
    }

    /**
     * Daftar catatan cicilan / pelunasan invoice ini berurutan kronologis.
     *
     * @return HasMany<InvoicePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class)->orderBy('payment_date')->orderBy('created_at')->orderBy('id');
    }

    // ============================================================================
    // 4. QUERY SCOPES (SCOPES)
    // ============================================================================

    /**
     * Filter daftar invoice untuk `GET /invoices` dan `GET /invoices/export` (`InvoiceController::filterRules`).
     * Tanggal dibandingkan dengan `whereDate` agar aman terhadap format waktu di SQLite.
     *
     * @param  Builder<Invoice>  $query  Query builder invoice
     * @param  array<string, mixed>  $filters  Parameter filter tervalidasi
     * @return Builder<Invoice> Query builder terfilter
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

    // ============================================================================
    // 5. ACCESSOR & FORMAT PENOMORAN (ACCESSORS & HELPERS)
    // ============================================================================

    /**
     * Nomor invoice untuk ditampilkan, lengkap dengan akhiran `-R{revision}` jika hasil revisi.
     *
     * @return Attribute<string|null, never>
     */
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

    /**
     * Subtotal sebelum potongan `advance_deduction` dari alias `lines_sum` atau penjumlahan `lines`.
     *
     * @return Attribute<string, never>
     */
    protected function subtotal(): Attribute
    {
        return Attribute::get(fn (): string => Money::format(array_key_exists('lines_sum', $this->attributes)
            ? Money::of($this->attributes['lines_sum'] ?? 0)
            : Money::sum($this->lines->pluck('amount'))));
    }

    /**
     * Total tagihan netto terformat dua desimal (`subtotal - advance_deduction`).
     *
     * @return Attribute<string, never>
     */
    protected function total(): Attribute
    {
        return Attribute::get(function (): string {
            $gross = array_key_exists('lines_sum', $this->attributes)
                ? Money::of($this->attributes['lines_sum'] ?? 0)
                : Money::sum($this->lines->pluck('amount'));
            $advance = $this->advance_deduction === null ? Money::of(0) : Money::of($this->advance_deduction);

            return Money::format($gross->minus($advance)->toScale(2, RoundingMode::HalfUp));
        });
    }

    /**
     * Total pembayaran cicilan yang telah tercatat pada `invoice_payments`.
     *
     * @return Attribute<string, never>
     */
    protected function paidAmount(): Attribute
    {
        return Attribute::get(fn (): string => Money::format(array_key_exists('payments_sum', $this->attributes)
            ? Money::of($this->attributes['payments_sum'] ?? 0)
            : Money::sum($this->payments->pluck('amount'))));
    }

    /**
     * Sisa saldo tagihan terhutang (`max(0, total - paid_amount)`).
     *
     * @return Attribute<string, never>
     */
    protected function balanceDue(): Attribute
    {
        return Attribute::get(function (): string {
            $due = Money::of($this->total)->minus(Money::of($this->paid_amount));

            return Money::format($due->isPositive() ? $due : Money::of(0));
        });
    }

    /**
     * Nama pihak tertagih: berasal dari `issue_snapshot` setelah terbit, atau `owner_name` job order saat draft.
     *
     * @return Attribute<string|null, never>
     */
    protected function billedTo(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->issue_snapshot['client']['name'] ?? $this->jobOrder?->owner_name);
    }

    /**
     * Memformat nomor urut invoice resmi: `NNNN/AST.INV/<bulan Romawi>/YYYY`.
     * Empat digit awal melebar otomatis jika melewati 9999.
     *
     * @param  int  $sequence  Nomor urut counter
     * @param  CarbonInterface  $invoiceDate  Tanggal invoice untuk bulan Romawi dan tahun
     * @return string Nomor invoice terformat
     */
    public static function formatNumber(int $sequence, CarbonInterface $invoiceDate): string
    {
        return sprintf('%04d/AST.INV/%s/%d', $sequence, self::ROMAN_MONTHS[(int) $invoiceDate->format('n')], (int) $invoiceDate->format('Y'));
    }
}
