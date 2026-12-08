<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * ============================================================================
 * Class AttachmentStorage
 * ============================================================================
 * Deskripsi: Helper penyimpanan berkas lampiran job sheet dan arsip audit pada
 *            disk `ATTACHMENT_DISK` (default `azure`, fallback aman ke `local`
 *            dengan peringatan log bila kredensial Azure kosong di dev).
 *
 * ALUR KERJA (STORAGE RESOLUTION & CLEANUP):
 * 1. `diskName()` : Memilih `'azure'` bila terkonfigurasi lengkap, atau `'local'`.
 * 2. `disk()`     : Mengembalikan instance `Filesystem` aktif.
 * 3. `deleteUnlessReferenced()`: Menghapus blob/file hanya jika tidak ada lagi
 *    baris `job_order_item_attachments` yang merujuk ke path tersebut.
 * ============================================================================
 */
class AttachmentStorage
{
    // ============================================================================
    // 1. RESOLUSI DISK PENYIMPANAN (DISK RESOLUTION)
    // ============================================================================

    /**
     * Menentukan nama disk aktif untuk lampiran dengan fallback aman ke `local`.
     *
     * @return string Nama disk konfigurasi filesystems (`azure`, `local`, dll.)
     */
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

    /**
     * Mengembalikan instance filesystem Laravel untuk disk lampiran aktif.
     *
     * @return Filesystem Driver penyimpanan berkas aktif
     */
    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    // ============================================================================
    // 2. PENGHAPUSAN AMAN & HELPER KONFIGURASI (CLEANUP & HELPERS)
    // ============================================================================

    /**
     * Menghapus berkas fisik setelah transaksi DB commit dan tidak ada baris lampiran
     * lain yang masih mereferensikan `$path` (mencegah hilangnya file saat rollback
     * atau saat dua item berbagi salinan file).
     *
     * @param  string|null  $path  Path relatif berkas pada disk lampiran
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

    /**
     * Memeriksa apakah container dan kredensial Azure Blob Storage sudah diisi.
     *
     * @return bool True jika siap menggunakan disk `azure`
     */
    private static function azureConfigured(): bool
    {
        $azure = (array) config('filesystems.disks.azure', []);

        $credentials = filled($azure['connection_string'] ?? null)
            || (filled($azure['account_name'] ?? null) && filled($azure['account_key'] ?? null));

        return $credentials && filled($azure['container'] ?? null);
    }
}
