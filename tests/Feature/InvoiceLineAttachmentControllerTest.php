<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineAttachment;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InvoiceLineAttachmentControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // These tests exercise the Azure path; AttachmentStorage only picks Azure when
        // its credentials are configured.
        config([
            'filesystems.attachments' => 'azure',
            'filesystems.disks.azure.account_name' => 'teststorage',
            'filesystems.disks.azure.account_key' => base64_encode('test-key'),
            'filesystems.disks.azure.container' => 'agency-invoices',
        ]);
    }

    private function createInvoiceLine()
    {
        $vessel = AgencyVessel::create(['name' => 'Test Vessel']);
        $jobOrder = JobOrder::create(['vessel_name' => 'Test', 'status' => 'ongoing', 'agency_vessel_id' => $vessel->id]);
        $invoice = Invoice::create([
            'job_order_id' => $jobOrder->id,
            'invoice_number' => 'INV-1',
            'type' => 'proforma',
            'currency' => 'USD',
            'total' => 100,
        ]);

        return InvoiceLine::create([
            'invoice_id' => $invoice->id,
            'description' => 'Test',
            'amount' => 100,
        ]);
    }

    public function test_can_upload_attachment()
    {
        Storage::fake('azure');

        $user = User::factory()->create(['role' => 'Finance']);
        $invoiceLine = $this->createInvoiceLine();

        $file = UploadedFile::fake()->image('receipt.jpg');

        $response = $this->actingAs($user, 'api')->postJson(
            "/api/v1/invoice-lines/{$invoiceLine->id}/attachments",
            ['file' => $file]
        );

        $response->assertStatus(201);
        $this->assertDatabaseHas('invoice_line_attachments', [
            'invoice_line_id' => $invoiceLine->id,
            'file_name' => 'receipt.jpg',
        ]);

        $attachment = InvoiceLineAttachment::first();
        Storage::disk('azure')->assertExists($attachment->file_path);
    }

    public function test_cannot_upload_invalid_attachment_type()
    {
        Storage::fake('azure');

        $user = User::factory()->create(['role' => 'Finance']);
        $invoiceLine = $this->createInvoiceLine();

        // Create an invalid file type (e.g. .exe)
        $file = UploadedFile::fake()->create('malicious.exe', 100, 'application/x-msdownload');

        $response = $this->actingAs($user, 'api')->postJson(
            "/api/v1/invoice-lines/{$invoiceLine->id}/attachments",
            ['file' => $file]
        );

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['file']);
    }

    public function test_can_generate_download_url()
    {
        Storage::fake('azure');

        $user = User::factory()->create(['role' => 'Finance']);
        $invoiceLine = $this->createInvoiceLine();
        $attachment = InvoiceLineAttachment::create([
            'invoice_line_id' => $invoiceLine->id,
            'file_path' => 'attachments/fake_path.jpg',
            'file_name' => 'fake_path.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 1024,
        ]);

        $response = $this->actingAs($user, 'api')->getJson(
            "/api/v1/invoice-line-attachments/{$attachment->id}/download"
        );

        $response->assertStatus(200);
        $response->assertJsonStructure(['url']);
    }

    public function test_can_delete_attachment()
    {
        Storage::fake('azure');

        $user = User::factory()->create(['role' => 'Admin']);
        $invoiceLine = $this->createInvoiceLine();
        $attachment = InvoiceLineAttachment::create([
            'invoice_line_id' => $invoiceLine->id,
            'file_path' => 'attachments/fake_path.jpg',
            'file_name' => 'fake_path.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 1024,
        ]);

        Storage::disk('azure')->put($attachment->file_path, 'fake content');

        $response = $this->actingAs($user, 'api')->deleteJson(
            "/api/v1/invoice-line-attachments/{$attachment->id}"
        );

        $response->assertStatus(204);
        $this->assertDatabaseMissing('invoice_line_attachments', ['id' => $attachment->id]);
        Storage::disk('azure')->assertMissing($attachment->file_path);
    }
}
