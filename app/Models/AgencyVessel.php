<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * ============================================================================
 * Class AgencyVessel
 * ============================================================================
 * Deskripsi: Model Eloquent untuk registri kapal eksternal yang berkunjung
 *            (dikelola lokal di Agency berdasarkan keputusan owner).
 *
 * FITUR ARSITEKTUR:
 * 1. Mewarisi `BaseModel` (Primary Key UUID v7).
 * 2. Menggunakan `SoftDeletes` agar riwayat kapal pada job order historis terjaga.
 * ============================================================================
 */
class AgencyVessel extends BaseModel
{
    use SoftDeletes;

    // ============================================================================
    // 1. KONFIGURASI ATRIBUT & CASTING (ATTRIBUTES & CASTS)
    // ============================================================================

    /** @var list<string> */
    protected $fillable = ['name', 'flag', 'grt', 'is_active'];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
