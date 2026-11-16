<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * B5: the job sheet. One row per thing the agency does or buys for a job order, priced from the catalog when it is
     * added (a snapshot), with the vendor receipts behind its cost. B6 bills against these rows.
     */
    public function up(): void
    {
        Schema::create('job_order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Restrict everywhere: an item is billing history, so nothing it points at may disappear under it. Indexed because
            // PostgreSQL never indexes a foreign key itself and the delete guards look items up by these columns.
            $table->foreignUuid('job_order_id')->constrained('job_orders')->restrictOnDelete();
            $table->foreignUuid('service_item_id')->nullable()->index()->constrained('service_items')->restrictOnDelete();
            $table->foreignUuid('category_id')->index()->constrained('invoice_line_categories')->restrictOnDelete();
            $table->text('description');
            $table->string('source');
            $table->date('service_date');
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->decimal('cost', 15, 2)->nullable();
            $table->decimal('fee_pct', 5, 2)->nullable();
            $table->decimal('billing_amount', 15, 2)->nullable();
            // True while the amount was typed rather than computed: the only way to tell the two apart.
            $table->boolean('billing_overridden')->default(false);
            $table->string('price_source');
            $table->text('price_override_reason')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['job_order_id', 'service_date']);
        });

        Schema::create('job_order_item_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('job_order_item_id')->index()->constrained('job_order_items')->cascadeOnDelete();
            $table->string('file_path');
            $table->string('file_name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_order_item_attachments');
        Schema::dropIfExists('job_order_items');
    }
};
