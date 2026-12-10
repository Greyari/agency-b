<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Migration: CreateJobOrdersTables
 * ============================================================================
 * Deskripsi: Membuat tabel operasional penanganan kapal (`job_orders`)
 * beserta log tindak lanjut (`follow_ups`), dengan nomor JO unik, relasi
 * PIC Marketing/Ops, mata uang default, dan waktu aktual kedatangan/keberangkatan.
 *
 * ALUR KERJA (MIGRATION FLOW):
 * 1. Buat tabel `job_orders` beserta indeks pencarian dan FK ke kapal/user.
 * 2. Buat tabel `follow_ups` dengan FK cascade ke `job_orders`.
 * ============================================================================
 */
return new class extends Migration
{
    // ========================================================================
    // 1. EKSEKUSI MIGRASI (UP)
    // ========================================================================

    /**
     * Menjalankan migrasi pembuatan tabel `job_orders` dan `follow_ups`.
     */
    public function up(): void
    {
        // [Tahap 1] Tabel utama Job Order (enquiry -> ongoing -> departed | lost)
        Schema::create('job_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('jo_number', 32)->unique();
            $table->foreignUuid('agency_vessel_id')->index()->constrained('agency_vessels');
            $table->string('vessel_name');
            $table->foreignUuid('secondary_vessel_id')->nullable()->index()->constrained('agency_vessels')->nullOnDelete();
            $table->string('secondary_vessel_name', 255)->nullable();
            $table->string('call_type', 20)->nullable();
            $table->string('subject', 255)->nullable();
            $table->uuid('owner_id')->nullable()->index();
            $table->string('owner_name')->nullable();
            $table->string('status')->default('enquiry');
            $table->timestamp('appointed_at')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->date('eta')->nullable();
            $table->date('etd')->nullable();
            $table->timestamp('ata')->nullable();
            $table->timestamp('atd')->nullable();
            $table->string('location')->nullable();
            $table->string('superintendent')->nullable();
            $table->string('pic_internal')->nullable();
            // PostgreSQL tidak mengindeks kolom foreign key secara otomatis
            $table->foreignId('marketing_pic_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->foreignId('ops_pic_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index('eta');
        });

        // [Tahap 2] Tabel catatan tindak lanjut harian per Job Order
        Schema::create('follow_ups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('job_order_id')->index()->constrained('job_orders')->cascadeOnDelete();
            $table->date('follow_up_date');
            $table->text('note');
            $table->string('created_by')->nullable();
            $table->timestamps();
        });

        // [Tahap 3] Tabel roster kru (on-signer / off-signer) per Job Order
        Schema::create('job_order_crew', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('job_order_id')->index()->constrained('job_orders')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('role_type', 24)->default('on_signer');
            $table->string('nationality', 80)->nullable();
            $table->string('passport_no', 80)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['job_order_id', 'sort_order']);
        });
    }

    // ========================================================================
    // 2. ROLLBACK MIGRASI (DOWN)
    // ========================================================================

    /**
     * Menghapus tabel `job_order_crew`, `follow_ups`, dan `job_orders`.
     */
    public function down(): void
    {
        Schema::dropIfExists('job_order_crew');
        Schema::dropIfExists('follow_ups');
        Schema::dropIfExists('job_orders');
    }
};
