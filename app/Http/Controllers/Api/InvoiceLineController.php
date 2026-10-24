<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\PortCall;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InvoiceLineController extends Controller
{
    /**
     * PR adds a request (InvoiceLine) to the port call's oldest draft proforma. When
     * every invoice of the call has already gone out, a new draft is opened for it.
     */
    public function storeRequest(Request $request, PortCall $portCall): JsonResponse
    {
        $data = $request->validate([
            'description' => ['required', 'string'],
            'category_id' => ['nullable', 'uuid', 'exists:invoice_line_categories,id'],
        ]);

        $line = DB::transaction(function () use ($request, $portCall, $data) {
            $invoice = $portCall->requestDraft() ?? $portCall->openDraft($request->user()?->name);

            $sortOrder = $invoice->lines()->max('sort_order') ?? -1;

            return InvoiceLine::create([
                'invoice_id' => $invoice->id,
                'description' => $data['description'],
                'category_id' => $data['category_id'] ?? null,
                'cost' => 0,
                'amount' => 0,
                'sort_order' => $sortOrder + 1,
            ]);
        });

        return response()->json(['data' => $line->load('category')], 201);
    }

    /**
     * Finance updates an invoice line (cost, amount, category_id) or moves it to another
     * invoice of the same port call. Partial update: only the keys sent are touched, and
     * an explicit null clears the category.
     */
    public function update(Request $request, InvoiceLine $invoiceLine): JsonResponse
    {
        $data = $request->validate([
            'invoice_id' => ['sometimes', 'required', 'uuid', Rule::exists('invoices', 'id')->whereNull('deleted_at')],
            'description' => ['sometimes', 'required', 'string'],
            'category_id' => ['sometimes', 'nullable', 'uuid', 'exists:invoice_line_categories,id'],
            'cost' => ['sometimes', 'required', 'numeric'],
            'amount' => ['sometimes', 'required', 'numeric'],
        ]);

        $from = $invoiceLine->invoice()->firstOrFail();
        $to = array_key_exists('invoice_id', $data) ? Invoice::findOrFail($data['invoice_id']) : $from;

        // A paid invoice records money received; neither its lines nor what it totals
        // may change. Lines only move between invoices of the same port call.
        if ($from->status === 'paid' || $to->status === 'paid') {
            return response()->json(['message' => 'Lines of a paid invoice cannot be changed.'], 422);
        }
        if ($to->port_call_id !== $from->port_call_id) {
            return response()->json(['message' => 'A line can only move to an invoice of the same port call.'], 422);
        }

        DB::transaction(function () use ($invoiceLine, $data, $from, $to) {
            $invoiceLine->fill($data);

            if ($to->isNot($from)) {
                $invoiceLine->sort_order = ($to->lines()->max('sort_order') ?? -1) + 1;
            }

            $invoiceLine->save();

            $from->recalculateTotal();
            if ($to->isNot($from)) {
                $to->recalculateTotal();
            }
        });

        return response()->json(['data' => $invoiceLine->fresh('category')]);
    }
}
