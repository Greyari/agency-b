<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Invoice;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * "Who downloaded or exported what": file handling and data exports leave a trail with the person behind them.
 * (Sign-ins, record changes and user administration are covered by their own suites.)
 */
class AuditCoverageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.attachments' => 'local']);
        Storage::fake('local');
        $this->user = User::factory()->create(['role' => 'Finance']);
        Passport::actingAs($this->user);
    }

    private function item(): JobOrderItem
    {
        $vessel = AgencyVessel::create(['name' => 'Audit Vessel']);
        $call = JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name, 'status' => 'ongoing']);

        return JobOrderItem::create([
            'job_order_id' => $call->id, 'category_id' => InvoiceLineCategory::firstOrCreate(['name' => 'Audit category'])->id, 'description' => 'Fee',
            'source' => 'by_request', 'service_date' => '2026-03-10', 'qty' => 1, 'price_source' => 'manual',
        ]);
    }

    private function lastEvent(string $event): Activity
    {
        return Activity::where('event', $event)->latest('id')->firstOrFail();
    }

    public function test_uploading_downloading_and_deleting_an_attachment_are_all_recorded(): void
    {
        $item = $this->item();

        $id = $this->post('/api/v1/job-order-items/'.$item->id.'/attachments', ['file' => UploadedFile::fake()->create('receipt.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.id');
        $uploaded = $this->lastEvent('attachment.uploaded');
        $this->assertSame('data', $uploaded->log_name);
        $this->assertSame($this->user->id, $uploaded->causer_id);
        $this->assertSame('receipt.pdf', $uploaded->properties['file_name']);
        $this->assertSame($id, $uploaded->subject_id);

        $this->getJson('/api/v1/job-order-item-attachments/'.$id.'/download')->assertOk();
        $downloaded = $this->lastEvent('attachment.downloaded');
        $this->assertSame('export', $downloaded->log_name);
        $this->assertSame($this->user->id, $downloaded->causer_id);
        $this->assertSame('receipt.pdf', $downloaded->properties['file_name']);

        $this->deleteJson('/api/v1/job-order-item-attachments/'.$id)->assertNoContent();
        $deleted = $this->lastEvent('attachment.deleted');
        $this->assertSame('receipt.pdf', $deleted->properties['file_name']);
        $this->assertNotNull($deleted->ip_address);
    }

    public function test_a_refused_upload_leaves_no_trail(): void
    {
        $item = $this->item();

        $this->post('/api/v1/job-order-items/'.$item->id.'/attachments', ['file' => UploadedFile::fake()->create('script.exe', 20, 'application/x-msdownload')], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        $this->assertSame(0, Activity::where('event', 'attachment.uploaded')->count());
    }

    public function test_exporting_invoices_is_recorded_with_the_format(): void
    {
        $item = $this->item();
        Invoice::create(['job_order_id' => $item->job_order_id, 'type' => 'additional', 'status' => 'draft', 'currency' => 'USD']);

        $this->get('/api/v1/invoices/export?format=xlsx')->assertOk();
        $this->get('/api/v1/invoices/export?format=pdf')->assertOk();

        $rows = Activity::where('event', 'invoices.exported')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['xlsx', 'pdf'], $rows->map(fn ($row) => $row->properties['format'])->all());
        $this->assertSame(1, $rows[0]->properties['rows']);
        $this->assertSame('export', $rows[0]->log_name);
        $this->assertSame($this->user->id, $rows[0]->causer_id);
    }
}
