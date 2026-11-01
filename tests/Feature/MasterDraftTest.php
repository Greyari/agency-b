<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Every job order is born with an empty draft proforma (the "master draft") that PR
 * requests land on. These tests pin how that draft behaves once Finance starts working
 * on it: renamed, emptied, or already sent.
 */
class MasterDraftTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Passport::actingAs(User::factory()->create(['role' => 'Admin']));
    }

    private function createJobOrder(string $status = 'ongoing'): JobOrder
    {
        $id = $this->postJson('/api/v1/job-orders', ['vesselName' => 'TB 1000-07', 'status' => $status])
            ->assertCreated()
            ->json('data.id');

        return JobOrder::findOrFail($id);
    }

    private function masterDraft(JobOrder $call): Invoice
    {
        return $call->invoices()->where('status', 'draft')->sole();
    }

    public function test_an_empty_draft_header_can_be_saved_without_lines(): void
    {
        $call = $this->createJobOrder();
        $draft = $this->masterDraft($call);

        $this->putJson("/api/v1/invoices/{$draft->id}", [
            'jobOrderId' => $call->id,
            'invoiceNumber' => '0376/AST.INV/V/2026',
            'lines' => [],
        ])->assertOk()->assertJsonPath('data.invoice_number', '0376/AST.INV/V/2026');
    }

    public function test_an_invoice_can_be_created_without_lines(): void
    {
        $call = $this->createJobOrder();

        $this->postJson('/api/v1/invoices', [
            'jobOrderId' => $call->id,
            'invoiceNumber' => '0377/AST.INV/V/2026',
            'lines' => [],
        ])->assertCreated()->assertJsonPath('data.total', '0.00');
    }

    public function test_an_invoice_without_lines_cannot_be_marked_sent(): void
    {
        $draft = $this->masterDraft($this->createJobOrder());

        $this->postJson("/api/v1/invoices/{$draft->id}/status", ['status' => 'sent'])
            ->assertStatus(422);

        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_a_pr_request_lands_on_the_draft_after_its_number_changed(): void
    {
        $call = $this->createJobOrder();
        $draft = $this->masterDraft($call);
        $draft->update(['invoice_number' => '0376/AST.INV/V/2026']);

        $this->postJson("/api/v1/job-orders/{$call->id}/requests", ['description' => 'Apply PKKA', 'category_id' => null])
            ->assertCreated()
            ->assertJsonPath('data.invoice_id', $draft->id);
    }

    public function test_a_pr_request_goes_to_the_oldest_draft_proforma(): void
    {
        $call = $this->createJobOrder();
        $oldest = $this->masterDraft($call);
        $oldest->update(['invoice_number' => '0376/AST.INV/V/2026']);

        $this->travel(1)->minutes();
        Invoice::create([
            'job_order_id' => $call->id, 'invoice_number' => 'DRAFT-second', 'type' => 'proforma', 'status' => 'draft',
        ]);
        Invoice::create([
            'job_order_id' => $call->id, 'invoice_number' => 'DRAFT-final', 'type' => 'final', 'status' => 'draft',
        ]);

        $this->postJson("/api/v1/job-orders/{$call->id}/requests", ['description' => 'Visa'])
            ->assertCreated()
            ->assertJsonPath('data.invoice_id', $oldest->id);
    }

    public function test_a_pr_request_opens_a_new_draft_when_every_invoice_is_sent_or_paid(): void
    {
        $call = $this->createJobOrder();
        $this->masterDraft($call)->update(['invoice_number' => '0376/AST.INV/V/2026', 'status' => 'sent']);

        $lineInvoiceId = $this->postJson("/api/v1/job-orders/{$call->id}/requests", ['description' => 'Hotel'])
            ->assertCreated()
            ->json('data.invoice_id');

        $newDraft = Invoice::findOrFail($lineInvoiceId);
        $this->assertSame('draft', $newDraft->status);
        $this->assertSame('proforma', $newDraft->type);
        $this->assertSame($call->id, $newDraft->job_order_id);
        $this->assertSame(2, $call->invoices()->count());
    }

    public function test_a_pr_request_without_a_category_is_accepted(): void
    {
        $call = $this->createJobOrder();

        $this->postJson("/api/v1/job-orders/{$call->id}/requests", ['description' => 'Immigration'])
            ->assertCreated()
            ->assertJsonPath('data.category_id', null);
    }

    public function test_a_pr_request_keeps_its_category(): void
    {
        $call = $this->createJobOrder();
        $category = InvoiceLineCategory::create(['name' => 'Visa']);

        $this->postJson("/api/v1/job-orders/{$call->id}/requests", ['description' => 'Visa crew', 'category_id' => $category->id])
            ->assertCreated()
            ->assertJsonPath('data.category_id', $category->id);
    }

    public function test_the_dashboard_ignores_empty_drafts(): void
    {
        $call = $this->createJobOrder('departed');

        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('uninvoiced', 1)
            ->assertJsonPath('draftInvoices', 0);

        $this->postJson("/api/v1/job-orders/{$call->id}/requests", ['description' => 'Agency fee'])->assertCreated();

        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('uninvoiced', 0)
            ->assertJsonPath('draftInvoices', 1);
    }

    public function test_the_board_reports_how_many_lines_each_invoice_has(): void
    {
        $this->createJobOrder();

        $this->getJson('/api/v1/job-orders?status=ongoing')
            ->assertOk()
            ->assertJsonPath('data.0.invoices.0.lines_count', 0);
    }
}
