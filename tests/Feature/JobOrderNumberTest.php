<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use RuntimeException;
use Tests\TestCase;

final class JobOrderNumberTest extends TestCase
{
    use RefreshDatabase;

    private function ops(): void
    {
        Passport::actingAs(User::factory()->create(['role' => 'Ops', 'is_active' => true]));
    }

    private function make(): JobOrder
    {
        $vessel = AgencyVessel::create(['name' => 'MV NUM '.Str::random(6)]);

        return JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name]);
    }

    public function test_a_new_job_order_gets_the_next_number_of_its_year(): void
    {
        $this->ops();
        $this->travelTo(Carbon::parse('2026-10-29 03:00:00', 'UTC'));

        $this->assertSame('0001/AST.JO/2026', $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV ONE'])->assertCreated()->json('data.jo_number'));
        $this->assertSame('0002/AST.JO/2026', $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV TWO'])->assertCreated()->json('data.jo_number'));
    }

    public function test_new_years_eve_in_batam_already_counts_for_the_new_year(): void
    {
        $this->ops();
        $this->travelTo(Carbon::parse('2026-12-31 17:30:00', 'UTC')); // 1 Jan 2027, 00:30 WIB

        $this->assertSame('0001/AST.JO/2027', $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV NEW YEAR'])->json('data.jo_number'));
    }

    public function test_a_supplied_number_is_overwritten_by_the_counter(): void
    {
        $vessel = AgencyVessel::create(['name' => 'MV FORGED']);
        $jobOrder = new JobOrder(['agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name]);
        $jobOrder->forceFill(['jo_number' => '9999/AST.JO/2026'])->save();

        $this->assertMatchesRegularExpression('~^0001/AST\.JO/\d{4}$~', $jobOrder->jo_number);
    }

    public function test_numbers_are_never_reused_after_a_delete(): void
    {
        $this->travelTo(Carbon::parse('2026-05-01 03:00:00', 'UTC'));

        $first = $this->make();
        $first->delete();
        $second = $this->make();
        $second->forceDelete();
        $third = $this->make();

        $this->assertSame(['0001/AST.JO/2026', '0002/AST.JO/2026', '0003/AST.JO/2026'], [$first->jo_number, $second->jo_number, $third->jo_number]);
    }

    public function test_the_number_widens_past_9999_instead_of_capping(): void
    {
        $this->travelTo(Carbon::parse('2026-05-01 03:00:00', 'UTC'));
        DB::table('document_counters')->insert(['scope' => 'job_order', 'year' => 2026, 'last' => 9999, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame('10000/AST.JO/2026', $this->make()->jo_number);
    }

    public function test_a_create_that_rolls_back_gives_its_number_back(): void
    {
        $this->travelTo(Carbon::parse('2026-05-01 03:00:00', 'UTC'));

        try {
            DB::transaction(function () {
                $this->make();

                throw new RuntimeException('the master draft could not be opened');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame('0001/AST.JO/2026', $this->make()->jo_number);
    }

    public function test_the_board_search_finds_a_job_order_by_its_number(): void
    {
        $this->ops();
        $this->travelTo(Carbon::parse('2026-05-01 03:00:00', 'UTC'));
        $this->make();
        $second = $this->make();

        $this->getJson('/api/v1/job-orders?status=enquiry&search=0002/AST')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $second->id);
    }

    public function test_the_number_is_required_and_unique_in_the_schema(): void
    {
        $column = collect(Schema::getColumns('job_orders'))->firstWhere('name', 'jo_number');
        $this->assertFalse($column['nullable']);

        $taken = $this->make()->jo_number;
        $vessel = AgencyVessel::create(['name' => 'MV DUPLICATE']);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('job_orders')->insert([
            'id' => (string) Str::uuid7(), 'agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name,
            'status' => 'enquiry', 'jo_number' => $taken,
        ]);
    }
}
