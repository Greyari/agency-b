<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Migration: CreateClientsAndVesselsTables
 * ============================================================================
 * Deskripsi: Membuat tabel master lokal entitas klien (`clients`) dan kapal
 * kunjungan (`agency_vessels`) lengkap dengan indeks unik parsial berbasis
 * huruf kecil (`LOWER(name)`) untuk kompatibilitas PostgreSQL dan SQLite.
 *
 * ALUR KERJA (MIGRATION FLOW):
 * 1. Buat tabel `clients` beserta preferensi mata uang & termin pembayaran.
 * 2. Buat indeks unik parsial `clients_name_unique` untuk baris aktif.
 * 3. Buat tabel `agency_vessels` beserta indeks nama standar dan unik parsial.
 * ============================================================================
 */
return new class extends Migration
{
    // ========================================================================
    // 1. EKSEKUSI MIGRASI (UP)
    // ========================================================================

    /**
     * Menjalankan migrasi pembuatan tabel `clients` dan `agency_vessels`.
     */
    public function up(): void
    {
        // [Tahap 1] Tabel direktori klien/principal lokal
        Schema::create('clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('legal_name')->nullable();
            $table->text('billing_address')->nullable();
            $table->string('contact_name')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone', 50)->nullable();
            $table->string('fax', 64)->nullable();
            $table->string('website', 255)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('default_currency', 3)->default('USD');
            $table->decimal('default_discount_pct', 5, 2)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Indeks unik case-insensitive parsial agar klien yang di-soft-delete membebaskan namanya
        DB::statement(
            'CREATE UNIQUE INDEX clients_name_unique'
            .' ON clients (LOWER(name)) WHERE deleted_at IS NULL'
        );

        // [Tahap 2] Tabel kapal kunjungan milik agensi lokal
        Schema::create('agency_vessels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('flag')->nullable();
            $table->string('grt')->nullable();
            $table->decimal('grt_numeric', 12, 2)->nullable();
            $table->decimal('loa_meters', 6, 2)->nullable();
            $table->string('trade_type', 20)->default('foreign');
            $table->string('ex_vessel_name', 255)->nullable();
            $table->foreignUuid('default_client_id')->nullable()->index()->constrained('clients')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('name');
        });

        // Mencegah duplikasi nama kapal aktif akibat race condition saat find-or-create
        DB::statement(
            'CREATE UNIQUE INDEX agency_vessels_name_unique'
            .' ON agency_vessels (LOWER(name)) WHERE deleted_at IS NULL'
        );
    }

    // ========================================================================
    // 2. ROLLBACK MIGRASI (DOWN)
    // ========================================================================

    /**
     * Menghapus indeks parsial serta tabel `agency_vessels` dan `clients`.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS agency_vessels_name_unique');
        Schema::dropIfExists('agency_vessels');

        DB::statement('DROP INDEX IF EXISTS clients_name_unique');
        Schema::dropIfExists('clients');
    }
};
