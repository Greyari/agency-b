<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class InvoiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private JobOrder $jobOrder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['role' => 'Admin']);
        Passport::actingAs($this->user);

        $vessel = AgencyVessel::create(['name' => 'MV OCEAN STAR', 'is_active' => true]);
        $this->jobOrder = JobOrder::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => 'MV OCEAN STAR',
            'status' => 'ongoing',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'jobOrderId' => $this->jobOrder->id,
            'invoiceNumber' => '0376/AST.INV/V/2026',
            'type' => 'proforma',
            'currency' => 'USD',
            'lines' => [
                ['description' => 'Agency fee', 'amount' => 100.50],
                ['description' => 'Port dues (253 GRT x tariff)', 'amount' => 249.50],
            ],
        ], $overrides);
    }

    public function test_creating_an_invoice_totals_its_lines(): void
    {
        $this->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.total', '350.00')
            ->assertJsonCount(2, 'data.lines');
    }

    public function test_duplicate_invoice_number_within_a_type_is_rejected(): void
    {
        $this->postJson('/api/v1/invoices', $this->payload())->assertCreated();

        $this->postJson('/api/v1/invoices', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('invoice_number');
    }

    public function test_a_proforma_and_its_final_may_share_one_number(): void
    {
        $this->postJson('/api/v1/invoices', $this->payload())->assertCreated();

        $this->postJson('/api/v1/invoices', $this->payload(['type' => 'final']))
            ->assertCreated();
    }

    public function test_update_replaces_the_lines_and_recalculates_the_total(): void
    {
        $id = $this->postJson('/api/v1/invoices', $this->payload())->json('data.id');

        $this->putJson("/api/v1/invoices/{$id}", $this->payload([
            'lines' => [['description' => 'Lump sum', 'amount' => 500]],
        ]))
            ->assertOk()
            ->assertJsonPath('data.total', '500.00')
            ->assertJsonCount(1, 'data.lines');

        $this->assertEquals(1, InvoiceLine::count());
    }

    public function test_paid_invoices_are_locked_against_edits(): void
    {
        $id = $this->postJson('/api/v1/invoices', $this->payload())->json('data.id');

        $this->postJson("/api/v1/invoices/{$id}/status", ['status' => 'paid'])->assertOk();

        $this->putJson("/api/v1/invoices/{$id}", $this->payload())->assertStatus(422);
    }

    public function test_status_changes_record_the_operator(): void
    {
        $id = $this->postJson('/api/v1/invoices', $this->payload())->json('data.id');

        $this->postJson("/api/v1/invoices/{$id}/status", ['status' => 'sent'])->assertOk();

        $this->assertDatabaseHas('invoices', [
            'id' => $id,
            'status' => 'sent',
            'updated_by' => $this->user->name,
        ]);
    }

    public function test_a_header_only_update_preserves_type_and_currency(): void
    {
        $id = $this->postJson('/api/v1/invoices', $this->payload(['type' => 'final', 'currency' => 'SGD']))
            ->json('data.id');

        // Minimal PUT omitting type/currency used to reset them to proforma/USD.
        $this->putJson("/api/v1/invoices/{$id}", [
            'jobOrderId' => $this->jobOrder->id,
            'invoiceNumber' => '0376/AST.INV/V/2026',
            'lines' => [['description' => 'Lump sum', 'amount' => 10]],
        ])->assertOk();

        $this->assertDatabaseHas('invoices', ['id' => $id, 'type' => 'final', 'currency' => 'SGD']);
    }

    public function test_marking_sent_then_paid_stamps_lifecycle_timestamps(): void
    {
        $id = $this->postJson('/api/v1/invoices', $this->payload())->json('data.id');

        $this->postJson("/api/v1/invoices/{$id}/status", ['status' => 'sent'])->assertOk();
        $this->postJson("/api/v1/invoices/{$id}/status", ['status' => 'paid'])->assertOk();

        $invoice = Invoice::find($id);
        $this->assertNotNull($invoice->sent_at);
        $this->assertNotNull($invoice->paid_at);

        // Unlocking clears paid_at so the revenue report stays truthful.
        $this->postJson("/api/v1/invoices/{$id}/status", ['status' => 'sent'])->assertOk();
        $this->assertNull($invoice->fresh()->paid_at);
    }

    public function test_converting_a_proforma_clones_it_as_a_draft_final(): void
    {
        $id = $this->postJson('/api/v1/invoices', $this->payload())->json('data.id');

        $this->postJson("/api/v1/invoices/{$id}/convert-to-final")
            ->assertCreated()
            ->assertJsonPath('data.type', 'final')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.invoice_number', '0376/AST.INV/V/2026')
            ->assertJsonPath('data.total', '350.00')
            ->assertJsonCount(2, 'data.lines');
    }

    public function test_paid_invoices_cannot_be_deleted(): void
    {
        $id = $this->postJson('/api/v1/invoices', $this->payload())->json('data.id');
        $this->postJson("/api/v1/invoices/{$id}/status", ['status' => 'paid'])->assertOk();

        $this->deleteJson("/api/v1/invoices/{$id}")->assertStatus(422);
        $this->assertDatabaseHas('invoices', ['id' => $id, 'deleted_at' => null]);
    }

    public function test_the_list_filters_invoices_by_job_order_id(): void
    {
        $vessel = AgencyVessel::create(['name' => 'MV OTHER STAR', 'is_active' => true]);
        $other = JobOrder::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => 'MV OTHER STAR',
            'status' => 'ongoing',
        ]);

        $idA = $this->postJson('/api/v1/invoices', $this->payload())->assertCreated()->json('data.id');
        $idB = $this->postJson('/api/v1/invoices', $this->payload([
            'jobOrderId' => $other->id,
            'invoiceNumber' => '0377/AST.INV/V/2026',
        ]))->assertCreated()->json('data.id');

        $response = $this->getJson('/api/v1/invoices?jobOrderId='.$this->jobOrder->id)->assertOk();

        $this->assertSame([$idA], collect($response->json('data'))->pluck('id')->all());
        $this->assertNotContains($idB, collect($response->json('data'))->pluck('id')->all());
    }

    public function test_next_number_suggests_the_following_sequence(): void
    {
        $this->postJson('/api/v1/invoices', $this->payload(['invoiceNumber' => '0041/AST.INV/V/2026']))->assertCreated();

        $this->getJson('/api/v1/invoices/next-number?year=2026')
            ->assertOk()
            ->assertJsonPath('data.sequence', 42);
    }
}
