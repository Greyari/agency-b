<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ============================================================================
 * Class JobOrderItemAttachment
 * ============================================================================
 * Deskripsi: Model Eloquent untuk bukti kwitansi atau penawaran vendor di balik
 *            biaya item job sheet. Byte berkas disimpan pada disk `ATTACHMENT_DISK`
 *            melalui `AttachmentStorage`.
 *
 * ATURAN KEAMANAN & AKSES (ACCESS RULES):
 * 1. `openableBy()` mengizinkan pengunduhan hanya bagi pemegang `costs.view` atau
 *    pengunggah berkas asli.
 * 2. `summary()` dan `auditProperties()` tidak pernah membocorkan `file_path`
 *    penyimpanan internal.
 * ============================================================================
 */
class JobOrderItemAttachment extends BaseModel
{
    // ============================================================================
    // 1. KONFIGURASI ATRIBUT (ATTRIBUTES)
    // ============================================================================

    /** @var list<string> */
    protected $fillable = ['job_order_item_id', 'file_path', 'file_name', 'mime_type', 'size', 'uploaded_by'];

    // ============================================================================
    // 2. RELASI ELOQUENT (RELATIONSHIPS)
    // ============================================================================

    /**
     * Item job sheet pemilik lampiran ini.
     *
     * @return BelongsTo<JobOrderItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(JobOrderItem::class, 'job_order_item_id');
    }

    /**
     * Pengguna yang mengunggah berkas lampiran.
     *
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    // ============================================================================
    // 3. OTORISASI & SERIALISASI RINGKASAN (AUTHORIZATION & SUMMARY)
    // ============================================================================

    /**
     * Menentukan apakah pengguna berhak membuka lampiran (pemegang `costs.view`
     * atau pengunggah asli). Aturan tunggal ini digunakan baik oleh endpoint unduh
     * maupun flag `can_download` untuk SPA agar tombol unduh selalu konsisten.
     *
     * @param  User|null  $user  Pengguna pemanggil
     * @param  bool  $seesCosts  Apakah pemanggil memiliki kapabilitas `costs.view`
     * @return bool True jika diizinkan membuka lampiran
     */
    public function openableBy(?User $user, bool $seesCosts): bool
    {
        $uploader = $this->uploaded_by !== null && $user !== null && (int) $this->uploaded_by === (int) $user->id;

        return $uploader || $seesCosts;
    }

    /**
     * Mengembalikan ringkasan metadata berkas yang aman tanpa menyertakan path penyimpanan.
     *
     * @param  bool|null  $canDownload  Flag opsional hak unduh untuk pengguna aktif
     * @return array<string, mixed> Ringkasan metadata lampiran
     */
    public function summary(?bool $canDownload = null): array
    {
        $summary = ['id' => $this->id, 'file_name' => $this->file_name, 'size' => $this->size, 'created_at' => $this->created_at];

        return $canDownload === null ? $summary : [...$summary, 'can_download' => $canDownload];
    }

    /**
     * Mengembalikan properti berkas yang aman untuk dicatat ke audit log.
     *
     * @return array<string, mixed> Metadata berkas tanpa `file_path`
     */
    public function auditProperties(): array
    {
        return ['file_name' => $this->file_name, 'size' => $this->size, 'job_order_item_id' => $this->job_order_item_id];
    }
}
