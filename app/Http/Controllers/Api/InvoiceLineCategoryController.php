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
 * ============================================================================
 * Class InvoiceLineCategoryController
 * ============================================================================
 * Deskripsi: Controller daftar referensi kategori baris invoice & item katalog
 *            layanan. Melindungi integritas referensial dengan menolak penghapusan
 *            (HTTP 422) jika kategori dipakai di baris invoice, katalog, atau job sheet.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `index()`   : Mengembalikan seluruh kategori urut nama.
 * 2. `store()`   : Validasi nama unik dan simpan kategori baru (201 Created).
 * 3. `update()`  : Validasi nama unik (kecuali ID saat ini) dan perbarui.
 * 4. `destroy()` : Periksa referensi di `InvoiceLine`, `ServiceItem`, dan `JobOrderItem`
 *                  sebelum menghapus agar klien menerima 422 yang jelas alih-alih error FK DB.
 * ============================================================================
 */
class InvoiceLineCategoryController extends Controller
{
    // ============================================================================
    // 1. ENDPOINT CRUD KATEGORI (HTTP HANDLERS)
    // ============================================================================

    /**
     * Menampilkan daftar seluruh kategori baris invoice urut abjad.
     *
     * @return JsonResponse Respons JSON `{ data: [...] }`
     */
    public function index(): JsonResponse
    {
        return response()->json(['data' => InvoiceLineCategory::orderBy('name')->get()]);
    }

    /**
     * Menyimpan kategori baru dengan nama unik.
     *
     * @param  Request  $request  Payload `{ name }`
     * @return JsonResponse Respons JSON `{ data: ... }` (201 Created)
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|unique:invoice_line_categories,name']);

        return response()->json(['data' => InvoiceLineCategory::create($data)], 201);
    }

    /**
     * Memperbarui nama kategori yang ada.
     *
     * @param  Request  $request  Payload `{ name }`
     * @param  string  $id  UUID kategori
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $cat = InvoiceLineCategory::findOrFail($id);
        $data = $request->validate(['name' => 'required|string|unique:invoice_line_categories,name,'.$id]);
        $cat->update($data);

        return response()->json(['data' => $cat]);
    }

    /**
     * Menghapus kategori apabila tidak sedang direferensikan oleh baris invoice,
     * katalog layanan, maupun item job sheet.
     *
     * @param  string  $id  UUID kategori
     * @return Response|JsonResponse 204 No Content atau 422 jika masih dipakai
     */
    public function destroy(string $id): Response|JsonResponse
    {
        // [Tahap 1] Muat kategori dan cek seluruh tabel yang memiliki FK restrict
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

        // [Tahap 2] Hapus kategori setelah dipastikan tidak ada dependensi
        $category->delete();

        return response()->noContent();
    }
}
