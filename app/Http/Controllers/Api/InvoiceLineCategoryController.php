<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrderItem;
use App\Models\ServiceItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Invoice-line categories: the reference list invoice lines and, since B4, service-catalog items point at.
 */
class InvoiceLineCategoryController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => InvoiceLineCategory::orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|unique:invoice_line_categories,name']);

        return response()->json(['data' => InvoiceLineCategory::create($data)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $cat = InvoiceLineCategory::findOrFail($id);
        $data = $request->validate(['name' => 'required|string|unique:invoice_line_categories,name,'.$id]);
        $cat->update($data);

        return response()->json(['data' => $cat]);
    }

    public function destroy(string $id): Response|JsonResponse
    {
        $category = InvoiceLineCategory::findOrFail($id);

        // invoice_lines.category_id restricts the delete; refuse it here so it is a 422 and not a database error.
        if (InvoiceLine::where('category_id', $category->id)->exists()) {
            return response()->json([
                'message' => 'This category is used by invoice lines; it cannot be deleted.',
            ], 422);
        }

        // service_items.category_id restricts the delete; refuse it here so it is a 422 and not a database error.
        if (ServiceItem::where('category_id', $category->id)->exists()) {
            return response()->json([
                'message' => 'This category is used by the service catalog; it cannot be deleted.',
            ], 422);
        }

        // job_order_items.category_id restricts the delete too.
        if (JobOrderItem::where('category_id', $category->id)->exists()) {
            return response()->json([
                'message' => 'This category is used by job sheet items; it cannot be deleted.',
            ], 422);
        }

        $category->delete();

        return response()->noContent();
    }
}
