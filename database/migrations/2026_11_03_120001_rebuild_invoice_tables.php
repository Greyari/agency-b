<?php

use App\Support\Audit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B6: invoices are rebuilt on the job sheet. The old invoices, lines and attachment rows are DELETED (owner decision
 * K-32). Their files stay on the attachments disk; the dump taken before the release lists them. There is no way back
 * for the data but that dump: down() restores only the old, empty schema.
 */
return new class extends Migration
{
    private const ACK = 'delete-old-invoices';

    public function up(): void
    {
        $issued = DB::table('invoices')->whereNull('deleted_at')->whereIn('status', ['sent', 'paid'])->count();

        if ($issued > 0 && config('agency.invoice_rebuild_ack') !== self::ACK) {
            throw new RuntimeException(
                "This release deletes the old invoices and {$issued} of them are sent or paid. Nothing was changed. "
                .'Make sure a fresh dump exists, then set the App Setting INVOICE_REBUILD_ACK='.self::ACK.' and restart. '
                .'See DEPLOYMENT.md, "Rilis B4–B6".'
            );
        }

        $counts = [
            'invoices' => DB::table('invoices')->count(),
            'issued' => $issued,
            'lines' => DB::table('invoice_lines')->count(),
            'attachments' => DB::table('invoice_line_attachments')->count(),
        ];

        $this->seedCounters();

        Schema::dropIfExists('invoice_line_attachments');
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');

        $this->createNewTables();

        if ($counts['invoices'] > 0) {
            Audit::record(Audit::ADMIN, 'invoices.rebuilt', 'Deleted the old invoices (B6 rebuild)', null, $counts);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('bank_accounts');

        $this->createOldTables();
    }

    /** New numbers continue after the highest old one of each year. Rows that are not real AST.INV numbers do not count. */
    private function seedCounters(): void
    {
        $highest = [];

        foreach (DB::table('invoices')->pluck('invoice_number') as $number) {
            if (preg_match('#^(\d{1,9})/AST\.INV/[IVXLC]+/(\d{4})$#', trim((string) $number), $m)) {
                $highest[(int) $m[2]] = max($highest[(int) $m[2]] ?? 0, (int) $m[1]);
            }
        }

        foreach ($highest as $year => $last) {
            DB::table('document_counters')->upsert(
                [['scope' => 'invoice', 'year' => $year, 'last' => $last, 'created_at' => now(), 'updated_at' => now()]],
                ['scope', 'year'],
                ['last', 'updated_at'],
            );
        }
    }

    private function createNewTables(): void
    {
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('currency', 3)->index();
            $table->string('bank_name');
            $table->string('account_name');
            $table->string('account_number', 64);
            $table->string('swift_code', 34)->nullable();
            $table->string('branch')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // One default per currency. The same statement runs on PostgreSQL and SQLite (bare boolean predicate, checked on SQLite 3.53).
        DB::statement('CREATE UNIQUE INDEX bank_accounts_one_default_per_currency ON bank_accounts (currency) WHERE is_default');

        Schema::create('invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // The index and constraint keep the names B3's tests read: invoices_job_order_id_index, invoices_job_order_id_foreign.
            $table->foreignUuid('job_order_id')->index()->constrained('job_orders')->restrictOnDelete();
            $table->string('type');
            $table->string('status')->default('draft')->index();
            $table->string('invoice_number')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->uuid('revises_invoice_id')->nullable()->unique();
            $table->string('currency', 3);
            $table->date('invoice_date')->nullable()->index();
            $table->date('due_date')->nullable();
            $table->foreignUuid('bank_account_id')->nullable()->index()->constrained('bank_accounts')->restrictOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->json('issue_snapshot')->nullable();
            $table->text('notes')->nullable();
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();

            // NULL numbers do not collide, on either database, so unnumbered drafts are free.
            $table->unique(['invoice_number', 'revision']);
        });

        // Separately: on PostgreSQL a uuid primary key is added AFTER the create, so an inline self-reference finds no key to point at.
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreign('revises_invoice_id')->references('id')->on('invoices')->restrictOnDelete();
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('invoice_id')->index()->constrained('invoices')->cascadeOnDelete();
            $table->foreignUuid('job_order_item_id')->nullable()->index()->constrained('job_order_items')->restrictOnDelete();
            $table->text('description');
            $table->decimal('qty', 12, 3)->nullable();
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->decimal('amount', 15, 2);
            $table->foreignUuid('category_id')->nullable()->index()->constrained('invoice_line_categories')->restrictOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            // Discount lines have a NULL item and are free.
            $table->unique(['invoice_id', 'job_order_item_id']);
        });
    }

    /** The shape the tables had after B3, down to the index names. */
    private function createOldTables(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('job_order_id')->index()->constrained('job_orders');
            $table->uuid('client_id')->nullable()->index();
            $table->string('invoice_number')->index();
            $table->string('type')->default('proforma');
            $table->string('currency', 3)->default('USD');
            $table->date('invoice_date')->nullable();
            $table->string('billed_to')->nullable();
            $table->string('status')->default('draft')->index();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->decimal('total', 16, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement('CREATE UNIQUE INDEX invoices_number_type_unique ON invoices (invoice_number, type) WHERE deleted_at IS NULL');

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('invoice_id')->index()->constrained('invoices')->cascadeOnDelete();
            $table->text('description');
            $table->decimal('amount', 16, 2)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->foreignUuid('category_id')->nullable()->constrained('invoice_line_categories')->nullOnDelete();
            $table->decimal('cost', 15, 2)->default(0);
            $table->softDeletes();
        });

        Schema::create('invoice_line_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('invoice_line_id')->index();
            $table->string('file_path');
            $table->string('file_name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamps();

            $table->foreign('invoice_line_id')->references('id')->on('invoice_lines')->cascadeOnDelete();
        });
    }
};
