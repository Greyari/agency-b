<?php

namespace App\Models;

use App\Support\Audit;
use App\Support\Money;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ============================================================================
 * Class InvoiceLine
 * ============================================================================
 * Deskripsi: Model Eloquent untuk satu baris pada invoice: sebagian tagihan dari
 *            item job sheet (`amount > 0`) atau potongan diskon (`job_order_item_id = null`,
 *            `amount < 0`).
 *
 * ATURAN DOMAIN (LINE SNAPSHOT):
 * 1. `amount` adalah nilai tagihan final pilihan Finance dan tidak berubah otomatis.
 * 2. `qty`, `unit_price`, dan `category_id` disalin dari item saat disimpan, lalu
 *    `qty` dan `unit_price` disinkronkan sekali lagi saat invoice diterbitkan.
 * 3. Kolom biaya/cost tidak disimpan di baris invoice; biaya tetap berada di
 *    `JobOrderItem` dan hanya dibuka untuk role pemegang kapabilitas `costs.view`.
 * ============================================================================
 */
class InvoiceLine extends BaseModel
{
    use LogsActivity;

    // ============================================================================
    // 1. KONFIGURASI ATRIBUT, CASTING & AUDIT (ATTRIBUTES, CASTS & AUDIT)
    // ============================================================================

    /** Daftar jenis baris hierarkis yang valid pada `invoice_lines.line_kind`. */
    public const KINDS = ['group_header', 'item', 'sub_item', 'handling_fee', 'note', 'discount'];

    /** @var list<string> */
    protected $fillable = [
        'invoice_id', 'job_order_item_id', 'parent_line_id', 'line_kind', 'service_date',
        'crew_name', 'formula_text', 'discount_pct', 'description', 'qty', 'unit_price',
        'amount', 'category_id', 'sort_order',
    ];

    /** @var list<string> */
    protected $appends = ['is_discount'];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'service_date' => 'date:Y-m-d',
            'qty' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'amount' => 'decimal:2',
            'discount_pct' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Konfigurasi pencatatan audit Spatie Activitylog untuk baris invoice.
     *
     * @return LogOptions Opsi logging perubahan atribut kotor
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'invoice_id', 'job_order_item_id', 'parent_line_id', 'line_kind', 'service_date',
                'crew_name', 'formula_text', 'discount_pct', 'description', 'qty', 'unit_price',
                'amount', 'category_id', 'sort_order',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Invoice line {$event}");
    }

    // ============================================================================
    // 2. ACCESSOR & RELASI ELOQUENT (ACCESSORS & RELATIONSHIPS)
    // ============================================================================

    /**
     * Menandakan apakah baris ini merupakan diskon (tidak merujuk ke item job sheet).
     *
     * @return Attribute<bool, never>
     */
    protected function isDiscount(): Attribute
    {
        return Attribute::get(function (): bool {
            if ($this->line_kind === 'discount') {
                return true;
            }

            if (in_array($this->line_kind, ['group_header', 'note'], true)) {
                return false;
            }

            if (in_array($this->line_kind, ['item', 'sub_item', 'handling_fee'], true)) {
                return Money::of($this->amount ?? 0)->isNegative();
            }

            return $this->job_order_item_id === null || Money::of($this->amount ?? 0)->isNegative();
        });
    }

    /**
     * Baris induk (untuk `sub_item` atau `handling_fee`).
     *
     * @return BelongsTo<self, $this>
     */
    public function parentLine(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_line_id');
    }

    /**
     * Daftar anak baris yang terikat ke baris ini.
     *
     * @return HasMany<self, $this>
     */
    public function childLines(): HasMany
    {
        return $this->hasMany(self::class, 'parent_line_id')->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Invoice induk pemilik baris ini.
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Item job sheet sumber penagihan (null bila baris diskon).
     *
     * @return BelongsTo<JobOrderItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(JobOrderItem::class, 'job_order_item_id');
    }

    /**
     * Kategori pendapatan baris invoice.
     *
     * @return BelongsTo<InvoiceLineCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(InvoiceLineCategory::class, 'category_id');
    }
}
