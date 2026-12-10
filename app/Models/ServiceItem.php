<?php

namespace App\Models;

use App\Enums\ServicePricingType;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ============================================================================
 * Class ServiceItem
 * ============================================================================
 * Deskripsi: Model Eloquent untuk item katalog layanan yang dijual agensi
 *            (seperti launch boat, visa, crew change) beserta skema penetapan
 *            harganya (`ServicePricingType`). Kode bersifat stabil, nama dapat diubah.
 *
 * FITUR ARSITEKTUR:
 * 1. `LogsActivity` : Mencatat perubahan item katalog ke log audit `Audit::DATA`.
 * 2. Relasi `category()` dan `prices()` ke daftar harga bertanggal.
 * ============================================================================
 */
class ServiceItem extends BaseModel
{
    use LogsActivity;

    // ============================================================================
    // 1. KONFIGURASI ATRIBUT, CASTING & AUDIT (ATTRIBUTES, CASTS & AUDIT)
    // ============================================================================

    /** Daftar seksi resmi katalog pada General Quotation PDF (`I`, `II`, `III`). */
    public const QUOTATION_SECTIONS = ['I', 'II', 'III'];

    /** @var list<string> */
    protected $fillable = ['category_id', 'quotation_section', 'code', 'name', 'pricing_type', 'unit', 'default_fee_pct', 'formula_config', 'is_active'];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pricing_type' => ServicePricingType::class,
            'is_active' => 'boolean',
            'default_fee_pct' => 'decimal:2',
            'formula_config' => 'array',
        ];
    }

    /**
     * Konfigurasi pencatatan audit Spatie Activitylog untuk item katalog.
     *
     * @return LogOptions Opsi logging perubahan atribut kotor
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['category_id', 'quotation_section', 'code', 'name', 'pricing_type', 'unit', 'default_fee_pct', 'formula_config', 'is_active'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Service item {$event}");
    }

    // ============================================================================
    // 2. RELASI ELOQUENT (RELATIONSHIPS)
    // ============================================================================

    /**
     * Kategori baris invoice default untuk item katalog ini.
     *
     * @return BelongsTo<InvoiceLineCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(InvoiceLineCategory::class, 'category_id');
    }

    /**
     * Daftar harga bertanggal (per klien maupun harga umum) untuk layanan ini.
     *
     * @return HasMany<ServiceItemPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(ServiceItemPrice::class);
    }
}
