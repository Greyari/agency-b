<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * DELETE /job-orders/{id} (Admin): a call with no invoice goes; any invoice keeps it, even an empty draft (delete that first)
 * and a void version (that is history). Job sheet items have their own guard: JobSheetGuardsTest.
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

    private function invoice(string $status): Invoice
    {
        return Invoice::create(['job_order_id' => $this->call->id, 'type' => 'pre_departure', 'status' => $status, 'currency' => 'USD']);
    }

    public function test_a_call_without_any_invoice_is_deleted(): void
    {
        $this->deleteJson("/api/v1/job-orders/{$this->call->id}")->assertNoContent();

        $this->assertSoftDeleted($this->call);
    }

    /** @return array<string, array{0: string}> */
    public static function statuses(): array
    {
        return ['draft' => ['draft'], 'sent' => ['sent'], 'paid' => ['paid'], 'void' => ['void']];
    }

    #[DataProvider('statuses')]
    public function test_any_invoice_keeps_the_call(string $status): void
    {
        $invoice = $this->invoice($status);

        $this->deleteJson("/api/v1/job-orders/{$this->call->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This job order has invoices; it cannot be deleted.');

        $this->assertNotSoftDeleted($this->call);
        $this->assertModelExists($invoice);
    }

    public function test_the_call_goes_once_its_draft_is_deleted(): void
    {
        $draft = $this->invoice('draft');

        $this->deleteJson("/api/v1/invoices/{$draft->id}")->assertNoContent();
        $this->deleteJson("/api/v1/job-orders/{$this->call->id}")->assertNoContent();

        $this->assertSoftDeleted($this->call);
    }

    public function test_only_admin_deletes_job_orders(): void
    {
        foreach (['Ops', 'Finance', 'PR'] as $role) {
            Passport::actingAs(User::factory()->create(['role' => $role]));

            $this->deleteJson("/api/v1/job-orders/{$this->call->id}")->assertForbidden();
        }

        $this->assertNotSoftDeleted($this->call);
    }

    public function test_only_admin_deletes_a_draft(): void
    {
        $draft = $this->invoice('draft');

        foreach (['Ops', 'Finance', 'PR'] as $role) {
            Passport::actingAs(User::factory()->create(['role' => $role]));

            $this->deleteJson("/api/v1/invoices/{$draft->id}")->assertForbidden();
        }

        $this->assertModelExists($draft);

        Passport::actingAs(User::factory()->create(['role' => 'Admin']));
        $this->deleteJson("/api/v1/invoices/{$draft->id}")->assertNoContent();
        $this->assertModelMissing($draft);
    }
}
