<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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

    /** @var list<string> */
    protected $fillable = ['invoice_id', 'job_order_item_id', 'description', 'qty', 'unit_price', 'amount', 'category_id', 'sort_order'];

    /** @var list<string> */
    protected $appends = ['is_discount'];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['qty' => 'decimal:3', 'unit_price' => 'decimal:2', 'amount' => 'decimal:2', 'sort_order' => 'integer'];
    }

    /**
     * Konfigurasi pencatatan audit Spatie Activitylog untuk baris invoice.
     *
     * @return LogOptions Opsi logging perubahan atribut kotor
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['invoice_id', 'job_order_item_id', 'description', 'qty', 'unit_price', 'amount', 'category_id', 'sort_order'])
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
        return Attribute::get(fn (): bool => $this->job_order_item_id === null);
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
