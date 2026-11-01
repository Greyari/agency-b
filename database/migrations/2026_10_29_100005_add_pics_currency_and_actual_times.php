<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_orders', function (Blueprint $table) {
            // Two user accounts replace the free-text pic_internal, which stays as read-only history.
            // Indexed: PostgreSQL does not index a foreign key itself (same rule as 2026_07_15_100003).
            $table->foreignId('marketing_pic_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->foreignId('ops_pic_id')->nullable()->index()->constrained('users')->nullOnDelete();
            // One currency per job order. Existing ones take the shared currency of their billable invoices, otherwise USD (owner decision Q1 (b)); new ones take the client's default.
            $table->string('currency', 3)->default('USD');
            // Actual arrival and departure, next to the planned ETA/ETD dates.
            $table->timestamp('ata')->nullable();
            $table->timestamp('atd')->nullable();
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->string('default_currency', 3)->default('USD');
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
        });

        // Owner decision Q1 (b), 2026-11-01: an existing job order whose billable invoices all share one currency
        // takes it; every other one stays USD. "Billable" is JobOrder::hasBillableInvoices(): not deleted, and out
        // of draft or holding a live line, so the automatic empty master draft does not count.
        $billable = "i.deleted_at IS NULL AND (i.status <> 'draft' OR EXISTS ("
            .'SELECT 1 FROM invoice_lines l WHERE l.invoice_id = i.id AND l.deleted_at IS NULL))';

        DB::statement('UPDATE job_orders SET currency = ('
            ."SELECT MIN(i.currency) FROM invoices i WHERE i.job_order_id = job_orders.id AND {$billable}"
            .') WHERE id IN ('
            ."SELECT i.job_order_id FROM invoices i WHERE {$billable} GROUP BY i.job_order_id "
            ."HAVING COUNT(DISTINCT i.currency) = 1 AND MIN(i.currency) IN ('USD', 'SGD', 'IDR'))");

        // Untouched drafts follow their job order, as JobOrderController::update() does when the currency changes.
        DB::statement('UPDATE invoices SET currency = ('
            .'SELECT jo.currency FROM job_orders jo WHERE jo.id = invoices.job_order_id'
            .") WHERE deleted_at IS NULL AND status = 'draft' AND NOT EXISTS ("
            .'SELECT 1 FROM invoice_lines l WHERE l.invoice_id = invoices.id AND l.deleted_at IS NULL)');
    }

    public function down(): void
    {
        // The draft currencies set by up() stay: an empty draft holds nothing that depends on them.
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['default_currency', 'payment_terms_days']);
        });

        Schema::table('job_orders', function (Blueprint $table) {
            // SQLite's DROP COLUMN refuses an indexed column: drop the index first.
            $table->dropIndex(['marketing_pic_id']);
            $table->dropIndex(['ops_pic_id']);
            $table->dropConstrainedForeignId('marketing_pic_id');
            $table->dropConstrainedForeignId('ops_pic_id');
            $table->dropColumn(['currency', 'ata', 'atd']);
        });
    }
};
