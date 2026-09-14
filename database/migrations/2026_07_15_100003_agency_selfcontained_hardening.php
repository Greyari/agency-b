<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Self-contained hardening (2026-07-15), bundled with the local clients table:
 *  - invoices.client_id — structured billed-party link (billed_to stays the
 *    printed-name snapshot) so Finance can aggregate receivables per client;
 *  - invoices.sent_at / paid_at — lifecycle timestamps for the revenue report;
 *  - index the FK columns Postgres does not auto-index;
 *  - functional unique index on agency_vessels(LOWER(name)) so the find-or-
 *    create in PortCallController can't race two rows for one vessel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->uuid('client_id')->nullable()->after('port_call_id')->index();
            $table->timestamp('sent_at')->nullable()->after('status');
            $table->timestamp('paid_at')->nullable()->after('sent_at');
        });

        // Best-effort backfill: link invoices to the client whose name matches
        // the free-text billed_to (case-insensitive). Unmatched rows stay null.
        // Done in PHP so it is portable across Postgres and the sqlite test DB.
        $clientsByName = DB::table('clients')->get(['id', 'name'])
            ->keyBy(fn ($c) => mb_strtolower(trim($c->name)));

        DB::table('invoices')
            ->whereNull('client_id')
            ->whereNotNull('billed_to')
            ->orderBy('id')
            ->chunkById(500, function ($invoices) use ($clientsByName) {
                foreach ($invoices as $invoice) {
                    $match = $clientsByName->get(mb_strtolower(trim((string) $invoice->billed_to)));
                    if ($match !== null) {
                        DB::table('invoices')->where('id', $invoice->id)->update(['client_id' => $match->id]);
                    }
                }
            });

        Schema::table('follow_ups', fn (Blueprint $t) => $t->index('port_call_id'));
        Schema::table('port_calls', fn (Blueprint $t) => $t->index('agency_vessel_id'));
        Schema::table('invoices', fn (Blueprint $t) => $t->index('port_call_id'));
        Schema::table('invoice_lines', fn (Blueprint $t) => $t->index('invoice_id'));

        DB::statement(
            'CREATE UNIQUE INDEX agency_vessels_name_unique'
            .' ON agency_vessels (LOWER(name)) WHERE deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS agency_vessels_name_unique');

        Schema::table('invoice_lines', fn (Blueprint $t) => $t->dropIndex(['invoice_id']));
        Schema::table('invoices', fn (Blueprint $t) => $t->dropIndex(['port_call_id']));
        Schema::table('port_calls', fn (Blueprint $t) => $t->dropIndex(['agency_vessel_id']));
        Schema::table('follow_ups', fn (Blueprint $t) => $t->dropIndex(['port_call_id']));

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['client_id', 'sent_at', 'paid_at']);
        });
    }
};
