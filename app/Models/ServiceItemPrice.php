<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * ============================================================================
 * Class ServiceItemPrice
 * ============================================================================
 * Deskripsi: Model Eloquent untuk tarif/fee bertanggal item katalog layanan,
 *            berlaku khusus untuk satu klien atau tarif umum (`client_id = NULL`)
 *            dalam satu mata uang. Periode bersifat inklusif (`valid_to = NULL` berarti
 *            berlaku terbuka).
 *
 * CATATAN KOMPATIBILITAS SQLITE:
 * - Kolom `valid_from` dan `valid_to` bertipe `date`. Selalu bandingkan menggunakan
 *   `whereDate()` agar tidak kehilangan hari batas di SQLite bila ada bagian waktu.
 * ============================================================================
 */
class ServiceItemPrice extends BaseModel
{
    use LogsActivity;

    // ============================================================================
    // 1. KONFIGURASI ATRIBUT, CASTING & AUDIT (ATTRIBUTES, CASTS & AUDIT)
    // ============================================================================

    /** @var list<string> */
    protected $fillable = ['service_item_id', 'client_id', 'currency', 'unit_price', 'fee_pct', 'discount_pct', 'valid_from', 'valid_to', 'notes'];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'fee_pct' => 'decimal:2',
            'discount_pct' => 'decimal:2',
            'valid_from' => 'date:Y-m-d',
            'valid_to' => 'date:Y-m-d',
        ];
    }

    /**
     * Konfigurasi pencatatan audit Spatie Activitylog untuk harga katalog.
     *
     * @return LogOptions Opsi logging perubahan atribut kotor
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['service_item_id', 'client_id', 'currency', 'unit_price', 'fee_pct', 'discount_pct', 'valid_from', 'valid_to', 'notes'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName(Audit::DATA)
            ->setDescriptionForEvent(fn (string $event) => "Service item price {$event}");
    }

    // ============================================================================
    // 2. RELASI ELOQUENT (RELATIONSHIPS)
    // ============================================================================

    /**
     * Item katalog layanan pemilik tarif ini.
     *
     * @return BelongsTo<ServiceItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ServiceItem::class, 'service_item_id');
    }

    /**
     * Klien pemilik tarif khusus (termasuk soft-deleted untuk riwayat historis).
     *
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }
}
