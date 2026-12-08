<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ============================================================================
 * Class Client
 * ============================================================================
 * Deskripsi: Model Eloquent untuk klien/principal keagenan sebagai sumber data
 *            lokal (self-contained berdasarkan keputusan owner 2026-07-15).
 *
 * FITUR ARSITEKTUR:
 * 1. `SoftDeletes`  : Menjaga integritas referensi klien pada job order historis.
 * 2. `LogsActivity` : Mencatat setiap pembuatan, perubahan, dan penghapusan klien.
 * ============================================================================
 */
class Client extends BaseModel
{
    use LogsActivity, SoftDeletes;

    // ============================================================================
    // 1. KONFIGURASI ATRIBUT, CASTING & AUDIT (ATTRIBUTES, CASTS & AUDIT)
    // ============================================================================

    /** @var list<string> */
    protected $fillable = [
        'name', 'legal_name', 'billing_address', 'contact_name',
        'contact_email', 'contact_phone', 'fax', 'website', 'synced_at',
        'is_active', 'default_currency', 'payment_terms_days', 'default_discount_pct',
    ];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'synced_at' => 'datetime',
            'payment_terms_days' => 'integer',
            'default_discount_pct' => 'decimal:2',
        ];
    }

    /**
     * Konfigurasi pencatatan audit Spatie Activitylog untuk klien.
     *
     * @return LogOptions Opsi logging perubahan atribut kotor
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'name', 'legal_name', 'billing_address', 'contact_name', 'contact_email',
                'contact_phone', 'fax', 'website', 'is_active', 'default_currency',
                'payment_terms_days', 'default_discount_pct',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Client {$event}");
    }

    // ============================================================================
    // 2. RELASI ELOQUENT (RELATIONSHIPS)
    // ============================================================================

    /**
     * Daftar job order milik klien ini (melalui foreign key `owner_id`).
     *
     * @return HasMany<JobOrder, $this>
     */
    public function jobOrders(): HasMany
    {
        return $this->hasMany(JobOrder::class, 'owner_id');
    }
}
