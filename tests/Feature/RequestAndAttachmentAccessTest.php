<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Who may raise PR requests and touch line attachments, and the paid lock on
 * attachments: a paid invoice is a closed record, its receipts included.
 */
class RequestAndAttachmentAccessTest extends TestCase
{
    use RefreshDatabase;

    private JobOrder $call;

    private Invoice $invoice;

    private InvoiceLine $line;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('azure');
        config([
            'filesystems.disks.azure.account_name' => 'teststorage',
            'filesystems.disks.azure.account_key' => base64_encode('test-key'),
            'filesystems.disks.azure.container' => 'agency-invoices',
        ]);

        $vessel = AgencyVessel::create(['name' => 'YEW CHOON 7']);
        $this->call = JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'YEW CHOON 7', 'status' => 'ongoing']);
        $this->invoice = $this->call->openDraft(null);
        $this->line = $this->invoice->lines()->create(['description' => 'Agency fee', 'amount' => 1000]);
    }

    private function loginAs(string $role): void
    {
        Passport::actingAs(User::factory()->create(['role' => $role]));
    }

    private function upload(): TestResponse
    {
        return $this->postJson("/api/v1/invoice-lines/{$this->line->id}/attachments", [
            'file' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'),
        ]);
    }

    public function test_finance_cannot_raise_a_pr_request(): void
    {
        $this->loginAs('Finance');

        $this->postJson("/api/v1/job-orders/{$this->call->id}/requests", ['description' => 'Visa'])->assertForbidden();
    }

    public function test_pr_and_ops_can_raise_a_pr_request(): void
    {
        foreach (['PR', 'Ops', 'Admin'] as $role) {
            $this->loginAs($role);

            $this->postJson("/api/v1/job-orders/{$this->call->id}/requests", ['description' => "Visa ({$role})"])->assertCreated();
        }
    }

    public function test_every_team_role_can_upload_an_attachment(): void
    {
        foreach (['Admin', 'Ops', 'Finance', 'PR'] as $role) {
            $this->loginAs($role);

            $this->upload()->assertCreated();
        }
    }

    public function test_a_role_outside_the_teams_cannot_touch_attachments(): void
    {
        $this->loginAs('Auditor');
        $attachment = $this->line->attachments()->create(['file_path' => 'attachments/a.pdf', 'file_name' => 'a.pdf']);

        $this->upload()->assertForbidden();
        $this->deleteJson("/api/v1/invoice-line-attachments/{$attachment->id}")->assertForbidden();
    }

    public function test_no_attachment_can_be_added_to_a_paid_invoice(): void
    {
        $this->loginAs('Finance');
        $this->invoice->update(['status' => 'paid']);

        $this->upload()->assertStatus(422);

        $this->assertSame(0, $this->line->attachments()->count());
    }

    public function test_no_attachment_can_be_deleted_from_a_paid_invoice(): void
    {
        $this->loginAs('Finance');
        $attachment = $this->line->attachments()->create(['file_path' => 'attachments/a.pdf', 'file_name' => 'a.pdf']);
        Storage::disk('azure')->put('attachments/a.pdf', 'pdf');
        $this->invoice->update(['status' => 'paid']);

        $this->deleteJson("/api/v1/invoice-line-attachments/{$attachment->id}")->assertStatus(422);

        $this->assertModelExists($attachment);
        Storage::disk('azure')->assertExists('attachments/a.pdf');
    }
}
