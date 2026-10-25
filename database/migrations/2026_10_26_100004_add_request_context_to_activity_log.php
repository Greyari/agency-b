<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Audit trail needs "from where": the caller's address and browser, first-class and filterable
     * rather than buried in the JSON properties. Plus the indexes the audit screen filters on.
     */
    public function up(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();

            $table->index(['log_name', 'created_at'], 'activity_log_module_time');
            $table->index('created_at', 'activity_log_time');
            $table->index('event', 'activity_log_event');
        });
    }

    public function down(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->dropIndex('activity_log_module_time');
            $table->dropIndex('activity_log_time');
            $table->dropIndex('activity_log_event');
            $table->dropColumn(['ip_address', 'user_agent']);
        });
    }
};
