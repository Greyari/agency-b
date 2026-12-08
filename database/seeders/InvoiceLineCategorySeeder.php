<?php

namespace Database\Seeders;

use App\Models\InvoiceLineCategory;
use Illuminate\Database\Seeder;

/**
 * ============================================================================
 * Class InvoiceLineCategorySeeder
 * ============================================================================
 * Deskripsi: Mengisi daftar kategori standar untuk layanan agensi pelabuhan
 *            PT. Awak Samudera Transportasi (mencakup seluruh bagian I, II, dan
 *            III pada General Quotation) secara idempoten.
 *
 * ALUR KERJA (SEEDER FLOW):
 * 1. Definisikan daftar kategori layanan bawaan dan kategori Quotation AST.
 * 2. Pastikan setiap kategori tersedia di `invoice_line_categories` via `firstOrCreate`.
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
        // [Tahap 1] Daftar kategori layanan pelabuhan, crewing, dan izin opsional AST
        $categories = [
            'Hotel Accomodation',
            'Hospitalization',
            'Apply PKKA',
            'Visa',
            'Immigration',
            // Layanan keagenan pelabuhan & kepelabuhanan (Quotation Bagian I)
            'Clearance In/Out CIQP',
            'Port Dues/Labuh',
            'Pilotage & Tug Escort',
            'Agency Fee',
            'Lightdues & VTS',
            'Pilot On Board Premium',
            'Cargo & Loading Permits',
            // Layanan crewing, medis & transportasi (Quotation Bagian II)
            'Medical & Covid Test',
            'Crew Transportation',
            'Air Ticket',
            // Izin tambahan atas permintaan owner (Quotation Bagian III)
            'Optional / By Request Permits',
        ];

        // [Tahap 2] Sisipkan kategori yang belum ada secara idempoten
        foreach ($categories as $category) {
            InvoiceLineCategory::firstOrCreate(['name' => $category]);
        }
    }
}
