<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Migration: CreatePlatformTables
 * ============================================================================
 * Deskripsi: Membuat tabel pendukung platform dan keamanan operasional:
 * `app_settings`, `auth_sessions`, `audit_exports`, dan `document_counters`.
 *
 * ALUR KERJA (MIGRATION FLOW):
 * 1. Buat tabel `app_settings` untuk konfigurasi key-value (matriks peran,
 *    retensi audit, dan profil perusahaan).
 * 2. Buat tabel `auth_sessions` untuk pelacakan perangkat/sesi Passport aktif.
 * 3. Buat tabel `audit_exports` untuk antrean ekspor log audit latar belakang.
 * 4. Buat tabel `document_counters` untuk penomoran atomik dokumen per tahun.
 * ============================================================================
 */
return new class extends Migration
{
    // ========================================================================
    // 1. EKSEKUSI MIGRASI (UP)
    // ========================================================================

    /**
     * Menjalankan migrasi pembuatan tabel pendukung platform.
     */
    public function up(): void
    {
        // [Tahap 1] Penyimpanan pengaturan aplikasi berbasis key-value JSON
        Schema::create('app_settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->json('value')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        // [Tahap 2] Pelacakan sesi login perangkat yang tertaut ke token Passport
        Schema::create('auth_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('access_token_id', 100)->nullable()->unique();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('browser', 60)->nullable();
            $table->string('platform', 60)->nullable();
            $table->string('location', 120)->nullable();
            $table->timestamp('last_active_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 40)->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['user_id', 'revoked_at']);
        });

        // [Tahap 3] Status pekerjaan ekspor audit trail
        Schema::create('audit_exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('format', 10);
            $table->string('scope', 20);
            $table->json('filters')->nullable();
            $table->string('status', 20)->default('queued');
            $table->unsignedInteger('row_count')->default(0);
            $table->string('path')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['user_id', 'created_at']);
        });

        // [Tahap 4] Penghitung sekuensial dokumen per scope dan tahun bisnis
        Schema::create('document_counters', function (Blueprint $table) {
            $table->string('scope', 50);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last')->default(0);
            $table->timestamps();
            $table->primary(['scope', 'year']);
        });
    }

    // ========================================================================
    // 2. ROLLBACK MIGRASI (DOWN)
    // ========================================================================

    /**
     * Menghapus tabel pendukung platform dalam urutan terbalik.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_counters');
        Schema::dropIfExists('audit_exports');
        Schema::dropIfExists('auth_sessions');
        Schema::dropIfExists('app_settings');
    }
};
