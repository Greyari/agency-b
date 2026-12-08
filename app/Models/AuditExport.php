<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ============================================================================
 * Class AuditExport
 * ============================================================================
 * Deskripsi: Model Eloquent untuk pelacakan status dan lokasi file ekspor audit
 *            log (`queued` -> `ready` | `failed`) yang diproses sinkron/antrean.
 *
 * FITUR ARSITEKTUR:
 * 1. Menyimpan parameter filter & format ekspor (`filters`, `format`, `scope`).
 * 2. Menyediakan serializer `toStatus()` untuk polling status unduhan dari SPA.
 * ============================================================================
 */
class AuditExport extends BaseModel
{
    // ============================================================================
    // 1. KONFIGURASI ATRIBUT & CASTING (ATTRIBUTES & CASTS)
    // ============================================================================

    /** @var list<string> */
    protected $fillable = ['user_id', 'format', 'scope', 'filters', 'status', 'row_count', 'path', 'error'];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['filters' => 'array', 'row_count' => 'integer'];
    }

    // ============================================================================
    // 2. RELASI ELOQUENT (RELATIONSHIPS)
    // ============================================================================

    /**
     * Pengguna yang meminta ekspor audit log.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // ============================================================================
    // 3. SERIALISASI STATUS (SERIALIZATION)
    // ============================================================================

    /**
     * Mengembalikan ringkasan status ekspor untuk respons polling API.
     *
     * @return array<string, mixed> Payload status ekspor (`id`, `format`, `scope`, `status`, `rows`, `error`, `created_at`)
     */
    public function toStatus(): array
    {
        return [
            'id' => $this->id,
            'format' => $this->format,
            'scope' => $this->scope,
            'status' => $this->status,
            'rows' => $this->row_count,
            'error' => $this->error,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
