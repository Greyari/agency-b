<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agency (PT. AST port agency) domain — modelled on the "Vessel Summary
 * Update" tracker + proforma invoices (see Agency/README.md).
 * Clients/principals = master `owners` (referenced by UUID + name snapshot);
 * visiting vessels are AGENCY-LOCAL by owner decision, with an optional link
 * to master ships when a caller is group-owned.
 */
return new class extends Migration
{
    public function up(): void
    {
        // External visiting vessels (mostly one-off callers).
        Schema::create('agency_vessels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('flag')->nullable();
            $table->string('grt')->nullable();            // source data is free text ("253 + 2834")
            $table->uuid('master_ship_id')->nullable()->index(); // optional master link
            $table->boolean('is_active')->default(true);
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index('name');
        });

        // One vessel attendance: enquiry → ongoing → departed.
        Schema::create('port_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('agency_vessel_id')->constrained('agency_vessels');
            $table->string('vessel_name');                // snapshot for lists
            $table->uuid('owner_id')->nullable()->index(); // master owners.id (client/principal)
            $table->string('owner_name')->nullable();
            $table->string('status')->default('enquiry'); // enquiry | ongoing | departed | lost
            $table->date('eta')->nullable();
            $table->date('etd')->nullable();
            $table->string('location')->nullable();       // yard/anchorage
            $table->string('superintendent')->nullable();
            $table->string('pic_internal')->nullable();   // VINA / FITRI / GHEA …
            $table->text('notes')->nullable();
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index('status');
            $table->index('eta');
        });

        // Dated follow-up log (replaces the spreadsheet's "UPDATE ON <date>" columns).
        Schema::create('follow_ups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('port_call_id')->constrained('port_calls')->cascadeOnDelete();
            $table->date('follow_up_date');
            $table->text('note');
            $table->string('created_by')->nullable();
            $table->timestamps();
        });

        // Proforma/final invoices per port call (AST.INV numbering kept as text).
        Schema::create('invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('port_call_id')->constrained('port_calls');
            $table->string('invoice_number');             // 0376/AST.INV/V/2026
            $table->string('type')->default('proforma');  // proforma | final
            $table->string('currency', 3)->default('USD'); // USD | SGD | IDR
            $table->date('invoice_date')->nullable();
            $table->string('billed_to')->nullable();
            $table->string('status')->default('draft');   // draft | sent | paid
            $table->decimal('total', 16, 2)->default(0);  // cached sum of lines
            $table->text('notes')->nullable();
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index('invoice_number');
            $table->index('status');
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->text('description');                  // includes the tariff formula text
            $table->decimal('amount', 16, 2)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('follow_ups');
        Schema::dropIfExists('port_calls');
        Schema::dropIfExists('agency_vessels');
    }
};
