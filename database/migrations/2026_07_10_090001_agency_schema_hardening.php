<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Post-review hardening (2026-07-10): AST.INV numbers must be unique per
 * invoice type (a proforma and its final MAY legitimately share one number).
 * Partial unique index so soft-deleted invoices free their number.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'CREATE UNIQUE INDEX invoices_number_type_unique'
            .' ON invoices (invoice_number, type)'
            .' WHERE deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS invoices_number_type_unique');
    }
};
