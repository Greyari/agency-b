<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Migration: CreateServiceCatalogTables
 * ============================================================================
 * Deskripsi: Membuat tabel kategori dan katalog layanan agensi:
 * `invoice_line_categories`, `service_items`, dan `service_item_prices`.
 *
 * ALUR KERJA (MIGRATION FLOW):
 * 1. Buat tabel `invoice_line_categories` untuk pengelompokan biaya/layanan.
 * 2. Buat tabel `service_items` untuk definisi layanan dan metode penetapan harga.
 * 3. Buat tabel `service_item_prices` untuk tarif umum dan tarif khusus klien.
 * ============================================================================
 */
return new class extends Migration
{
    // ========================================================================
    // 1. EKSEKUSI MIGRASI (UP)
    // ========================================================================

    /**
     * Menjalankan migrasi pembuatan tabel kategori dan katalog layanan.
     */
    public function up(): void
    {
        // [Tahap 1] Kategori lini layanan / tagihan
        Schema::create('invoice_line_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->timestamps();
        });

        // [Tahap 2] Master item layanan agensi
        Schema::create('service_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('category_id')->index()->constrained('invoice_line_categories')->restrictOnDelete();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('pricing_type');
            $table->string('unit')->nullable();
            $table->decimal('default_fee_pct', 5, 2)->nullable();
            $table->json('formula_config')->nullable();
            $table->string('quotation_section', 4)->default('I');
            $table->boolean('is_active')->default(true);
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        // [Tahap 3] Daftar harga layanan berlaku berdasarkan klien, mata uang, dan tanggal efektif
        Schema::create('service_item_prices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('service_item_id')->constrained('service_items')->cascadeOnDelete();
            // NULL menandakan tarif umum yang berlaku untuk semua klien
            $table->foreignUuid('client_id')->nullable()->index()->constrained('clients')->restrictOnDelete();
            $table->string('currency', 3);
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->decimal('fee_pct', 5, 2)->nullable();
            $table->decimal('discount_pct', 5, 2)->nullable();
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->text('notes')->nullable();
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();

            $table->index(['service_item_id', 'client_id', 'currency', 'valid_from'], 'service_item_prices_lookup_index');
        });
    }

    // ========================================================================
    // 2. ROLLBACK MIGRASI (DOWN)
    // ========================================================================

    /**
     * Menghapus tabel harga layanan, item layanan, dan kategori dalam urutan terbalik.
     */
    public function down(): void
    {
        Schema::dropIfExists('service_item_prices');
        Schema::dropIfExists('service_items');
        Schema::dropIfExists('invoice_line_categories');
    }
};
