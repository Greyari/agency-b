<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\PortCall;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceLineController extends Controller
{
    /**
     * PR adds a request (InvoiceLine) to the PortCall's master draft invoice.
     */
    public function storeRequest(Request $request, PortCall $portCall): JsonResponse
    {
        $data = $request->validate([
            'description' => ['required', 'string'],
            'category_id' => ['nullable', 'uuid', 'exists:invoice_line_categories,id'],
        ]);

        // Find the master draft invoice (DRAFT-%)
        $invoice = $portCall->invoices()->where('invoice_number', 'like', 'DRAFT-%')->where('status', 'draft')->first();

        if (! $invoice) {
            return response()->json(['message' => 'Master draft invoice not found.'], 404);
        }

        $sortOrder = $invoice->lines()->max('sort_order') ?? -1;

        $line = InvoiceLine::create([
            'invoice_id' => $invoice->id,
            'description' => $data['description'],
            'category_id' => $data['category_id'],
            'cost' => 0,
            'amount' => 0,
            'sort_order' => $sortOrder + 1,
        ]);

        return response()->json(['data' => $line->load('category')], 201);
    }

    /**
     * Finance updates an invoice line (cost, amount, category_id) or moves it to another invoice.
     */
    public function update(Request $request, InvoiceLine $invoiceLine): JsonResponse
    {
        $data = $request->validate([
            'invoice_id' => ['nullable', 'uuid', 'exists:invoices,id'],
            'description' => ['nullable', 'string'],
            'category_id' => ['nullable', 'uuid', 'exists:invoice_line_categories,id'],
            'cost' => ['nullable', 'numeric'],
            'amount' => ['nullable', 'numeric'],
        ]);

        $oldInvoiceId = $invoiceLine->invoice_id;

        $invoiceLine->update(array_filter($data, fn ($value) => ! is_null($value)));

        if (isset($data['invoice_id']) && $data['invoice_id'] !== $oldInvoiceId) {
            // Re-order sorting on new invoice
            $newInvoice = Invoice::find($data['invoice_id']);
            $sortOrder = $newInvoice->lines()->where('id', '!=', $invoiceLine->id)->max('sort_order') ?? -1;
            $invoiceLine->update(['sort_order' => $sortOrder + 1]);

            // Recalculate totals
            $newInvoice->recalculateTotal();
            Invoice::find($oldInvoiceId)?->recalculateTotal();
        } elseif (isset($data['amount'])) {
            $invoiceLine->invoice->recalculateTotal();
        }

        return response()->json(['data' => $invoiceLine->fresh('category')]);
    }
}
