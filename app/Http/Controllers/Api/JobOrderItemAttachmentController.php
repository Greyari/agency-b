<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ChecksCostVisibility;
use App\Http\Controllers\Controller;
use App\Models\JobOrderItem;
use App\Models\JobOrderItemAttachment;
use App\Support\AttachmentStorage;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * ============================================================================
 * Class JobOrderItemAttachmentController
 * ============================================================================
 * Deskripsi: Controller bukti kwitansi dan penawaran vendor pada item job sheet.
 *            Berkas disimpan di `AttachmentStorage` dan dialirkan melalui API
 *            menggunakan signed URL berjangka pendek (5 menit) karena firewall
 *            storage account tidak dibuka langsung ke browser. Pengunggahan/hapus
 *            diatur `attachments.manage`, sedangkan unduhan hanya untuk `costs.view`
 *            atau pengunggah asli (`openableBy`).
 *
 * ALUR KERJA (ATTACHMENT FLOW):
 * 1. `store()`       : Validasi berkas (maks 20 MB), tulis ke disk, buat baris DB +
 *                      audit dalam transaksi (rollback menghapus berkas terunggah).
 * 2. `downloadUrl()` : Cek `openableBy`, catat audit unduhan, terbitkan relative signed URL.
 * 3. `file()`        : Streaming isi berkas dari disk (rute bertanda tangan relatif).
 * 4. `destroy()`     : Kunci baris lampiran, hapus DB + audit, lalu hapus blob/file
 *                      setelah commit bila tidak lagi direferensikan.
 * ============================================================================
 */
class JobOrderItemAttachmentController extends Controller
{
    use ChecksCostVisibility;

    // ============================================================================
    // 1. ENDPOINT UNGGAH, UNDUH & HAPUS LAMPIRAN (HTTP HANDLERS)
    // ============================================================================

    /**
     * Mengunggah lampiran baru ke disk lampiran dan mencatat metadata + audit di DB.
     *
     * @param  Request  $request  Payload multipart berisi `file`
     * @param  JobOrderItem  $jobOrderItem  Item job sheet induk
     * @return JsonResponse Ringkasan metadata lampiran (201 Created)
     */
    public function store(Request $request, JobOrderItem $jobOrderItem): JsonResponse
    {
        // [Tahap 1] Validasi ekstensi & ukuran file lalu tulis ke disk lampiran
        $request->validate([
            'file' => 'required|file|max:20480|mimes:pdf,jpeg,png,jpg,zip,xlsx,xls',
        ]);

        $file = $request->file('file');
        $path = $file->store('attachments', AttachmentStorage::diskName());

        if ($path === false) {
            throw new RuntimeException('The attachment could not be written to the storage disk.');
        }

        // [Tahap 2] Simpan baris database + audit trail; hapus berkas jika transaksi gagal
        try {
            $attachment = DB::transaction(function () use ($request, $jobOrderItem, $file, $path) {
                $attachment = $jobOrderItem->attachments()->create([
                    'file_path' => $path,
                    'file_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getClientMimeType(),
                    'size' => $file->getSize(),
                    'uploaded_by' => $request->user()?->id,
                ]);

                Audit::record(Audit::DATA, 'attachment.uploaded', 'Uploaded a job sheet attachment', $attachment, $attachment->auditProperties(), $request->user());

                return $attachment;
            });
        } catch (Throwable $e) {
            // The row never existed: the bytes must not outlive it.
            AttachmentStorage::disk()->delete($path);

            throw $e;
        }

        return response()->json(['data' => $attachment->summary()], 201);
    }

    /**
     * Menerbitkan relative signed URL berdurasi 5 menit untuk mengunduh lampiran
     * setelah memeriksa hak akses `openableBy` dan mencatat event unduhan ke audit.
     *
     * @param  Request  $request  Payload HTTP terautentikasi
     * @param  JobOrderItemAttachment  $itemAttachment  Model lampiran target
     * @return JsonResponse Respons JSON `{ url }` atau 403
     */
    public function downloadUrl(Request $request, JobOrderItemAttachment $itemAttachment): JsonResponse
    {
        $user = $request->user();

        if (! $itemAttachment->openableBy($user, $this->canSeeCosts($request))) {
            return response()->json(['message' => 'Only the person who uploaded this file, or a role that sees costs, can open it.'], 403);
        }

        // The signed URL below is how the file leaves the system, so this is the moment to record who asked for it
        // (the file() route itself carries no user: its signature is the credential).
        Audit::record(Audit::EXPORT, 'attachment.downloaded', 'Downloaded a job sheet attachment', $itemAttachment, $itemAttachment->auditProperties(), $user);

        // A relative signed URL to file() below, valid for 5 minutes, whatever the disk. The API streams the bytes because
        // the storage account firewall refuses browsers; relative so it resolves against the SPA origin.
        $url = URL::temporarySignedRoute('job-item-attachments.file', now()->addMinutes(5), ['itemAttachment' => $itemAttachment->id], absolute: false);

        return response()->json(['url' => $url]);
    }

    /**
     * Mengalirkan berkas lampiran dari disk penyimpanan (hanya via signed URL `downloadUrl()`).
     * `GET job-order-item-attachments/{itemAttachment}/file`.
     *
     * @param  JobOrderItemAttachment  $itemAttachment  Model lampiran target
     * @return StreamedResponse Stream respons file dari `AttachmentStorage`
     */
    public function file(JobOrderItemAttachment $itemAttachment): StreamedResponse
    {
        return AttachmentStorage::disk()->response($itemAttachment->file_path, $itemAttachment->file_name);
    }

    /**
     * Menghapus baris lampiran di bawah lock transaksi, mencatat audit, lalu menghapus
     * berkas fisik setelah commit jika tidak ada baris lain yang mereferensikannya.
     *
     * @param  Request  $request  Payload HTTP terautentikasi
     * @param  JobOrderItemAttachment  $itemAttachment  Model lampiran target
     * @return Response 204 No Content
     */
    public function destroy(Request $request, JobOrderItemAttachment $itemAttachment): Response
    {
        // [Tahap 1] Kunci baris lampiran, hapus rekaman DB, dan catat audit
        $path = DB::transaction(function () use ($request, $itemAttachment) {
            // Locked, so two deletes of the same file leave one trail, not two.
            $locked = JobOrderItemAttachment::whereKey($itemAttachment->id)->lockForUpdate()->firstOrFail();

            $locked->delete();
            Audit::record(Audit::DATA, 'attachment.deleted', 'Deleted a job sheet attachment', $locked, $locked->auditProperties(), $request->user());

            return $locked->file_path;
        });

        // [Tahap 2] Hapus file fisik setelah commit jika tidak lagi dipakai baris lain
        // After the commit: a file removed first would outlive a rollback as a row with no bytes.
        AttachmentStorage::deleteUnlessReferenced($path);

        return response()->noContent();
    }
}
