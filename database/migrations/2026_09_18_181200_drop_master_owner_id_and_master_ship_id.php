<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropIndex('clients_master_owner_unique');
            $table->dropColumn('master_owner_id');
        });

        Schema::table('agency_vessels', function (Blueprint $table) {
            $table->dropIndex('agency_vessels_master_ship_id_index');
            $table->dropColumn('master_ship_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('agency_vessels', function (Blueprint $table) {
            $table->uuid('master_ship_id')->nullable()->index();
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->uuid('master_owner_id')->nullable();
        });
    }
};
