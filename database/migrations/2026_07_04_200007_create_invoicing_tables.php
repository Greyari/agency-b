<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * Migration: CreateInvoicingTables
 * ============================================================================
 * Deskripsi: Membuat tabel penagihan dan rekening bank (`bank_accounts`,
 * `invoices`, dan `invoice_lines`) dengan relasi ke Job Order dan item
 * lembar kerja, mendukung revisi faktur dan snapshot penerbitan.
 *
 * ALUR KERJA (MIGRATION FLOW):
 * 1. Buat tabel `bank_accounts` dan indeks unik parsial satu rekening default
 *    per mata uang.
 * 2. Buat tabel `invoices` lalu tambahkan self-foreign key `revises_invoice_id`
 *    secara terpisah demi kompatibilitas PostgreSQL.
 * 3. Buat tabel `invoice_lines` dengan kendala unik per `(invoice_id, job_order_item_id)`.
 * ============================================================================
 */
return new class extends Migration
{
    // ========================================================================
    // 1. EKSEKUSI MIGRASI (UP)
    // ========================================================================

    /**
     * Menjalankan migrasi pembuatan tabel rekening bank, faktur, dan baris faktur.
     */
    public function up(): void
    {
        // [Tahap 1] Tabel rekening bank penerima pembayaran
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('currency', 3)->index();
            $table->string('bank_name');
            $table->string('account_name');
            $table->string('account_number', 64);
            $table->string('swift_code', 34)->nullable();
            $table->string('branch')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Satu rekening default per mata uang (sintaks predikat boolean kompatibel PostgreSQL & SQLite)
        DB::statement('CREATE UNIQUE INDEX bank_accounts_one_default_per_currency ON bank_accounts (currency) WHERE is_default');

        // [Tahap 2] Tabel faktur (draft -> sent -> paid | void)
        Schema::create('invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('job_order_id')->index()->constrained('job_orders')->restrictOnDelete();
            $table->string('type');
            $table->string('status')->default('draft')->index();
            $table->string('invoice_number')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->uuid('revises_invoice_id')->nullable()->unique();
            $table->string('currency', 3);
            $table->date('invoice_date')->nullable()->index();
            $table->date('due_date')->nullable();
            $table->foreignUuid('bank_account_id')->nullable()->index()->constrained('bank_accounts')->restrictOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->json('issue_snapshot')->nullable();
            $table->text('notes')->nullable();
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();

            // Nilai NULL tidak bertabrakan pada indeks unik sehingga draft tanpa nomor tetap bebas
            $table->unique(['invoice_number', 'revision']);
        });

        // Self-FK ditambahkan setelah CREATE TABLE karena PostgreSQL menambahkan PK UUID setelah tabel dibuat
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreign('revises_invoice_id')->references('id')->on('invoices')->restrictOnDelete();
        });

        // [Tahap 3] Tabel baris faktur (terhubung ke item lembar kerja atau baris diskon bernilai NULL)
        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('invoice_id')->index()->constrained('invoices')->cascadeOnDelete();
            $table->foreignUuid('job_order_item_id')->nullable()->index()->constrained('job_order_items')->restrictOnDelete();
            $table->text('description');
            $table->decimal('qty', 12, 3)->nullable();
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->decimal('amount', 15, 2);
            $table->foreignUuid('category_id')->nullable()->index()->constrained('invoice_line_categories')->restrictOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            // Baris diskon memiliki job_order_item_id NULL sehingga diperbolehkan lebih dari satu per faktur
            $table->unique(['invoice_id', 'job_order_item_id']);
        });
    }

    // ========================================================================
    // 2. ROLLBACK MIGRASI (DOWN)
    // ========================================================================

    /**
     * Menghapus tabel baris faktur, faktur, dan rekening bank dalam urutan terbalik.
     */
    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');

        DB::statement('DROP INDEX IF EXISTS bank_accounts_one_default_per_currency');
        Schema::dropIfExists('bank_accounts');
    }
};
