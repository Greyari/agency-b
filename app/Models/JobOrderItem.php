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
 * ============================================================================
 * Class JobOrderItem
 * ============================================================================
 * Deskripsi: Model Eloquent untuk satu baris item pada job sheet job order.
 *            Harga dan fee diambil sebagai snapshot dari katalog saat ditambahkan,
 *            lengkap dengan bukti kwitansi vendor (`attachments`).
 *
 * ATURAN DOMAIN (PRICING & VISIBILITY):
 * 1. `billing_amount` dihitung oleh `JobSheetPricing` untuk fixed-unit/cost-plus
 *    hingga diubah manual (`billing_overridden = true`); item ad-hoc selalu manual.
 * 2. Kolom `cost` dan `fee_pct` hanya boleh dilihat role pemegang `costs.view`;
 *    controller menyembunyikannya dari respons JSON bagi role lain.
 * 3. Accessor `pricing_status` menentukan kesiapan penagihan (`awaiting_cost`,
 *    `awaiting_price`, atau `ready`).
 * ============================================================================
 */
class JobOrderItem extends BaseModel
{
    use LogsActivity;

    // ============================================================================
    // 1. KONFIGURASI ATRIBUT, CASTING & AUDIT (ATTRIBUTES, CASTS & AUDIT)
    // ============================================================================

    /** Mode penyajian handling fee pada invoice (digabung atau baris terpisah). */
    public const HANDLING_FEE_MODES = ['inline', 'separate_line'];

    /** @var list<string> */
    protected $fillable = [
        'job_order_id', 'service_item_id', 'category_id', 'description', 'source', 'service_date', 'qty', 'unit_price',
        'cost', 'cost_currency', 'cost_original', 'exchange_rate', 'fee_pct', 'discount_pct', 'handling_fee_mode',
        'crew_name', 'dock_days_excluded', 'formula_params', 'formula_text', 'sort_order',
        'billing_amount', 'billing_overridden', 'price_source', 'price_override_reason', 'requested_by', 'created_by',
    ];

    /** @var list<string> */
    protected $appends = ['pricing_status'];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => JobOrderItemSource::class,
            'price_source' => PriceSource::class,
            'service_date' => 'date:Y-m-d',
            'qty' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'cost' => 'decimal:2',
            'cost_original' => 'decimal:2',
            'exchange_rate' => 'decimal:6',
            'fee_pct' => 'decimal:2',
            'discount_pct' => 'decimal:2',
            'dock_days_excluded' => 'integer',
            'sort_order' => 'integer',
            'formula_params' => 'array',
            'billing_amount' => 'decimal:2',
            'billing_overridden' => 'boolean',
        ];
    }

    /**
     * Konfigurasi pencatatan audit Spatie Activitylog untuk item job sheet.
     *
     * @return LogOptions Opsi logging perubahan atribut kotor
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'job_order_id', 'service_item_id', 'category_id', 'description', 'source', 'service_date', 'qty', 'unit_price',
                'cost', 'cost_currency', 'cost_original', 'exchange_rate', 'fee_pct', 'discount_pct', 'handling_fee_mode',
                'crew_name', 'dock_days_excluded', 'formula_params', 'formula_text', 'sort_order',
                'billing_amount', 'billing_overridden', 'price_source', 'price_override_reason', 'requested_by', 'created_by',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Job sheet item {$event}");
    }

    // ============================================================================
    // 2. ACCESSOR & RELASI ELOQUENT (ACCESSORS & RELATIONSHIPS)
    // ============================================================================

    /**
     * Status kesiapan harga item untuk ditagihkan: `awaiting_cost` (cost-plus belum
     * memiliki biaya vendor), `awaiting_price` (belum ada nilai tagihan), atau `ready`.
     *
     * @return Attribute<string, never>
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

    /**
     * Job order induk pemilik item ini.
     *
     * @return BelongsTo<JobOrder, $this>
     */
    public function jobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class);
    }

    /**
     * Referensi item katalog layanan (opsional untuk item ad-hoc).
     *
     * @return BelongsTo<ServiceItem, $this>
     */
    public function serviceItem(): BelongsTo
    {
        return $this->belongsTo(ServiceItem::class);
    }

    /**
     * Kategori baris invoice untuk item ini.
     *
     * @return BelongsTo<InvoiceLineCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(InvoiceLineCategory::class, 'category_id');
    }

    /**
     * Lampiran bukti biaya / kwitansi vendor berurutan kronologis.
     *
     * @return HasMany<JobOrderItemAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(JobOrderItemAttachment::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Baris invoice pada status apa pun yang merujuk ke item ini (mencegah penghapusan item).
     *
     * @return HasMany<InvoiceLine, $this>
     */
    public function invoiceLines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }

    /**
     * Pengguna yang meminta item (`by_request`).
     *
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * Pengguna yang membuat entri item job sheet.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
