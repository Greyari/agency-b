<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\PortCall;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceActivityControllerTest extends TestCase
{
    use RefreshDatabase;

    private function createInvoice(): Invoice
    {
        $vessel = \App\Models\AgencyVessel::create(['name' => 'Test Vessel Activity']);
        $portCall = PortCall::create(['vessel_name' => 'Test Activity', 'status' => 'ongoing', 'agency_vessel_id' => $vessel->id]);
        return Invoice::create([
            'port_call_id' => $portCall->id,
            'invoice_number' => 'INV-ACT-1',
            'type' => 'proforma',
            'currency' => 'USD',
            'total' => 100
        ]);
    }

    public function test_can_get_activities_for_invoice_and_lines()
    {
        $user = User::factory()->create(['role' => 'Finance']);
        $this->actingAs($user, 'api');

        $invoice = $this->createInvoice();
        
        // Trigger an update to log activity on Invoice
        $invoice->update(['status' => 'sent']);
        
        // Trigger creation and update to log activity on InvoiceLine
        $line = InvoiceLine::create([
            'invoice_id' => $invoice->id,
            'description' => 'Test Line',
            'amount' => 100
        ]);
        
        $line->update(['amount' => 200]);

        $response = $this->getJson("/api/v1/invoices/{$invoice->id}/activities");

        $response->assertStatus(200);
        
        $data = $response->json('data');
        $this->assertIsArray($data);
        
        // We expect at least the invoice update and line creation/update activities
        $this->assertGreaterThanOrEqual(1, count($data));
    }
}
