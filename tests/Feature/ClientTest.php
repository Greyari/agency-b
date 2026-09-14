<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\PortCall;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Clients are the local system of record — no Master Data needed at runtime.
 */
class ClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Passport::actingAs(User::factory()->create(['role' => 'Ops']));
    }

    public function test_ops_can_create_and_list_a_client(): void
    {
        $this->postJson('/api/v1/clients', [
            'name' => 'PT. Boskalis',
            'contactEmail' => 'ops@boskalis.example',
        ])->assertCreated()->assertJsonPath('data.name', 'PT. Boskalis');

        $this->getJson('/api/v1/clients')
            ->assertOk()
            ->assertJsonPath('data.0.contact_email', 'ops@boskalis.example');
    }

    public function test_duplicate_names_are_rejected_case_insensitively(): void
    {
        Client::create(['name' => 'DEME Singapore']);

        $this->postJson('/api/v1/clients', ['name' => 'deme singapore'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_renaming_a_client_updates_port_call_snapshots(): void
    {
        $client = Client::create(['name' => 'Old Name']);
        $vessel = AgencyVessel::create(['name' => 'MV TEST']);
        $call = PortCall::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => 'MV TEST',
            'owner_id' => $client->id,
            'owner_name' => 'Old Name',
            'status' => 'ongoing',
        ]);

        $this->putJson("/api/v1/clients/{$client->id}", ['name' => 'New Name'])->assertOk();

        $this->assertDatabaseHas('port_calls', ['id' => $call->id, 'owner_name' => 'New Name']);
    }

    public function test_a_client_with_port_calls_cannot_be_deleted(): void
    {
        Passport::actingAs(User::factory()->create(['role' => 'Admin']));

        $client = Client::create(['name' => 'Has Calls']);
        $vessel = AgencyVessel::create(['name' => 'MV TEST']);
        PortCall::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => 'MV TEST',
            'owner_id' => $client->id,
            'owner_name' => 'Has Calls',
            'status' => 'departed',
        ]);

        $this->deleteJson("/api/v1/clients/{$client->id}")->assertStatus(422);
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'deleted_at' => null]);
    }

    public function test_finance_cannot_write_clients(): void
    {
        Passport::actingAs(User::factory()->create(['role' => 'Finance']));

        $this->postJson('/api/v1/clients', ['name' => 'Nope'])->assertForbidden();
    }
}
