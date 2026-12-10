<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Migration: CreateJobSheetTables
 * ============================================================================
 * Deskripsi: Membuat tabel lembar kerja biaya & penagihan Job Order
 * (`job_order_items` dan `job_order_item_attachments`).
 *
 * ALUR KERJA (MIGRATION FLOW):
 * 1. Buat tabel `job_order_items` dengan snapshot harga katalog, biaya
 *    vendor, serta penjaga integritas `restrictOnDelete` ke referensi master.
 * 2. Buat tabel `job_order_item_attachments` untuk lampiran bukti vendor
 *    dengan penghapusan cascade terhadap item induk.
 * ============================================================================
 */
return new class extends Migration
{
    // ========================================================================
    // 1. EKSEKUSI MIGRASI (UP)
    // ========================================================================

    /**
     * Menjalankan migrasi pembuatan tabel `job_order_items` dan lampirannya.
     */
    public function up(): void
    {
        // [Tahap 1] Item lembar kerja per Job Order (snapshot harga dan biaya)
        Schema::create('job_order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Seluruh referensi domain menggunakan restrictOnDelete demi keutuhan riwayat penagihan
            $table->foreignUuid('job_order_id')->constrained('job_orders')->restrictOnDelete();
            $table->foreignUuid('service_item_id')->nullable()->index()->constrained('service_items')->restrictOnDelete();
            $table->foreignUuid('category_id')->index()->constrained('invoice_line_categories')->restrictOnDelete();
            $table->text('description');
            $table->string('source');
            $table->date('service_date');
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->decimal('cost', 15, 2)->nullable();
            $table->string('cost_currency', 3)->nullable();
            $table->decimal('cost_original', 15, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
            $table->decimal('fee_pct', 5, 2)->nullable();
            $table->decimal('discount_pct', 5, 2)->nullable();
            $table->string('handling_fee_mode', 20)->default('inline');
            $table->decimal('billing_amount', 15, 2)->nullable();
            // Penanda apakah billing_amount diisi manual alih-alih dihitung otomatis dari katalog
            $table->boolean('billing_overridden')->default(false);
            $table->string('price_source');
            $table->text('price_override_reason')->nullable();
            $table->string('crew_name', 120)->nullable();
            $table->unsignedSmallInteger('dock_days_excluded')->default(0);
            $table->json('formula_params')->nullable();
            $table->text('formula_text')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['job_order_id', 'service_date']);
            $table->index(['job_order_id', 'sort_order']);
        });

        // [Tahap 2] Lampiran file/kwitansi untuk setiap item lembar kerja
        Schema::create('job_order_item_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('job_order_item_id')->index()->constrained('job_order_items')->cascadeOnDelete();
            $table->string('file_path');
            $table->string('file_name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    // ========================================================================
    // 2. ROLLBACK MIGRASI (DOWN)
    // ========================================================================

    /**
     * Menghapus tabel lampiran dan item lembar kerja.
     */
    public function down(): void
    {
        Schema::dropIfExists('job_order_item_attachments');
        Schema::dropIfExists('job_order_items');
    }
};
