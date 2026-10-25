<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One row per requested audit-trail export: small ones are built inline, big ones by the queue worker. */
    public function up(): void
    {
        Schema::create('audit_exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('format', 10);
            $table->string('scope', 20);
            $table->json('filters')->nullable();
            // queued | ready | failed
            $table->string('status', 20)->default('queued');
            $table->unsignedInteger('row_count')->default(0);
            $table->string('path')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_exports');
    }
};
