<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Invoice;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Vessels and line categories are reference data that transactions point at: one in
 * use cannot be deleted, and a vessel rename follows into the job orders' name snapshot.
 */
class ReferenceDataTest extends TestCase
{
    use RefreshDatabase;

    private AgencyVessel $vessel;

    protected function setUp(): void
    {
        parent::setUp();

        Passport::actingAs(User::factory()->create(['role' => 'Admin']));
        $this->vessel = AgencyVessel::create(['name' => 'MV TAHA ASSAFA']);
    }

    private function callFor(AgencyVessel $vessel): JobOrder
    {
        return JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name, 'status' => 'departed']);
    }

    public function test_a_vessel_with_job_orders_cannot_be_deleted(): void
    {
        $this->callFor($this->vessel)->delete(); // even a deleted call still points at it

        $this->deleteJson("/api/v1/vessels/{$this->vessel->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'job orders'));

        $this->assertNotSoftDeleted($this->vessel);
    }

    public function test_an_unused_vessel_can_be_deleted(): void
    {
        $this->deleteJson("/api/v1/vessels/{$this->vessel->id}")->assertNoContent();

        $this->assertSoftDeleted($this->vessel);
    }

    public function test_renaming_a_vessel_updates_its_job_orders(): void
    {
        $call = $this->callFor($this->vessel);
        $gone = $this->callFor($this->vessel);
        $gone->delete();

        $this->putJson("/api/v1/vessels/{$this->vessel->id}", ['name' => 'MV TAHA ASSAFA II'])->assertOk();

        $this->assertSame('MV TAHA ASSAFA II', $call->fresh()->vessel_name);
        $this->assertSame('MV TAHA ASSAFA II', JobOrder::withTrashed()->find($gone->id)->vessel_name);
    }

    public function test_a_category_used_by_an_invoice_line_cannot_be_deleted(): void
    {
        $category = InvoiceLineCategory::create(['name' => 'Agency Fee']);
        $invoice = Invoice::create(['job_order_id' => $this->callFor($this->vessel)->id, 'invoice_number' => 'INV-1']);
        $line = $invoice->lines()->create(['description' => 'Agency fee', 'amount' => 100, 'category_id' => $category->id]);
        $line->delete(); // a soft-deleted line still uses it

        $this->deleteJson("/api/v1/invoice-line-categories/{$category->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'invoice lines'));

        $this->assertModelExists($category);
        $this->assertSame($category->id, $line->fresh()->category_id);
    }

    public function test_an_unused_category_is_deleted_permanently(): void
    {
        $category = InvoiceLineCategory::create(['name' => 'Visa']);

        $this->deleteJson("/api/v1/invoice-line-categories/{$category->id}")->assertNoContent();

        $this->assertModelMissing($category);
    }

    public function test_ops_can_add_a_vessel(): void
    {
        Passport::actingAs(User::factory()->create(['role' => 'Ops']));

        $this->postJson('/api/v1/vessels', ['name' => 'TB 1000-07'])->assertCreated();
    }
}
