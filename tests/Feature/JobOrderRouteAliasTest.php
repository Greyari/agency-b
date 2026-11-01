<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * The port-calls URLs live one more release (B3) so a browser tab still running the previous SPA bundle keeps
 * working while the API deploys. Remove this test together with the alias in B4.
 */
final class JobOrderRouteAliasTest extends TestCase
{
    use RefreshDatabase;

    private function actAs(string $role): void
    {
        Passport::actingAs(User::factory()->create(['role' => $role, 'is_active' => true]));
    }

    private function jobOrder(string $status = 'ongoing'): JobOrder
    {
        $vessel = AgencyVessel::create(['name' => 'MV ALIAS '.$status]);

        return JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name, 'status' => $status]);
    }

    public function test_the_old_port_call_urls_reach_the_job_order_endpoints(): void
    {
        $this->actAs('Ops');

        $id = $this->postJson('/api/v1/port-calls', ['vesselName' => 'MV ALIAS', 'status' => 'enquiry'])
            ->assertCreated()->json('data.id');

        $this->assertDatabaseHas('job_orders', ['id' => $id, 'vessel_name' => 'MV ALIAS']);
        $this->getJson('/api/v1/port-calls?status=enquiry')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->putJson("/api/v1/port-calls/{$id}", ['vesselName' => 'MV ALIAS', 'location' => 'Batam'])->assertOk();
        $this->postJson("/api/v1/port-calls/{$id}/follow-ups", ['date' => '2026-10-29', 'note' => 'Called the agent'])->assertCreated();
        $this->postJson("/api/v1/port-calls/{$id}/requests", ['description' => 'Fresh water'])->assertCreated();
        $this->postJson("/api/v1/port-calls/{$id}/status", ['status' => 'ongoing'])->assertOk();

        $this->assertDatabaseHas('job_orders', ['id' => $id, 'status' => 'ongoing', 'location' => 'Batam']);
        $this->assertDatabaseHas('follow_ups', ['job_order_id' => $id, 'note' => 'Called the agent']);
    }

    public function test_both_urls_list_the_same_job_orders(): void
    {
        $this->actAs('Finance');
        $this->jobOrder();

        $this->assertSame(
            $this->getJson('/api/v1/job-orders?status=ongoing')->assertOk()->json('data'),
            $this->getJson('/api/v1/port-calls?status=ongoing')->assertOk()->json('data'),
        );
    }

    public function test_an_invoice_still_accepts_the_old_port_call_id_key(): void
    {
        $this->actAs('Finance');
        $jobOrder = $this->jobOrder();

        $this->postJson('/api/v1/invoices', [
            'portCallId' => $jobOrder->id, 'invoiceNumber' => 'T-LEGACY-1', 'type' => 'proforma', 'currency' => 'USD', 'lines' => [],
        ])->assertCreated()->assertJsonPath('data.job_order_id', $jobOrder->id);

        $other = $this->jobOrder('enquiry');
        $this->postJson('/api/v1/invoices', [
            'portCallId' => $other->id, 'invoiceNumber' => 'T-LEGACY-2', 'type' => 'proforma', 'currency' => 'USD', 'lines' => [],
        ])->assertCreated()->assertJsonPath('data.job_order_id', $other->id);

        $response = $this->getJson('/api/v1/invoices?portCallId='.$jobOrder->id)->assertOk();

        $this->assertCount(1, $response->json('data'));
        $response->assertJsonPath('data.0.job_order.id', $jobOrder->id);
    }
}
