<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\PortCall;

class InvoiceCascadeDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_an_invoice_soft_deletes_its_lines()
    {
        $vessel = \App\Models\AgencyVessel::create(['name' => 'MV TEST', 'is_active' => true]);
        $portCall = PortCall::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => 'MV TEST',
            'status' => 'ongoing',
        ]);
        $invoice = Invoice::create([
            'port_call_id' => $portCall->id,
            'invoice_number' => 'INV-001',
            'type' => 'final',
            'currency' => 'USD',
            'status' => 'draft',
            'total' => '100',
        ]);

        $line = InvoiceLine::create([
            'invoice_id' => $invoice->id,
            'description' => 'Test line',
            'amount' => 100,
        ]);

        $invoice->delete();

        $this->assertSoftDeleted($invoice);
        $this->assertSoftDeleted($line);
    }

    public function test_restoring_an_invoice_restores_its_lines()
    {
        $vessel = \App\Models\AgencyVessel::create(['name' => 'MV TEST', 'is_active' => true]);
        $portCall = PortCall::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => 'MV TEST',
            'status' => 'ongoing',
        ]);
        $invoice = Invoice::create([
            'port_call_id' => $portCall->id,
            'invoice_number' => 'INV-002',
            'type' => 'final',
            'currency' => 'USD',
            'status' => 'draft',
            'total' => '100',
        ]);

        $line = InvoiceLine::create([
            'invoice_id' => $invoice->id,
            'description' => 'Test line',
            'amount' => 100,
        ]);

        $invoice->delete();
        $invoice->restore();

        $this->assertNotSoftDeleted($invoice);
        $this->assertNotSoftDeleted($line);
    }
}
