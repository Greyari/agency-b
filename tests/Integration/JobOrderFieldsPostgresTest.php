<?php

namespace Tests\Integration;

use App\Models\AgencyVessel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;

/**
 * Task 8 on the database production runs. The input guards exist only because PostgreSQL refuses a malformed or
 * out-of-range literal against a bigint or uuid column (22P02, 22003) where SQLite matches nothing, so the Feature
 * suite, which CI runs on SQLite, cannot see them go. The migration's backfill and foreign keys are read from the
 * real catalog.
 */
final class JobOrderFieldsPostgresTest extends PostgresTestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_10_29_100005_add_pics_currency_and_actual_times.php';

    private function ops(): void
    {
        Passport::actingAs(User::factory()->create(['role' => 'Ops', 'is_active' => true]));
    }

    public function test_malformed_ids_in_a_job_order_are_a_422_not_a_500(): void
    {
        $this->ops();

        // The type rule fails first and Laravel then skips `exists`. With `exists` first, these are 500s (22P02, 22003).
        $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV BAD PIC', 'opsPicId' => 'abc'])
            ->assertUnprocessable()->assertJsonValidationErrors(['ops_pic_id']);
        $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV BAD PIC', 'marketingPicId' => '99999999999999999999'])
            ->assertUnprocessable()->assertJsonValidationErrors(['marketing_pic_id']);
        $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV BAD OWNER', 'ownerId' => 'not-a-uuid'])
            ->assertUnprocessable()->assertJsonValidationErrors(['owner_id']);
    }

    public function test_pic_options_ignore_malformed_and_out_of_range_ids(): void
    {
        $this->ops();
        $user = User::factory()->create(['name' => 'Real PIC']);

        $this->getJson('/api/v1/job-orders/pic-options?ids[]=abc')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/job-orders/pic-options?ids[]=99999999999999999999')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/job-orders/pic-options?ids[]=abc&ids[]={$user->id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Real PIC');
    }

    public function test_existing_rows_get_usd_and_the_pic_keys_are_indexed_and_cleared_when_the_user_goes(): void
    {
        // This migration reads the invoices as they were before B6.
        (require database_path('migrations/2026_11_03_120001_rebuild_invoice_tables.php'))->down();

        $migration = require database_path('migrations/'.self::MIGRATION);
        $migration->down();

        // A job order and a client written before the migration, as production holds them.
        $vessel = AgencyVessel::create(['name' => 'MV BEFORE B3']);
        $jobOrderId = '0199ffff-0000-7000-8000-0000000000a1';
        $clientId = '0199ffff-0000-7000-8000-0000000000c1';
        DB::table('job_orders')->insert([
            'id' => $jobOrderId, 'agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name,
            'status' => 'departed', 'jo_number' => '0001/AST.JO/2025', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clients')->insert(['id' => $clientId, 'name' => 'Principal Before B3', 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();

        $this->assertSame('USD', DB::table('job_orders')->where('id', $jobOrderId)->value('currency'));
        $client = DB::table('clients')->where('id', $clientId)->first();
        $this->assertSame('USD', $client->default_currency);
        $this->assertNull($client->payment_terms_days);

        // PostgreSQL never indexes a foreign key by itself.
        $indexes = array_column(Schema::getIndexes('job_orders'), 'name');
        $this->assertContains('job_orders_marketing_pic_id_index', $indexes);
        $this->assertContains('job_orders_ops_pic_id_index', $indexes);

        foreach (['marketing_pic_id', 'ops_pic_id'] as $column) {
            $fk = collect(Schema::getForeignKeys('job_orders'))->first(fn (array $f) => $f['columns'] === [$column]);
            $this->assertSame('users', $fk['foreign_table'], $column);
            $this->assertSame('set null', $fk['on_delete'], $column);
        }

        $pic = User::factory()->create();
        DB::table('job_orders')->where('id', $jobOrderId)->update(['marketing_pic_id' => $pic->id, 'ops_pic_id' => $pic->id]);
        DB::table('users')->where('id', $pic->id)->delete();

        $row = DB::table('job_orders')->where('id', $jobOrderId)->first();
        $this->assertNull($row->marketing_pic_id);
        $this->assertNull($row->ops_pic_id);
    }

    public function test_existing_job_orders_take_the_currency_of_their_billable_invoices(): void
    {
        // This migration reads the invoices as they were before B6.
        (require database_path('migrations/2026_11_03_120001_rebuild_invoice_tables.php'))->down();

        $migration = require database_path('migrations/'.self::MIGRATION);
        $migration->down();

        $vessel = AgencyVessel::create(['name' => 'MV BEFORE B3']);
        $jobOrder = function (string $id, string $number) use ($vessel): string {
            DB::table('job_orders')->insert([
                'id' => $id, 'agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name,
                'status' => 'departed', 'jo_number' => $number, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        };
        $invoice = function (string $id, string $jobOrderId, string $currency, string $status, array $extra = []): string {
            DB::table('invoices')->insert([
                'id' => $id, 'job_order_id' => $jobOrderId, 'invoice_number' => "INV-{$id}",
                'currency' => $currency, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
            ] + $extra);

            return $id;
        };
        $line = function (string $id, string $invoiceId, array $extra = []): void {
            DB::table('invoice_lines')->insert([
                'id' => $id, 'invoice_id' => $invoiceId, 'description' => 'Agency fee', 'amount' => 100,
                'created_at' => now(), 'updated_at' => now(),
            ] + $extra);
        };

        // A sent IDR proforma beside the automatic empty USD master draft, as MACDOW 5 is in production.
        $idr = $jobOrder('0199ffff-0000-7000-8000-0000000000d1', '0001/AST.JO/2025');
        $invoice('0199ffff-0000-7000-8000-0000000001d1', $idr, 'IDR', 'sent');
        $idrDraft = $invoice('0199ffff-0000-7000-8000-0000000001d2', $idr, 'USD', 'draft');
        // A draft holding a live line counts as billable.
        $sgd = $jobOrder('0199ffff-0000-7000-8000-0000000000d2', '0002/AST.JO/2025');
        $line('0199ffff-0000-7000-8000-0000000002e1', $invoice('0199ffff-0000-7000-8000-0000000002d1', $sgd, 'SGD', 'draft'));
        // Two currencies: no single answer, so USD.
        $mixed = $jobOrder('0199ffff-0000-7000-8000-0000000000d3', '0003/AST.JO/2025');
        $invoice('0199ffff-0000-7000-8000-0000000003d1', $mixed, 'USD', 'sent');
        $invoice('0199ffff-0000-7000-8000-0000000003d2', $mixed, 'IDR', 'paid');
        // Nothing billable: an empty draft, a deleted sent invoice, and a draft whose only line is deleted.
        $none = $jobOrder('0199ffff-0000-7000-8000-0000000000d4', '0004/AST.JO/2025');
        $emptyDraft = $invoice('0199ffff-0000-7000-8000-0000000004d1', $none, 'IDR', 'draft');
        $invoice('0199ffff-0000-7000-8000-0000000004d2', $none, 'SGD', 'sent', ['deleted_at' => now()]);
        $deletedLineDraft = $invoice('0199ffff-0000-7000-8000-0000000004d3', $none, 'SGD', 'draft');
        $line('0199ffff-0000-7000-8000-0000000004e1', $deletedLineDraft, ['deleted_at' => now()]);

        $migration->up();

        $currency = fn (string $table, string $id) => DB::table($table)->where('id', $id)->value('currency');
        $this->assertSame('IDR', $currency('job_orders', $idr));
        $this->assertSame('IDR', $currency('invoices', $idrDraft), 'the untouched master draft follows its job order');
        $this->assertSame('SGD', $currency('job_orders', $sgd));
        $this->assertSame('USD', $currency('job_orders', $mixed));
        $this->assertSame('USD', $currency('job_orders', $none));
        $this->assertSame('USD', $currency('invoices', $emptyDraft));
        $this->assertSame('USD', $currency('invoices', $deletedLineDraft));
    }
}
