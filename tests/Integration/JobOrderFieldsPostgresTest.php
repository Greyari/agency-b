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

    public function test_default_currencies_and_pic_keys_are_indexed_and_cleared_when_the_user_goes(): void
    {
        $vessel = AgencyVessel::create(['name' => 'MV CONSOLIDATED']);
        $jobOrderId = '0199ffff-0000-7000-8000-0000000000a1';
        $clientId = '0199ffff-0000-7000-8000-0000000000c1';
        DB::table('job_orders')->insert([
            'id' => $jobOrderId, 'agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name,
            'status' => 'departed', 'jo_number' => '0001/AST.JO/2025', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clients')->insert(['id' => $clientId, 'name' => 'Principal Consolidated', 'created_at' => now(), 'updated_at' => now()]);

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
}
