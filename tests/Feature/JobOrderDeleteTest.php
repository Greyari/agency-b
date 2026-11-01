<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * DELETE /job-orders/{id} (Admin): a call that only holds its untouched master draft
 * can go, together with that draft; one with any invoiced work cannot.
 */
class JobOrderDeleteTest extends TestCase
{
    use RefreshDatabase;

    private JobOrder $call;

    protected function setUp(): void
    {
        parent::setUp();

        Passport::actingAs(User::factory()->create(['role' => 'Admin']));
        $id = $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV DELETE ME'])->assertCreated()->json('data.id');
        $this->call = JobOrder::findOrFail($id);
    }

    public function test_a_call_with_only_its_empty_master_draft_is_deleted_with_it(): void
    {
        $draft = $this->call->invoices()->sole();

        $this->deleteJson("/api/v1/job-orders/{$this->call->id}")->assertNoContent();

        $this->assertSoftDeleted($this->call);
        $this->assertSoftDeleted($draft);
    }

    public function test_a_call_whose_invoice_has_lines_cannot_be_deleted(): void
    {
        $this->call->invoices()->sole()->lines()->create(['description' => 'Agency fee', 'amount' => 100]);

        $this->deleteJson("/api/v1/job-orders/{$this->call->id}")->assertStatus(422);

        $this->assertNotSoftDeleted($this->call);
    }

    public function test_a_call_with_a_sent_or_paid_invoice_cannot_be_deleted(): void
    {
        foreach (['sent', 'paid'] as $status) {
            $this->call->invoices()->sole()->update(['status' => $status]);

            $this->deleteJson("/api/v1/job-orders/{$this->call->id}")->assertStatus(422);

            $this->assertNotSoftDeleted($this->call);
        }
    }

    public function test_only_admin_deletes_job_orders_and_invoices(): void
    {
        $invoice = $this->call->invoices()->sole();
        Passport::actingAs(User::factory()->create(['role' => 'Ops']));
        $this->deleteJson("/api/v1/job-orders/{$this->call->id}")->assertForbidden();

        Passport::actingAs(User::factory()->create(['role' => 'Finance']));
        $this->deleteJson("/api/v1/invoices/{$invoice->id}")->assertForbidden();

        $this->assertNotSoftDeleted($invoice);
    }

    public function test_admin_soft_deletes_an_unpaid_invoice(): void
    {
        $invoice = Invoice::create(['job_order_id' => $this->call->id, 'invoice_number' => '0001/AST.INV/I/2026', 'status' => 'sent']);

        $this->deleteJson("/api/v1/invoices/{$invoice->id}")->assertNoContent();

        $this->assertSoftDeleted($invoice);
    }
}
