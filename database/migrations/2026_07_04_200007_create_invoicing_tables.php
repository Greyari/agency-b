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
            $table->string('location', 120)->default('Indonesia');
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
            $table->uuid('less_proforma_id')->nullable()->index();
            $table->decimal('advance_deduction', 15, 2)->nullable();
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
            $table->foreign('less_proforma_id')->references('id')->on('invoices')->nullOnDelete();
        });

        // [Tahap 3] Tabel baris faktur (terhubung ke item lembar kerja, baris handling fee, atau diskon bernilai NULL)
        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('invoice_id')->index()->constrained('invoices')->cascadeOnDelete();
            $table->foreignUuid('job_order_item_id')->nullable()->index()->constrained('job_order_items')->restrictOnDelete();
            $table->uuid('parent_line_id')->nullable()->index();
            $table->string('line_kind', 24)->default('item');
            $table->date('service_date')->nullable();
            $table->string('crew_name', 120)->nullable();
            $table->text('description');
            $table->text('formula_text')->nullable();
            $table->decimal('qty', 12, 3)->nullable();
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->decimal('discount_pct', 5, 2)->nullable();
            $table->decimal('amount', 15, 2);
            $table->foreignUuid('category_id')->nullable()->index()->constrained('invoice_line_categories')->restrictOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            // Satu item dapat menghasilkan baris biaya (`item`) dan baris handling terpisah (`handling_fee`),
            // sedangkan baris diskon/header/catatan memiliki job_order_item_id NULL sehingga bebas berulang.
            $table->unique(['invoice_id', 'job_order_item_id', 'line_kind']);
        });

        // Self-FK parent_line_id ditambahkan setelah CREATE TABLE demi kompatibilitas PostgreSQL
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->foreign('parent_line_id')->references('id')->on('invoice_lines')->cascadeOnDelete();
        });

        // [Tahap 4] Tabel cicilan / pembayaran fleksibel per invoice
        Schema::create('invoice_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('invoice_id')->index()->constrained('invoices')->cascadeOnDelete();
            $table->date('payment_date');
            $table->decimal('amount', 15, 2);
            $table->foreignUuid('bank_account_id')->nullable()->index()->constrained('bank_accounts')->nullOnDelete();
            $table->string('reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    // ========================================================================
    // 2. ROLLBACK MIGRASI (DOWN)
    // ========================================================================

    /**
     * Menghapus tabel pembayaran, baris faktur, faktur, dan rekening bank dalam urutan terbalik.
     */
    public function down(): void
    {
        Schema::dropIfExists('invoice_payments');

        if (Schema::hasTable('invoice_lines')) {
            DB::table('invoice_lines')->whereNotNull('parent_line_id')->update(['parent_line_id' => null]);
        }
        Schema::dropIfExists('invoice_lines');

        if (Schema::hasTable('invoices')) {
            DB::table('invoices')
                ->whereNotNull('revises_invoice_id')
                ->orWhereNotNull('less_proforma_id')
                ->update(['revises_invoice_id' => null, 'less_proforma_id' => null]);
        }
        Schema::dropIfExists('invoices');

        DB::statement('DROP INDEX IF EXISTS bank_accounts_one_default_per_currency');
        Schema::dropIfExists('bank_accounts');
    }
};
