<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The disk job sheet attachments live on, chosen by ATTACHMENT_DISK
 * (config filesystems.attachments).
 *
 * Production uses Azure Blob ("azure"). When "azure" is chosen but its container or
 * credentials are missing, attachments fall back to the private local disk and a
 * warning is logged. That fallback exists for development only: a container's local
 * disk does not survive a restart, so on Azure the AZURE_STORAGE_* settings must be set.
 *
 * Whatever the disk, browsers never reach it directly: downloads stream through the
 * API (JobOrderItemAttachmentController::file), since the storage account refuses them.
 */
class AttachmentStorage
{
    public static function diskName(): string
    {
        $disk = (string) config('filesystems.attachments', 'azure');

        if ($disk === 'azure' && ! self::azureConfigured()) {
            Log::warning('ATTACHMENT_DISK is "azure" but AZURE_STORAGE_CONTAINER, or both '
                .'AZURE_STORAGE_CONNECTION_STRING and AZURE_STORAGE_NAME + AZURE_STORAGE_KEY, are empty; '
                .'attachments use the local private disk instead, which does not survive a container restart.');

            return 'local';
        }

        return $disk;
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    /**
     * Delete a stored file once no attachment row points at it. Call it AFTER the row is gone and its transaction has
     * committed: a file removed first would outlive a rollback as a row with no bytes. Records can share a file (a copy
     * made for another record keeps the path), so the last one out removes it.
     */
    public static function deleteUnlessReferenced(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        if (! DB::table('job_order_item_attachments')->where('file_path', $path)->exists()) {
            self::disk()->delete($path);
        }
    }

    /** A container plus credentials: a connection string, or account name and key. */
    private static function azureConfigured(): bool
    {
        $azure = (array) config('filesystems.disks.azure', []);

        $credentials = filled($azure['connection_string'] ?? null)
            || (filled($azure['account_name'] ?? null) && filled($azure['account_key'] ?? null));

        return $credentials && filled($azure['container'] ?? null);
    }
}
