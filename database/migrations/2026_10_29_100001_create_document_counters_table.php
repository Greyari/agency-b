<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One row per (document type, business year). Written only by App\Services\DocumentNumbers. */
    public function up(): void
    {
        Schema::create('document_counters', function (Blueprint $table) {
            $table->string('scope', 50);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last')->default(0);
            $table->timestamps();
            $table->primary(['scope', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_counters');
    }
};
