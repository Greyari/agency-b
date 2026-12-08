<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ============================================================================
 * Class BankAccount
 * ============================================================================
 * Deskripsi: Model Eloquent untuk rekening bank tujuan pembayaran invoice.
 *            Maksimal terdapat satu rekening default per mata uang (dijaga oleh
 *            partial unique index). Saat invoice diterbitkan, rekening default aktif
 *            sesuai mata uang invoice dibekukan ke dalam `issue_snapshot`.
 *
 * FITUR ARSITEKTUR:
 * 1. `LogsActivity` : Mencatat perubahan atribut rekening ke log audit `Audit::DATA`.
 * 2. Relasi `invoices()` : Menghubungkan rekening dengan seluruh invoice terkait.
 * ============================================================================
 */
class BankAccount extends BaseModel
{
    use LogsActivity;

    // ============================================================================
    // 1. KONFIGURASI ATRIBUT, CASTING & AUDIT (ATTRIBUTES, CASTS & AUDIT)
    // ============================================================================

    /** @var list<string> */
    protected $fillable = ['currency', 'bank_name', 'account_name', 'account_number', 'swift_code', 'branch', 'location', 'is_default', 'is_active'];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'is_active' => 'boolean'];
    }

    /**
     * Konfigurasi pencatatan audit Spatie Activitylog untuk rekening bank.
     *
     * @return LogOptions Opsi logging perubahan atribut kotor
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['currency', 'bank_name', 'account_name', 'account_number', 'swift_code', 'branch', 'location', 'is_default', 'is_active'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Bank account {$event}");
    }

    // ============================================================================
    // 2. RELASI ELOQUENT (RELATIONSHIPS)
    // ============================================================================

    /**
     * Daftar invoice yang merujuk ke rekening bank ini.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
