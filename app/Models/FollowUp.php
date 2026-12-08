<?php

namespace App\Models;

/**
 * ============================================================================
 * Class FollowUp
 * ============================================================================
 * Deskripsi: Model Eloquent untuk catatan tindak lanjut (follow-up) pada
 *            sebuah job order beserta tanggal pencatatannya.
 * ============================================================================
 */
class FollowUp extends BaseModel
{
    // ============================================================================
    // 1. KONFIGURASI ATRIBUT & CASTING (ATTRIBUTES & CASTS)
    // ============================================================================

    /** @var list<string> */
    protected $fillable = ['job_order_id', 'follow_up_date', 'note'];

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['follow_up_date' => 'date:Y-m-d'];
    }
}
