<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineAttachment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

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
        // Upload to Azure Blob Storage
        $filePath = $file->store('attachments', 'azure');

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
        // Generate SAS URL valid for 30 minutes
        $url = Storage::disk('azure')->temporaryUrl(
            $attachment->file_path,
            now()->addMinutes(30)
        );

        return response()->json(['url' => $url]);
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
            Storage::disk('azure')->delete($attachment->file_path);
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
