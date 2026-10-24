<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineAttachment;
use App\Support\AttachmentStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceLineAttachmentController extends Controller
{
    public function store(Request $request, InvoiceLine $invoiceLine)
    {
        $request->validate([
            'file' => 'required|file|max:20480|mimes:pdf,jpeg,png,jpg,zip,xlsx,xls',
        ]);

        if ($this->onPaidInvoice($invoiceLine)) {
            return $this->paidLocked();
        }

        $file = $request->file('file');
        $filePath = $file->store('attachments', AttachmentStorage::diskName());

        $attachment = $invoiceLine->attachments()->create([
            'file_path' => $filePath,
            'file_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType(),
            'size' => $file->getSize(),
        ]);

        return response()->json(['data' => $attachment], 201);
    }

    public function downloadUrl(InvoiceLineAttachment $attachment)
    {
        // Azure: a SAS link valid for 30 minutes. Local disk: a relative signed URL to
        // file() below, valid for 5 — relative so it resolves against the SPA origin
        // (the Static Web Apps linked backend refuses direct calls to the API host), and
        // signed so the browser can open it in a new tab without a bearer token.
        $url = AttachmentStorage::issuesSasLinks()
            ? AttachmentStorage::disk()->temporaryUrl($attachment->file_path, now()->addMinutes(30))
            : URL::temporarySignedRoute('attachments.file', now()->addMinutes(5), ['attachment' => $attachment->id], absolute: false);

        return response()->json(['url' => $url]);
    }

    /** GET invoice-line-attachments/{attachment}/file — reached only through downloadUrl(). */
    public function file(InvoiceLineAttachment $attachment): StreamedResponse
    {
        return AttachmentStorage::disk()->response($attachment->file_path, $attachment->file_name);
    }

    public function destroy(InvoiceLineAttachment $attachment)
    {
        $line = $attachment->invoiceLine()->withTrashed()->first();
        if ($line && $this->onPaidInvoice($line)) {
            return $this->paidLocked();
        }

        $attachment->delete();

        // A proforma and the final converted from it share stored files, so the file
        // goes only with the last record that references it.
        $stillReferenced = InvoiceLineAttachment::where('file_path', $attachment->file_path)->exists();

        if ($attachment->file_path && ! $stillReferenced) {
            AttachmentStorage::disk()->delete($attachment->file_path);
        }

        return response()->noContent();
    }

    /** A paid invoice is a closed record, its receipts included. */
    private function onPaidInvoice(InvoiceLine $line): bool
    {
        return $line->invoice()->withTrashed()->value('status') === 'paid';
    }

    private function paidLocked(): JsonResponse
    {
        return response()->json(['message' => 'Attachments of a paid invoice cannot be changed.'], 422);
    }
}
