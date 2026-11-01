<?php

use App\Models\JobOrder;
use App\Services\DocumentNumbers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every job order gets a number, the existing ones included: per business year (WIB), oldest first, through
 * the same counter new job orders use, so each year's counter ends at the last number given out. Deleted job
 * orders are numbered too (the column becomes NOT NULL for every row). One migration on purpose: on
 * PostgreSQL it runs in one transaction, so a failed backfill leaves no half-numbered table behind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_orders', function (Blueprint $table) {
            $table->string('jo_number', 32)->nullable()->unique();
        });

        $numbers = app(DocumentNumbers::class);

        // Query builder on purpose: no model hook, no soft-delete scope. Re-reads NULL rows, so it is idempotent.
        while (($rows = DB::table('job_orders')
            ->whereNull('jo_number')
            ->orderByRaw('created_at asc nulls last')
            ->orderBy('id')
            ->limit(500)
            ->get(['id', 'created_at']))->isNotEmpty()) {
            foreach ($rows as $row) {
                $year = DocumentNumbers::yearOf($row->created_at !== null ? Carbon::parse($row->created_at, 'UTC') : now());

                DB::table('job_orders')->where('id', $row->id)->update([
                    'jo_number' => JobOrder::formatNumber($numbers->next(DocumentNumbers::JOB_ORDER, $year), $year),
                ]);
            }
        }

        Schema::table('job_orders', function (Blueprint $table) {
            $table->string('jo_number', 32)->nullable(false)->change();
        });
    }

    /** The counter keeps its value: numbers are never reused, not even after rolling this back. */
    public function down(): void
    {
        Schema::table('job_orders', function (Blueprint $table) {
            $table->dropUnique(['jo_number']);
            $table->dropColumn('jo_number');
        });
    }
};
