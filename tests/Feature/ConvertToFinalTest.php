<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Invoice;
use App\Models\InvoiceLineAttachment;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Converting a proforma must carry over everything Finance entered on its lines:
 * cost and category feed the profit report, and the attachments are the receipts.
 */
class ConvertToFinalTest extends TestCase
{
    use RefreshDatabase;

    private Invoice $proforma;

    private InvoiceLineCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('azure');
        config([
            'filesystems.attachments' => 'azure',
            'filesystems.disks.azure.account_name' => 'teststorage',
            'filesystems.disks.azure.account_key' => base64_encode('test-key'),
            'filesystems.disks.azure.container' => 'agency-invoices',
        ]);
        Passport::actingAs(User::factory()->create(['role' => 'Admin']));

        $vessel = AgencyVessel::create(['name' => 'MACDOW 5']);
        $call = JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'MACDOW 5', 'status' => 'ongoing']);
        $this->category = InvoiceLineCategory::create(['name' => 'Hospitalization']);

        $this->proforma = Invoice::create([
            'job_order_id' => $call->id, 'invoice_number' => '0376/AST.INV/V/2026', 'type' => 'proforma', 'currency' => 'IDR',
        ]);
        $line = $this->proforma->lines()->create([
            'description' => 'Hospitalization cost', 'category_id' => $this->category->id,
            'cost' => 800000, 'amount' => 874019, 'sort_order' => 0,
        ]);
        $line->attachments()->create([
            'file_path' => 'attachments/receipt.pdf', 'file_name' => 'receipt.pdf', 'mime_type' => 'application/pdf', 'size' => 12,
        ]);
        Storage::disk('azure')->put('attachments/receipt.pdf', 'receipt');
    }

    private function convert(): Invoice
    {
        $id = $this->postJson("/api/v1/invoices/{$this->proforma->id}/convert-to-final")
            ->assertCreated()
            ->json('data.id');

        return Invoice::with('lines.attachments')->findOrFail($id);
    }

    public function test_the_final_keeps_cost_and_category_of_every_line(): void
    {
        $line = $this->convert()->lines->sole();

        $this->assertSame('800000.00', $line->cost);
        $this->assertSame($this->category->id, $line->category_id);
        $this->assertSame('874019.00', $line->amount);
    }

    public function test_the_final_gets_its_own_attachment_records_for_the_same_file(): void
    {
        $finalAttachment = $this->convert()->lines->sole()->attachments->sole();
        $proformaAttachment = InvoiceLineAttachment::where('id', '!=', $finalAttachment->id)->sole();

        $this->assertSame('attachments/receipt.pdf', $finalAttachment->file_path);
        $this->assertSame('receipt.pdf', $finalAttachment->file_name);
        $this->assertNotSame($proformaAttachment->invoice_line_id, $finalAttachment->invoice_line_id);
    }

    public function test_deleting_the_finals_attachment_keeps_the_proformas_file(): void
    {
        $finalAttachment = $this->convert()->lines->sole()->attachments->sole();

        $this->deleteJson("/api/v1/invoice-line-attachments/{$finalAttachment->id}")->assertNoContent();

        Storage::disk('azure')->assertExists('attachments/receipt.pdf');
        $this->assertSame(1, InvoiceLineAttachment::count());
    }

    public function test_deleting_the_last_reference_removes_the_file(): void
    {
        $finalAttachment = $this->convert()->lines->sole()->attachments->sole();
        $proformaAttachment = InvoiceLineAttachment::whereKeyNot($finalAttachment->id)->sole();

        $this->deleteJson("/api/v1/invoice-line-attachments/{$finalAttachment->id}")->assertNoContent();
        $this->deleteJson("/api/v1/invoice-line-attachments/{$proformaAttachment->id}")->assertNoContent();

        Storage::disk('azure')->assertMissing('attachments/receipt.pdf');
    }
}
