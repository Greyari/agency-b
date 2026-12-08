<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * ============================================================================
 * Class ReferenceCrudController
 * ============================================================================
 * Deskripsi: Controller abstrak CRUD bersama untuk tabel referensi Agency
 *            (saat ini digunakan oleh registri kapal lokal `AgencyVesselController`).
 *            Subclass menentukan `$model`, `rules()`, dan pemetaan camelCase ->
 *            snake_case pada `payload()`.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `index()`   : Menampilkan daftar referensi berurut abjad dengan filter `activeOnly` & `search`.
 * 2. `store()`   : Menggabungkan `payload()`, memvalidasi, menyimpan model, dan mencatat `created_by`.
 * 3. `update()`  : Memperbarui rekaman target beserta `updated_by`.
 * 4. `destroy()` : Menghapus rekaman target dan mengembalikan 204 No Content.
 * ============================================================================
 */
abstract class ReferenceCrudController extends Controller
{
    // ============================================================================
    // 1. KONTRAK SUBCLASS (MODEL & VALIDATION HOOKS)
    // ============================================================================

    /** @var class-string<Model> */
    protected string $model;

    /**
     * Aturan validasi payload untuk penyimpanan dan pembaruan entitas referensi.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return array<string, array<int, mixed>> Aturan validasi Laravel
     */
    abstract protected function rules(Request $request): array;

    /**
     * Pemetaan field camelCase request ke kolom snake_case database sebelum validasi.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return array<string, mixed> Atribut ternormalisasi
     */
    abstract protected function payload(Request $request): array;

    // ============================================================================
    // 2. ENDPOINT CRUD STANDAR (HTTP HANDLERS)
    // ============================================================================

    /**
     * Menampilkan seluruh daftar data referensi dengan filter opsional `activeOnly` dan `search`.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return JsonResponse Respons JSON `{ data: [...] }`
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->model::query();

        if ($request->boolean('activeOnly')) {
            $query->where('is_active', true);
        }

        if ($search = $request->input('search')) {
            $query->whereLike($this->searchColumn(), "%{$search}%");
        }

        return response()->json(['data' => $query->orderBy($this->searchColumn())->get()]);
    }

    /**
     * Menyimpan entitas referensi baru ke database.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return JsonResponse Respons JSON `{ data: ... }` (201 Created)
     */
    public function store(Request $request): JsonResponse
    {
        $request->merge($this->payload($request));
        $data = $request->validate($this->rules($request));

        $row = $this->model::create($data);
        $row->created_by = $request->user()?->name;
        $row->save();

        return response()->json(['data' => $row], 201);
    }

    /**
     * Memperbarui entitas referensi berdasarkan ID.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  string  $id  UUID rekaman referensi
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $row = $this->model::query()->findOrFail($id);

        $request->merge($this->payload($request));
        $data = $request->validate($this->rules($request));

        $row->updated_by = $request->user()?->name;
        $row->update($data);

        return response()->json(['data' => $row->fresh()]);
    }

    /**
     * Menghapus entitas referensi berdasarkan ID.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  string  $id  UUID rekaman referensi
     * @return Response|JsonResponse 204 No Content atau 422 pada override subclass
     */
    public function destroy(Request $request, string $id): Response|JsonResponse
    {
        $this->model::query()->findOrFail($id)->delete();

        return response()->noContent();
    }

    // ============================================================================
    // 3. HELPER KOLOM PENCARIAN (PROTECTED HELPERS)
    // ============================================================================

    /**
     * Nama kolom default yang digunakan untuk pencarian dan pengurutan daftar.
     *
     * @return string Nama kolom database
     */
    protected function searchColumn(): string
    {
        return 'name';
    }
}
