<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Migration: CreateOauthTables
 * ============================================================================
 * Deskripsi: Mengonsolidasikan seluruh tabel Laravel Passport OAuth2
 * (`oauth_auth_codes`, `oauth_access_tokens`, `oauth_refresh_tokens`,
 * `oauth_clients`, dan `oauth_device_codes`) dalam satu berkas migrasi.
 *
 * ALUR KERJA (MIGRATION FLOW):
 * 1. Buat tabel `oauth_auth_codes` untuk authorization code flow.
 * 2. Buat tabel `oauth_access_tokens` untuk penyimpanan token akses API.
 * 3. Buat tabel `oauth_refresh_tokens` untuk rotasi refresh token.
 * 4. Buat tabel `oauth_clients` untuk klien OAuth terdaftar.
 * 5. Buat tabel `oauth_device_codes` untuk alur otorisasi perangkat.
 * ============================================================================
 */
return new class extends Migration
{
    // ========================================================================
    // 1. KONFIGURASI KONEKSI PASSPORT
    // ========================================================================

    /**
     * Mengembalikan nama koneksi database khusus Passport jika dikonfigurasi.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config('passport.connection');
    }

    // ========================================================================
    // 2. EKSEKUSI MIGRASI (UP)
    // ========================================================================

    /**
     * Menjalankan migrasi pembuatan seluruh tabel Passport OAuth2.
     */
    public function up(): void
    {
        // [Tahap 1] Tabel authorization codes
        Schema::create('oauth_auth_codes', function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->foreignId('user_id')->index();
            $table->foreignUuid('client_id');
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();
        });

        // [Tahap 2] Tabel access tokens
        Schema::create('oauth_access_tokens', function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->foreignUuid('client_id');
            $table->string('name')->nullable();
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->timestamps();
            $table->dateTime('expires_at')->nullable();
        });

        // [Tahap 3] Tabel refresh tokens
        Schema::create('oauth_refresh_tokens', function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->char('access_token_id', 80)->index();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();
        });

        // [Tahap 4] Tabel OAuth clients
        Schema::create('oauth_clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->nullableMorphs('owner');
            $table->string('name');
            $table->string('secret')->nullable();
            $table->string('provider')->nullable();
            $table->text('redirect_uris');
            $table->text('grant_types');
            $table->boolean('revoked');
            $table->timestamps();
        });

        // [Tahap 5] Tabel device authorization codes
        Schema::create('oauth_device_codes', function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->foreignUuid('client_id')->index();
            $table->char('user_code', 8)->unique();
            $table->text('scopes');
            $table->boolean('revoked');
            $table->dateTime('user_approved_at')->nullable();
            $table->dateTime('last_polled_at')->nullable();
            $table->dateTime('expires_at')->nullable();
        });
    }

    // ========================================================================
    // 3. ROLLBACK MIGRASI (DOWN)
    // ========================================================================

    /**
     * Menghapus seluruh tabel Passport OAuth2 dalam urutan terbalik.
     */
    public function down(): void
    {
        Schema::dropIfExists('oauth_device_codes');
        Schema::dropIfExists('oauth_clients');
        Schema::dropIfExists('oauth_refresh_tokens');
        Schema::dropIfExists('oauth_access_tokens');
        Schema::dropIfExists('oauth_auth_codes');
    }
};
