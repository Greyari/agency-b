<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Shared CRUD for Agency reference tables (currently the local visiting-vessel
 * registry). Subclasses define the model, validation rules, and the
 * camelCase→snake_case payload mapping.
 */
abstract class ReferenceCrudController extends Controller
{
    /** @var class-string<Model> */
    protected string $model;

    /** @return array<string, array<int, mixed>> */
    abstract protected function rules(Request $request): array;

    /** @return array<string, mixed> */
    abstract protected function payload(Request $request): array;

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

    public function store(Request $request): JsonResponse
    {
        $request->merge($this->payload($request));
        $data = $request->validate($this->rules($request));

        $row = $this->model::create($data);
        $row->created_by = $request->user()?->name;
        $row->save();

        return response()->json(['data' => $row], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $row = $this->model::query()->findOrFail($id);

        $request->merge($this->payload($request));
        $data = $request->validate($this->rules($request));

        $row->updated_by = $request->user()?->name;
        $row->update($data);

        return response()->json(['data' => $row->fresh()]);
    }

    public function destroy(Request $request, string $id): Response|JsonResponse
    {
        $this->model::query()->findOrFail($id)->delete();

        return response()->noContent();
    }

    protected function searchColumn(): string
    {
        return 'name';
    }
}
