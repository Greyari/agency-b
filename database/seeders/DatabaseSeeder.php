<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * ============================================================================
 * Class DatabaseSeeder
 * ============================================================================
 * Deskripsi: Seeder utama aplikasi yang mengorkestrasi pengisian data awal
 *            akun operator (`AgencySeeder`), kategori biaya faktur standar
 *            (`InvoiceLineCategorySeeder`), serta data demo lengkap
 *            (`DemoDataSeeder`) untuk lingkungan non-produksi.
 *
 * ALUR KERJA (SEEDER FLOW):
 * 1. Jalankan `AgencySeeder` untuk memastikan akun operator/admin tersedia.
 * 2. Jalankan `InvoiceLineCategorySeeder` untuk mendaftarkan kategori bawaan.
 * 3. Jalankan `DemoDataSeeder` hanya ketika aplikasi tidak berjalan di `production`.
 * ============================================================================
 */
class DatabaseSeeder extends Seeder
{
    // ========================================================================
    // 1. EKSEKUSI SEEDER
    // ========================================================================

    /**
     * Menjalankan seluruh seeder dasar aplikasi secara berurutan.
     */
    public function run(): void
    {
        // [Tahap 1] Panggil seeder akun pengguna dan kategori lini layanan
        $this->call([
            AgencySeeder::class,
            InvoiceLineCategorySeeder::class,
        ]);

        // [Tahap 2] Lengkapi data demo lintas modul hanya di luar lingkungan produksi
        if (! app()->isProduction()) {
            $this->call(DemoDataSeeder::class);
        }
    }
}
