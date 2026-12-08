<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * ============================================================================
 * Class BaseModel
 * ============================================================================
 * Deskripsi: Kelas induk abstrak untuk seluruh model domain Agency dengan
 *            Primary Key bertipe string UUID v7 berurutan waktu (kecuali `users.id`
 *            yang tetap bigint demi kompatibilitas tabel `oauth_*` Passport).
 *
 * ALUR KERJA (UUID GENERATION FLOW):
 * 1. Menggunakan trait `HasUuids` dari Eloquent untuk pengisian PK otomatis.
 * 2. Override `newUniqueId()` agar menghasilkan UUID v7 (`Str::uuid7()`).
 * ============================================================================
 */
abstract class BaseModel extends Model
{
    use HasUuids;

    /**
     * Menghasilkan Primary Key baru berformat UUID v7 yang terurut secara kronologis.
     *
     * @return string Representasi string UUID v7
     */
    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }
}
