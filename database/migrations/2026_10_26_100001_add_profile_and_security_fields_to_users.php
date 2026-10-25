<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Self-service profile: the contact number and the interface language the user picked.
            $table->string('phone', 50)->nullable();
            $table->string('locale', 5)->nullable();

            // Set when an administrator hands out a temporary password (batch reset, import): every
            // API call except sign-out and change-password is refused until the user chooses their own.
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('password_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['phone', 'locale', 'must_change_password', 'password_changed_at']);
        });
    }
};
