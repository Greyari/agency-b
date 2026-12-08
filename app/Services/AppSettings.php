<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * ============================================================================
 * Class AppSettings
 * ============================================================================
 * Deskripsi: Penyimpanan kunci/nilai pengaturan aplikasi yang dapat diubah
 *            administrator (tabel `app_settings`, nilai berformat JSON).
 *
 * ALUR KERJA (SETTINGS STORE FLOW):
 * 1. `get()`    : Membaca JSON pengaturan langsung dari DB (non-hot path).
 * 2. `put()`    : Melakukan upsert kunci beserta identitas pengubah `updated_by`.
 * 3. `forget()` : Menghapus kunci pengaturan tertentu.
 * (Catatan: Matrix izin yang dibaca setiap request di-cache oleh `PermissionRegistry`.)
 * ============================================================================
 */
class AppSettings
{
    /**
     * Mengambil nilai pengaturan berdasarkan kunci atau nilai default bila belum ada.
     *
     * @param  string  $key  Kunci pengaturan
     * @param  mixed  $default  Nilai cadangan jika kunci tidak ditemukan
     * @return mixed Nilai hasil decode JSON atau `$default`
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $raw = DB::table('app_settings')->where('key', $key)->value('value');

        return $raw === null ? $default : json_decode($raw, true);
    }

    /**
     * Menyimpan atau memperbarui pengaturan JSON pada tabel `app_settings`.
     *
     * @param  string  $key  Kunci pengaturan
     * @param  mixed  $value  Nilai yang akan di-encode ke JSON
     * @param  string|null  $by  Identitas pengguna pengubah (opsional)
     */
    public function put(string $key, mixed $value, ?string $by = null): void
    {
        $now = now();

        DB::table('app_settings')->upsert(
            [['key' => $key, 'value' => json_encode($value), 'updated_by' => $by, 'created_at' => $now, 'updated_at' => $now]],
            ['key'],
            ['value', 'updated_by', 'updated_at'],
        );
    }

    /**
     * Menghapus kunci pengaturan dari `app_settings`.
     *
     * @param  string  $key  Kunci pengaturan
     */
    public function forget(string $key): void
    {
        DB::table('app_settings')->where('key', $key)->delete();
    }
}
