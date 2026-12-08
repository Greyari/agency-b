<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Migration: CreateJobsTable
 * ============================================================================
 * Deskripsi: Membuat infrastruktur antrean pekerjaan latar belakang Laravel
 * (`jobs`, `job_batches`, dan `failed_jobs`).
 *
 * ALUR KERJA (MIGRATION FLOW):
 * 1. Buat tabel `jobs` untuk antrean pekerjaan tertunda.
 * 2. Buat tabel `job_batches` untuk pelacakan eksekusi pekerjaan berkelompok.
 * 3. Buat tabel `failed_jobs` untuk pencatatan pekerjaan yang gagal diproses.
 * ============================================================================
 */
return new class extends Migration
{
    // ========================================================================
    // 1. EKSEKUSI MIGRASI (UP)
    // ========================================================================

    /**
     * Menjalankan migrasi pembuatan tabel antrean dan pekerjaan gagal.
     */
    public function up(): void
    {
        // [Tahap 1] Tabel antrean pekerjaan
        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedSmallInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        // [Tahap 2] Tabel batch pekerjaan
        Schema::create('job_batches', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        // [Tahap 3] Tabel log pekerjaan gagal beserta indeks komposit
        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->string('connection');
            $table->string('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();

            $table->index(['connection', 'queue', 'failed_at']);
        });
    }

    // ========================================================================
    // 2. ROLLBACK MIGRASI (DOWN)
    // ========================================================================

    /**
     * Menghapus tabel pekerjaan gagal, batch, dan antrean.
     */
    public function down(): void
    {
        Schema::dropIfExists('failed_jobs');
        Schema::dropIfExists('job_batches');
        Schema::dropIfExists('jobs');
    }
};
