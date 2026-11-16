<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\JobOrderItemAttachment;
use App\Models\User;
use App\Support\AttachmentStorage;
use AzureOss\Storage\BlobLaravel\AzureStorageBlobAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Where attachments are stored: the disk named by ATTACHMENT_DISK, Azure Blob in
 * production. Without Azure credentials the private local disk takes over. On either
 * disk files are served by the API through a short-lived relative signed URL.
 */
class AttachmentStorageTest extends TestCase
{
    use RefreshDatabase;

    private JobOrderItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('azure');
        Storage::fake('local');
        Passport::actingAs(User::factory()->create(['role' => 'Finance']));

        $vessel = AgencyVessel::create(['name' => 'MACDOW 5']);
        $call = JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => 'MACDOW 5', 'status' => 'ongoing']);
        $this->item = JobOrderItem::create([
            'job_order_id' => $call->id, 'category_id' => InvoiceLineCategory::firstOrCreate(['name' => 'Storage category'])->id, 'description' => 'Towing',
            'source' => 'by_request', 'service_date' => '2026-03-10', 'qty' => 1, 'price_source' => 'manual',
        ]);
    }

    private function configureAzure(): void
    {
        config([
            'filesystems.disks.azure.account_name' => 'teststorage',
            'filesystems.disks.azure.account_key' => base64_encode('test-key'),
            'filesystems.disks.azure.container' => 'agency-invoices',
        ]);
    }

    /**
     * config/filesystems.php evaluated against the given environment, as config:cache
     * does at container start.
     *
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private function azureDiskFor(array $env): array
    {
        foreach ($env as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        try {
            return (require config_path('filesystems.php'))['disks']['azure'];
        } finally {
            foreach (array_keys($env) as $key) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            }
        }
    }

    public function test_the_azure_disk_authenticates_with_the_account_key(): void
    {
        $disk = $this->azureDiskFor([
            'AZURE_STORAGE_NAME' => 'sabtapps', 'AZURE_STORAGE_KEY' => 'a2V5', 'AZURE_STORAGE_CONTAINER' => 'agency-invoices',
        ]);

        $this->assertSame('azure-storage-blob', $disk['driver']);
        $this->assertSame('shared_key', $disk['credential']);
        $this->assertSame(['sabtapps', 'a2V5', 'agency-invoices'], [$disk['account_name'], $disk['account_key'], $disk['container']]);
        $this->assertArrayNotHasKey('connection_string', $disk);
    }

    public function test_the_azure_disk_prefers_a_connection_string_and_sends_nothing_else(): void
    {
        // The driver refuses a connection string combined with an account name or key.
        $disk = $this->azureDiskFor([
            'AZURE_STORAGE_CONNECTION_STRING' => 'DefaultEndpointsProtocol=https;AccountName=sabtapps;AccountKey=a2V5',
            'AZURE_STORAGE_NAME' => 'sabtapps', 'AZURE_STORAGE_KEY' => 'a2V5',
        ]);

        $this->assertSame('azure-storage-blob', $disk['driver']);
        $this->assertArrayHasKey('connection_string', $disk);
        $this->assertArrayNotHasKey('account_name', $disk);
        $this->assertArrayNotHasKey('account_key', $disk);
        $this->assertArrayNotHasKey('credential', $disk);
    }

    public function test_a_configured_azure_disk_is_built_by_the_azure_oss_driver(): void
    {
        config([
            'filesystems.attachments' => 'azure',
            'filesystems.disks.azure' => [
                'driver' => 'azure-storage-blob', 'container' => 'agency-invoices',
                'credential' => 'shared_key', 'account_name' => 'teststorage', 'account_key' => base64_encode('test-key'),
            ],
        ]);
        Storage::forgetDisk('azure'); // drop the fake from setUp

        $this->assertInstanceOf(AzureStorageBlobAdapter::class, AttachmentStorage::disk());
    }

    private function upload(): JobOrderItemAttachment
    {
        $id = $this->postJson("/api/v1/job-order-items/{$this->item->id}/attachments", [
            'file' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'),
        ])->assertCreated()->json('data.id');

        return JobOrderItemAttachment::findOrFail($id);
    }

    public function test_attachments_go_to_azure_when_it_is_selected_and_configured(): void
    {
        config(['filesystems.attachments' => 'azure']);
        $this->configureAzure();

        $attachment = $this->upload();

        Storage::disk('azure')->assertExists($attachment->file_path);
        Storage::disk('local')->assertMissing($attachment->file_path);
    }

    public function test_an_azure_attachment_streams_through_the_api_not_a_sas_link(): void
    {
        // The storage account firewall refuses browsers, so the API serves the bytes.
        config(['filesystems.attachments' => 'azure']);
        $this->configureAzure();
        $attachment = $this->upload();

        $url = $this->getJson("/api/v1/job-order-item-attachments/{$attachment->id}/download")->assertOk()->json('url');

        $this->assertStringStartsWith('/api/v1/job-order-item-attachments/', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringNotContainsString('blob.core.windows.net', $url);

        $this->get($url)->assertOk();
    }

    public function test_attachments_go_to_the_local_disk_when_it_is_selected(): void
    {
        config(['filesystems.attachments' => 'local']);
        $this->configureAzure();

        $attachment = $this->upload();

        Storage::disk('local')->assertExists($attachment->file_path);
        Storage::disk('azure')->assertMissing($attachment->file_path);
    }

    public function test_an_unconfigured_azure_falls_back_to_local_with_a_warning(): void
    {
        config(['filesystems.attachments' => 'azure', 'filesystems.disks.azure.account_key' => null]);
        Log::spy();

        $attachment = $this->upload();

        Storage::disk('local')->assertExists($attachment->file_path);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'ATTACHMENT_DISK'));
    }

    public function test_a_connection_string_alone_configures_azure(): void
    {
        config([
            'filesystems.attachments' => 'azure',
            'filesystems.disks.azure.account_name' => null,
            'filesystems.disks.azure.account_key' => null,
            'filesystems.disks.azure.connection_string' => 'DefaultEndpointsProtocol=https;AccountName=teststorage;AccountKey=dGVzdA==',
            'filesystems.disks.azure.container' => 'agency-invoices',
        ]);

        $attachment = $this->upload();

        Storage::disk('azure')->assertExists($attachment->file_path);
    }

    public function test_a_local_attachment_downloads_through_a_relative_signed_url(): void
    {
        config(['filesystems.attachments' => 'local']);
        $attachment = $this->upload();

        $url = $this->getJson("/api/v1/job-order-item-attachments/{$attachment->id}/download")->assertOk()->json('url');

        $this->assertStringStartsWith('/api/v1/job-order-item-attachments/', $url);
        $this->assertStringContainsString('signature=', $url);

        $this->get($url)->assertOk();
    }

    public function test_a_tampered_signed_url_is_refused(): void
    {
        config(['filesystems.attachments' => 'local']);
        $attachment = $this->upload();

        $url = $this->getJson("/api/v1/job-order-item-attachments/{$attachment->id}/download")->json('url');

        $this->get(preg_replace('/signature=\w+/', 'signature=forged', $url))->assertForbidden();
    }

    public function test_deleting_removes_the_file_from_the_selected_disk(): void
    {
        config(['filesystems.attachments' => 'local']);
        $attachment = $this->upload();
        Storage::disk('local')->assertExists($attachment->file_path);

        $this->deleteJson("/api/v1/job-order-item-attachments/{$attachment->id}")->assertNoContent();

        Storage::disk('local')->assertMissing($attachment->file_path);
    }
}
