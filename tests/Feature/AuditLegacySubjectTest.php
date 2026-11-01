<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

final class AuditLegacySubjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_rows_written_before_b3_read_as_job_orders_and_are_never_rewritten(): void
    {
        $id = (string) Str::uuid7();
        DB::table('activity_log')->insert([
            'log_name' => 'data', 'description' => 'Port call updated', 'event' => 'updated',
            'subject_type' => 'App\Models\PortCall', 'subject_id' => $id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Passport::actingAs(User::factory()->create(['role' => 'Admin', 'is_active' => true]));

        $row = collect($this->getJson('/api/v1/audit/logs')->assertOk()->json('data'))->firstWhere('subject_id', $id);

        $this->assertSame('JobOrder', $row['subject_type']);
        $this->assertSame('Job order updated', $row['description']);
        $this->assertSame('App\Models\PortCall', DB::table('activity_log')->where('subject_id', $id)->value('subject_type'));
    }

    public function test_new_rows_are_written_under_the_new_name(): void
    {
        $vessel = AgencyVessel::create(['name' => 'MV AUDIT']);
        $jobOrder = JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name]);

        $this->assertDatabaseHas('activity_log', [
            'subject_type' => JobOrder::class, 'subject_id' => $jobOrder->id, 'description' => 'Job order created',
        ]);
    }
}
