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
 * The receipts and vendor quotes behind the cost of a job-sheet item. They live on the attachments disk (AttachmentStorage)
 * and always stream through the API behind a short signed link. A receipt shows the cost, so opening it needs `costs.view`, or
 * being the person who uploaded it. Anyone who may attach (`attachments.manage`) uploads and deletes; the list names the files
 * to everyone.
 */
class JobOrderItemAttachmentController extends Controller
{
    use ChecksCostVisibility;

    public function store(Request $request, JobOrderItem $jobOrderItem): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|max:20480|mimes:pdf,jpeg,png,jpg,zip,xlsx,xls',
        ]);

        $file = $request->file('file');
        $path = $file->store('attachments', AttachmentStorage::diskName());

        if ($path === false) {
            throw new RuntimeException('The attachment could not be written to the storage disk.');
        }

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

    /** GET job-order-item-attachments/{itemAttachment}/file — reached only through downloadUrl(). */
    public function file(JobOrderItemAttachment $itemAttachment): StreamedResponse
    {
        return AttachmentStorage::disk()->response($itemAttachment->file_path, $itemAttachment->file_name);
    }

    public function destroy(Request $request, JobOrderItemAttachment $itemAttachment): Response
    {
        $path = DB::transaction(function () use ($request, $itemAttachment) {
            // Locked, so two deletes of the same file leave one trail, not two.
            $locked = JobOrderItemAttachment::whereKey($itemAttachment->id)->lockForUpdate()->firstOrFail();

            $locked->delete();
            Audit::record(Audit::DATA, 'attachment.deleted', 'Deleted a job sheet attachment', $locked, $locked->auditProperties(), $request->user());

            return $locked->file_path;
        });

        // After the commit: a file removed first would outlive a rollback as a row with no bytes.
        AttachmentStorage::deleteUnlessReferenced($path);

        return response()->noContent();
    }
}
