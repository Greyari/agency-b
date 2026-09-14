<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two-team split (owner decision 2026-07-15): the single Staff role becomes
 * Ops (ships & marketing — board, clients, vessels) and Finance (invoices).
 * Existing Staff accounts land in Ops; move finance people over by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('role', 'Staff')->update(['role' => 'Ops']);

        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('Ops')->change();
        });
    }

    public function down(): void
    {
        DB::table('users')->whereIn('role', ['Ops', 'Finance'])->update(['role' => 'Staff']);

        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('Staff')->change();
        });
    }
};
