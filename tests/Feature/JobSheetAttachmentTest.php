<?php

namespace Tests\Feature;

use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\JobOrderItemAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsJobSheet;
use Tests\TestCase;

/** The receipts behind an item's cost: upload, list, the signed link, delete, and what happens to the files. */
final class JobSheetAttachmentTest extends TestCase
{
    use BuildsJobSheet;
    use RefreshDatabase;

    private User $user;

    private JobOrder $jobOrder;

    private JobOrderItem $row;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.attachments' => 'local']);
        Storage::fake('local');
        $this->user = $this->actAs('Admin');
        $this->jobOrder = $this->jobOrderFor(null);
        $this->row = $this->itemRow($this->jobOrder);
    }

    private function upload(?JobOrderItem $row = null, string $name = 'receipt.pdf'): string
    {
        return $this->postJson('/api/v1/job-order-items/'.($row ?? $this->row)->id.'/attachments', [
            'file' => UploadedFile::fake()->create($name, 10, 'application/pdf'),
        ])->assertCreated()->json('data.id');
    }

    public function test_an_upload_is_stored_on_the_attachment_disk_and_answers_with_the_list_shape(): void
    {
        $response = $this->postJson("/api/v1/job-order-items/{$this->row->id}/attachments", [
            'file' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        $this->assertSame(['id', 'file_name', 'size', 'created_at'], array_keys($response->json('data')));
        $this->assertSame('receipt.pdf', $response->json('data.file_name'));

        $attachment = JobOrderItemAttachment::findOrFail($response->json('data.id'));
        $this->assertSame($this->row->id, $attachment->job_order_item_id);
        $this->assertSame($this->user->id, $attachment->uploaded_by);
        $this->assertSame('application/pdf', $attachment->mime_type);
        $this->assertStringStartsWith('attachments/', $attachment->file_path);
        Storage::disk('local')->assertExists($attachment->file_path);
    }

    public function test_an_upload_must_be_an_allowed_file_of_at_most_20_mb(): void
    {
        $url = "/api/v1/job-order-items/{$this->row->id}/attachments";

        $this->postJson($url, ['file' => UploadedFile::fake()->create('malware.exe', 10, 'application/x-msdownload')])
            ->assertUnprocessable()->assertJsonValidationErrors(['file']);
        $this->postJson($url, ['file' => UploadedFile::fake()->create('huge.pdf', 20481, 'application/pdf')])
            ->assertUnprocessable()->assertJsonValidationErrors(['file']);
        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors(['file']);
        $this->postJson($url, ['file' => 'not a file'])->assertUnprocessable()->assertJsonValidationErrors(['file']);
        $this->postJson($url, ['file' => UploadedFile::fake()->create('ok.xlsx', 20480, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')])->assertCreated();

        $this->assertSame(1, JobOrderItemAttachment::count());
        $this->assertCount(1, Storage::disk('local')->allFiles('attachments'));
    }

    public function test_the_list_carries_the_files_of_each_item(): void
    {
        $id = $this->upload();
        $this->upload($this->itemRow($this->jobOrder, ['description' => 'Other']), 'other.pdf');

        $rows = collect($this->getJson("/api/v1/job-orders/{$this->jobOrder->id}/items")->assertOk()->json('data'))->keyBy('description');

        $this->assertSame([$id], array_column($rows['Row item']['attachments'], 'id'));
        $this->assertSame('other.pdf', $rows['Other']['attachments'][0]['file_name']);
    }

    public function test_the_download_link_is_a_relative_signed_five_minute_url_to_the_file_route(): void
    {
        $id = $this->upload();

        $url = $this->getJson("/api/v1/job-order-item-attachments/{$id}/download")->assertOk()->json('url');

        $this->assertStringStartsWith("/api/v1/job-order-item-attachments/{$id}/file?", $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('expires=', $url);
        $this->assertStringNotContainsString('http', $url);

        // The link is the credential: with nobody signed in it still opens.
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertOk();
    }

    public function test_a_link_that_is_tampered_or_expired_is_refused(): void
    {
        $id = $this->upload();
        $url = $this->getJson("/api/v1/job-order-item-attachments/{$id}/download")->json('url');

        $this->get(preg_replace('/signature=\w+/', 'signature=forged', $url))->assertForbidden();
        $this->get("/api/v1/job-order-item-attachments/{$id}/file")->assertForbidden();

        $this->travel(6)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_the_link_opens_the_right_file(): void
    {
        $first = $this->upload(null, 'first.pdf');
        $this->upload(null, 'second.pdf');
        $url = $this->getJson("/api/v1/job-order-item-attachments/{$first}/download")->json('url');

        $response = $this->get($url)->assertOk();

        $this->assertStringContainsString('first.pdf', $response->headers->get('content-disposition'));
    }

    public function test_upload_download_and_delete_each_leave_a_trail(): void
    {
        $id = $this->upload();
        $this->getJson("/api/v1/job-order-item-attachments/{$id}/download")->assertOk();
        $this->deleteJson("/api/v1/job-order-item-attachments/{$id}")->assertNoContent();

        $uploaded = Activity::where('event', 'attachment.uploaded')->sole();
        $downloaded = Activity::where('event', 'attachment.downloaded')->sole();
        $deleted = Activity::where('event', 'attachment.deleted')->sole();

        $this->assertSame(['data', 'export', 'data'], [$uploaded->log_name, $downloaded->log_name, $deleted->log_name]);
        foreach ([$uploaded, $downloaded, $deleted] as $row) {
            $this->assertSame($this->user->id, $row->causer_id);
            $this->assertSame($id, $row->subject_id);
            $this->assertSame('receipt.pdf', $row->properties['file_name']);
            $this->assertSame($this->row->id, $row->properties['job_order_item_id']);
            $this->assertArrayNotHasKey('file_path', $row->properties->toArray());
            $this->assertNotNull($row->ip_address);
        }
    }

    public function test_deleting_an_attachment_removes_its_row_and_its_file(): void
    {
        $id = $this->upload();
        $path = JobOrderItemAttachment::findOrFail($id)->file_path;

        $this->deleteJson("/api/v1/job-order-item-attachments/{$id}")->assertNoContent();

        $this->assertDatabaseMissing('job_order_item_attachments', ['id' => $id]);
        Storage::disk('local')->assertMissing($path);
        $this->deleteJson("/api/v1/job-order-item-attachments/{$id}")->assertNotFound();
    }

    public function test_a_file_that_another_record_still_points_at_stays(): void
    {
        $id = $this->upload();
        $path = JobOrderItemAttachment::findOrFail($id)->file_path;
        $copy = JobOrderItemAttachment::create(['job_order_item_id' => $this->itemRow($this->jobOrder)->id, 'file_path' => $path, 'file_name' => 'receipt.pdf']);

        $this->deleteJson("/api/v1/job-order-item-attachments/{$id}")->assertNoContent();
        Storage::disk('local')->assertExists($path);

        $this->deleteJson("/api/v1/job-order-item-attachments/{$copy->id}")->assertNoContent();
        Storage::disk('local')->assertMissing($path);
    }

    public function test_deleting_an_item_removes_its_attachments_rows_and_files(): void
    {
        $one = $this->upload(null, 'one.pdf');
        $two = $this->upload(null, 'two.pdf');
        $paths = JobOrderItemAttachment::whereIn('id', [$one, $two])->pluck('file_path')->all();
        $keep = $this->itemRow($this->jobOrder, ['description' => 'Keep']);
        $keepId = $this->upload($keep, 'keep.pdf');
        $keepPath = JobOrderItemAttachment::findOrFail($keepId)->file_path;

        $this->deleteJson("/api/v1/job-order-items/{$this->row->id}")->assertNoContent();

        $this->assertSame(0, JobOrderItemAttachment::where('job_order_item_id', $this->row->id)->count());
        foreach ($paths as $path) {
            Storage::disk('local')->assertMissing($path);
        }
        Storage::disk('local')->assertExists($keepPath);
        $this->assertModelExists(JobOrderItemAttachment::findOrFail($keepId));
        // Each file that left the system is on the trail.
        $this->assertSame(2, Activity::where('event', 'attachment.deleted')->count());
    }

    public function test_a_failed_item_delete_leaves_the_rows_and_the_files(): void
    {
        $id = $this->upload();
        $path = JobOrderItemAttachment::findOrFail($id)->file_path;
        Event::listen('eloquent.deleting: '.JobOrderItem::class, fn () => throw new RuntimeException('the delete failed'));
        $this->withoutExceptionHandling();

        try {
            $this->deleteJson("/api/v1/job-order-items/{$this->row->id}");
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $e) {
            $this->assertSame('the delete failed', $e->getMessage());
        } finally {
            Event::forget('eloquent.deleting: '.JobOrderItem::class);
        }

        $this->assertModelExists($this->row);
        $this->assertDatabaseHas('job_order_item_attachments', ['id' => $id]);
        Storage::disk('local')->assertExists($path);
        $this->assertSame(0, Activity::where('event', 'attachment.deleted')->count(), 'the trail rolled back with the delete');
    }

    public function test_a_failed_row_insert_leaves_no_orphan_file(): void
    {
        Event::listen('eloquent.creating: '.JobOrderItemAttachment::class, fn () => throw new RuntimeException('the insert failed'));
        $this->withoutExceptionHandling();

        try {
            $this->postJson("/api/v1/job-order-items/{$this->row->id}/attachments", ['file' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf')]);
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException) {
        } finally {
            Event::forget('eloquent.creating: '.JobOrderItemAttachment::class);
        }

        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
    }

    public function test_a_deleted_attachment_row_does_not_take_the_item_with_it(): void
    {
        $id = $this->upload();

        $this->deleteJson("/api/v1/job-order-item-attachments/{$id}")->assertNoContent();

        $this->assertModelExists($this->row);
    }
}
