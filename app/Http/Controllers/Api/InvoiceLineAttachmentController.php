<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineAttachment;
use App\Support\AttachmentStorage;
use App\Support\Audit;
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

        Audit::record(Audit::DATA, 'attachment.uploaded', 'Uploaded an invoice-line attachment', $attachment, $this->describe($attachment), $request->user());

        return response()->json(['data' => $attachment], 201);
    }

    public function downloadUrl(Request $request, InvoiceLineAttachment $attachment)
    {
        // The signed URL below is how the file leaves the system, so this is the moment to record who asked for it
        // (the file() route itself carries no user: its signature is the credential).
        Audit::record(Audit::EXPORT, 'attachment.downloaded', 'Downloaded an invoice-line attachment', $attachment, $this->describe($attachment), $request->user());

        // A relative signed URL to file() below, valid for 5 minutes, whatever the disk.
        // The API streams the bytes because the storage account firewall refuses
        // browsers, so a SAS link would not open (owner decision 2026-10-24). Relative so
        // it resolves against the SPA origin (the Static Web Apps linked backend refuses
        // direct calls to the API host); signed so a new tab needs no bearer token.
        $url = URL::temporarySignedRoute('attachments.file', now()->addMinutes(5), ['attachment' => $attachment->id], absolute: false);

        return response()->json(['url' => $url]);
    }

    /** GET invoice-line-attachments/{attachment}/file — reached only through downloadUrl(). */
    public function file(InvoiceLineAttachment $attachment): StreamedResponse
    {
        return AttachmentStorage::disk()->response($attachment->file_path, $attachment->file_name);
    }

    public function destroy(Request $request, InvoiceLineAttachment $attachment)
    {
        $line = $attachment->invoiceLine()->withTrashed()->first();
        if ($line && $this->onPaidInvoice($line)) {
            return $this->paidLocked();
        }

        $attachment->delete();
        Audit::record(Audit::DATA, 'attachment.deleted', 'Deleted an invoice-line attachment', $attachment, $this->describe($attachment), $request->user());

        // A proforma and the final converted from it share stored files, so the file
        // goes only with the last record that references it.
        $stillReferenced = InvoiceLineAttachment::where('file_path', $attachment->file_path)->exists();

        if ($attachment->file_path && ! $stillReferenced) {
            AttachmentStorage::disk()->delete($attachment->file_path);
        }

        return response()->noContent();
    }

    /** What the trail says about a file: its name and size, never its stored path. @return array<string, mixed> */
    private function describe(InvoiceLineAttachment $attachment): array
    {
        return ['file_name' => $attachment->file_name, 'size' => $attachment->size, 'invoice_line_id' => $attachment->invoice_line_id];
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
