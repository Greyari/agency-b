<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per sign-in. Passport's oauth_access_tokens knows nothing about the device, so this table
     * carries the where/when/what-browser and points at the live access token; revoking the session
     * revokes that token (and its refresh token), which is what actually ends the sign-in.
     *
     * Additive: nothing in Passport's own tables is altered.
     */
    public function up(): void
    {
        Schema::create('auth_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            // Passport token ids are 80-char hex strings. Rotates on every refresh, hence mutable.
            $table->string('access_token_id', 100)->nullable()->unique();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('browser', 60)->nullable();
            $table->string('platform', 60)->nullable();
            // 'internal' for private/loopback addresses, a place name when a local GeoIP database is configured, else null.
            $table->string('location', 120)->nullable();
            $table->timestamp('last_active_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            // logout | user | admin | password_changed | deactivated | role_changed
            $table->string('revoked_reason', 40)->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['user_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_sessions');
    }
};
