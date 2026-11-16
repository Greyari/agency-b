<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** B4: the service catalog. Items say what is sold and how it is priced; prices say what it costs, when, for whom. */
    public function up(): void
    {
        Schema::create('service_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Indexed: PostgreSQL never indexes a foreign key itself, and the category delete guard looks items up by it.
            $table->foreignUuid('category_id')->index()->constrained('invoice_line_categories')->restrictOnDelete();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('pricing_type');
            $table->string('unit')->nullable();
            $table->decimal('default_fee_pct', 5, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('service_item_prices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('service_item_id')->constrained('service_items')->cascadeOnDelete();
            // NULL = the general price, valid for every client. Indexed for the client delete guard and the merge command.
            $table->foreignUuid('client_id')->nullable()->index()->constrained('clients')->restrictOnDelete();
            $table->string('currency', 3);
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->decimal('fee_pct', 5, 2)->nullable();
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->text('notes')->nullable();
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();

            $table->index(['service_item_id', 'client_id', 'currency', 'valid_from'], 'service_item_prices_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_item_prices');
        Schema::dropIfExists('service_items');
    }
};
