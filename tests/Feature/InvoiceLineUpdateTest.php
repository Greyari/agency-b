<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * PUT /invoice-lines/{id}: Finance edits one line or moves it to another invoice of
 * the same job order (the "split" dialog).
 */
class InvoiceLineUpdateTest extends TestCase
{
    use RefreshDatabase;

    private JobOrder $call;

    private Invoice $invoice;

    private InvoiceLine $line;

    protected function setUp(): void
    {
        parent::setUp();

        Passport::actingAs(User::factory()->create(['role' => 'Finance']));

        $this->call = $this->makeCall('TB 1000-07');
        $this->invoice = $this->makeInvoice($this->call, 'INV-A');
        $this->line = $this->invoice->lines()->create([
            'description' => 'Agency fee', 'amount' => 100, 'cost' => 40, 'sort_order' => 0,
            'category_id' => InvoiceLineCategory::create(['name' => 'Agency Fee'])->id,
        ]);
        $this->invoice->recalculateTotal();
    }

    private function makeCall(string $vessel): JobOrder
    {
        $v = AgencyVessel::create(['name' => $vessel]);

        return JobOrder::create(['agency_vessel_id' => $v->id, 'vessel_name' => $vessel, 'status' => 'ongoing']);
    }

    private function makeInvoice(JobOrder $call, string $number, string $status = 'draft'): Invoice
    {
        return Invoice::create([
            'job_order_id' => $call->id, 'invoice_number' => $number, 'type' => 'proforma', 'status' => $status,
        ]);
    }

    public function test_updating_the_amount_recalculates_the_invoice_total(): void
    {
        $this->putJson("/api/v1/invoice-lines/{$this->line->id}", ['amount' => 250])
            ->assertOk()
            ->assertJsonPath('data.amount', '250.00');

        $this->assertSame('250.00', $this->invoice->fresh()->total);
    }

    public function test_the_category_can_be_cleared_with_null(): void
    {
        $this->putJson("/api/v1/invoice-lines/{$this->line->id}", ['category_id' => null])
            ->assertOk()
            ->assertJsonPath('data.category_id', null);

        $this->assertNull($this->line->fresh()->category_id);
    }

    public function test_a_partial_update_leaves_unsent_fields_alone(): void
    {
        $this->putJson("/api/v1/invoice-lines/{$this->line->id}", ['cost' => 55])->assertOk();

        $line = $this->line->fresh();
        $this->assertSame('55.00', $line->cost);
        $this->assertSame('100.00', $line->amount);
        $this->assertSame('Agency fee', $line->description);
        $this->assertNotNull($line->category_id);
    }

    public function test_moving_a_line_recalculates_both_totals(): void
    {
        $target = $this->makeInvoice($this->call, 'INV-B');

        $this->putJson("/api/v1/invoice-lines/{$this->line->id}", ['invoice_id' => $target->id])->assertOk();

        $this->assertSame('0.00', $this->invoice->fresh()->total);
        $this->assertSame('100.00', $target->fresh()->total);
    }

    public function test_a_line_on_a_paid_invoice_cannot_be_edited(): void
    {
        $this->invoice->update(['status' => 'paid']);

        $this->putJson("/api/v1/invoice-lines/{$this->line->id}", ['amount' => 1])->assertStatus(422);

        $this->assertSame('100.00', $this->line->fresh()->amount);
    }

    public function test_a_line_cannot_move_to_a_paid_invoice(): void
    {
        $paid = $this->makeInvoice($this->call, 'INV-PAID', 'paid');

        $this->putJson("/api/v1/invoice-lines/{$this->line->id}", ['invoice_id' => $paid->id])->assertStatus(422);

        $this->assertSame($this->invoice->id, $this->line->fresh()->invoice_id);
    }

    public function test_a_line_cannot_move_to_another_job_orders_invoice(): void
    {
        $foreign = $this->makeInvoice($this->makeCall('MACDOW 5'), 'INV-OTHER');

        $this->putJson("/api/v1/invoice-lines/{$this->line->id}", ['invoice_id' => $foreign->id])->assertStatus(422);

        $this->assertSame($this->invoice->id, $this->line->fresh()->invoice_id);
    }

    public function test_a_line_cannot_move_to_a_deleted_invoice(): void
    {
        $deleted = $this->makeInvoice($this->call, 'INV-GONE');
        $deleted->delete();

        $this->putJson("/api/v1/invoice-lines/{$this->line->id}", ['invoice_id' => $deleted->id])->assertStatus(422);

        $this->assertSame($this->invoice->id, $this->line->fresh()->invoice_id);
    }
}
