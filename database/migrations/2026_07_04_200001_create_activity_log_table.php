<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Migration: CreateActivityLogTable
 * ============================================================================
 * Deskripsi: Membuat tabel audit trail `activity_log` (Spatie Activitylog)
 * dengan kolom konteks permintaan HTTP (`ip_address`, `user_agent`), indeks
 * penyaringan waktu/modul/event, serta `subject_id` bertipe string agar dapat
 * menampung ID UUID maupun bigint (mis. pengguna dan token Passport).
 *
 * ALUR KERJA (MIGRATION FLOW):
 * 1. Definisikan struktur utama `activity_log` dengan `subject_id` string.
 * 2. Tambahkan kolom konteks permintaan (`ip_address`, `user_agent`).
 * 3. Buat indeks pencarian audit (`subject`, `causer`, waktu, dan modul).
 * ============================================================================
 */
return new class extends Migration
{
    // ========================================================================
    // 1. EKSEKUSI MIGRASI (UP)
    // ========================================================================

    /**
     * Menjalankan migrasi pembuatan tabel `activity_log`.
     */
    public function up(): void
    {
        // [Tahap 1] Buat tabel audit trail lengkap dengan konteks request
        Schema::create('activity_log', function (Blueprint $table) {
            $table->id();
            $table->string('log_name')->nullable()->index();
            $table->text('description');
            // Menggunakan string (varchar 255) agar kompatibel di PostgreSQL untuk UUID, bigint users, maupun token 80-karakter
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->string('event')->nullable();
            $table->nullableMorphs('causer', 'causer');
            $table->json('attribute_changes')->nullable();
            $table->json('properties')->nullable();
            $table->timestamps();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();

            // [Tahap 2] Indeks komposit subjek serta indeks filter halaman audit
            $table->index(['subject_type', 'subject_id'], 'subject');
            $table->index(['log_name', 'created_at'], 'activity_log_module_time');
            $table->index('created_at', 'activity_log_time');
            $table->index('event', 'activity_log_event');
        });
    }

    // ========================================================================
    // 2. ROLLBACK MIGRASI (DOWN)
    // ========================================================================

    /**
     * Menghapus tabel `activity_log`.
     */
    public function down(): void
    {
        Schema::dropIfExists('activity_log');
    }
};
