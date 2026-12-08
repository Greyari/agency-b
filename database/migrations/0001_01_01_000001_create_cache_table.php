<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Migration: CreateCacheTable
 * ============================================================================
 * Deskripsi: Membuat tabel penyimpanan cache aplikasi (`cache`) dan kunci
 * atomik (`cache_locks`) untuk driver database Laravel.
 *
 * ALUR KERJA (MIGRATION FLOW):
 * 1. Buat tabel `cache` untuk pasangan key-value beserta waktu kedaluwarsa.
 * 2. Buat tabel `cache_locks` untuk mekanisme atomic lock terdistribusi.
 * ============================================================================
 */
return new class extends Migration
{
    // ========================================================================
    // 1. EKSEKUSI MIGRASI (UP)
    // ========================================================================

    /**
     * Menjalankan migrasi pembuatan tabel cache dan cache_locks.
     */
    public function up(): void
    {
        // [Tahap 1] Tabel penyimpanan entri cache
        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });

        // [Tahap 2] Tabel penguncian atomik cache
        Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });
    }

    // ========================================================================
    // 2. ROLLBACK MIGRASI (DOWN)
    // ========================================================================

    /**
     * Menghapus tabel cache dan cache_locks.
     */
    public function down(): void
    {
        Schema::dropIfExists('cache_locks');
        Schema::dropIfExists('cache');
    }
};
