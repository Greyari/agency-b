<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The disk invoice-line attachments live on, chosen by ATTACHMENT_DISK
 * (config filesystems.attachments).
 *
 * Production uses Azure Blob ("azure"). When "azure" is chosen but its account name,
 * key or container is missing, attachments fall back to the private local disk and a
 * warning is logged. That fallback exists for development only: a container's local
 * disk does not survive a restart, so on Azure the AZURE_STORAGE_* settings must be set.
 */
class AttachmentStorage
{
    public static function diskName(): string
    {
        $disk = (string) config('filesystems.attachments', 'azure');

        if ($disk === 'azure' && ! self::azureConfigured()) {
            Log::warning('ATTACHMENT_DISK is "azure" but AZURE_STORAGE_NAME, AZURE_STORAGE_KEY or '
                .'AZURE_STORAGE_CONTAINER is empty; attachments use the local private disk instead, '
                .'which does not survive a container restart.');

            return 'local';
        }

        return $disk;
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    /** Azure hands out SAS links; every other disk is served through a signed route. */
    public static function issuesSasLinks(): bool
    {
        return self::diskName() === 'azure';
    }

    /** SAS links are signed with the account key, so name, key and container are all required. */
    private static function azureConfigured(): bool
    {
        $azure = (array) config('filesystems.disks.azure', []);

        return filled($azure['name'] ?? null)
            && filled($azure['key'] ?? null)
            && filled($azure['container'] ?? null);
    }
}
