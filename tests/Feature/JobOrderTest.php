<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class JobOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Passport::actingAs(User::factory()->create(['role' => 'Ops']));
    }

    public function test_store_finds_or_creates_the_local_vessel_by_name(): void
    {
        $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV Ocean Star'])->assertCreated();
        $this->postJson('/api/v1/job-orders', ['vesselName' => '  mv ocean star '])->assertCreated();

        $this->assertSame(1, AgencyVessel::count());
        $this->assertDatabaseCount('job_orders', 2);
    }

    public function test_departure_cannot_precede_arrival(): void
    {
        $this->postJson('/api/v1/job-orders', [
            'vesselName' => 'MV OCEAN STAR',
            'eta' => '2026-07-10',
            'etd' => '2026-07-08',
        ])->assertStatus(422)->assertJsonValidationErrors('etd');
    }

    public function test_etd_without_eta_is_allowed(): void
    {
        $this->postJson('/api/v1/job-orders', [
            'vesselName' => 'MV OCEAN STAR',
            'etd' => '2026-07-08',
        ])->assertCreated();
    }

    public function test_follow_ups_are_appended_to_the_call(): void
    {
        $id = $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV OCEAN STAR'])->json('data.id');

        $this->postJson("/api/v1/job-orders/{$id}/follow-ups", [
            'date' => '2026-07-10',
            'note' => 'Awaiting owner confirmation on tariff.',
        ])->assertCreated()->assertJsonCount(1, 'data.follow_ups');
    }

    public function test_a_header_only_update_does_not_reset_the_status(): void
    {
        $id = $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV OCEAN STAR'])->json('data.id');
        $this->postJson("/api/v1/job-orders/{$id}/status", ['status' => 'ongoing'])->assertOk();

        // A minimal PUT (no status field) used to silently reset to 'enquiry'.
        $this->putJson("/api/v1/job-orders/{$id}", ['vesselName' => 'MV OCEAN STAR', 'location' => 'Batam'])
            ->assertOk();

        $this->assertDatabaseHas('job_orders', ['id' => $id, 'status' => 'ongoing', 'location' => 'Batam']);
    }
}
