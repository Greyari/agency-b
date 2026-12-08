<?php

namespace Database\Seeders;

use App\Models\InvoiceLineCategory;
use Illuminate\Database\Seeder;

/**
 * ============================================================================
 * Class InvoiceLineCategorySeeder
 * ============================================================================
 * Deskripsi: Mengisi daftar kategori standar untuk layanan agensi pelabuhan
 * dan baris faktur (`invoice_line_categories`) secara idempoten.
 *
 * ALUR KERJA (SEEDER FLOW):
 * 1. Definisikan daftar kategori standar PT. AST.
 * 2. Pastikan setiap kategori tersedia di tabel melalui `firstOrCreate`.
 * ============================================================================
 */
class InvoiceLineCategorySeeder extends Seeder
{
    // ========================================================================
    // 1. EKSEKUSI SEEDER
    // ========================================================================

    /**
     * Menjalankan seeder kategori layanan dan baris faktur.
     */
    public function run(): void
    {
        // [Tahap 1] Daftar kategori layanan pelabuhan dan akomodasi standar
        $categories = [
            'Hotel Accomodation',
            'Hospitalization',
            'Apply PKKA',
            'Visa',
            'Immigration',
            // Layanan keagenan pelabuhan sesuai rincian proforma AST
            'Clearance In/Out CIQP',
            'Port Dues/Labuh',
            'Pilotage & Tug Escort',
            'Agency Fee',
        ];

        // [Tahap 2] Sisipkan kategori yang belum ada secara idempoten
        foreach ($categories as $category) {
            InvoiceLineCategory::firstOrCreate(['name' => $category]);
        }
    }
}
