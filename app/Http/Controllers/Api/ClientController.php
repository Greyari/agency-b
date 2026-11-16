<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ParsesLookupParams;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\JobOrder;
use App\Models\ServiceItemPrice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Local clients directory. Agency owns this data outright: there is no
 * external registry behind it.
 */
class ClientController extends Controller
{
    use ParsesLookupParams;

    /**
     * No paging parameters → the whole list as `{data}` (the Clients page). `perPage`/`page` → a paginator,
     * which is what the searchable dropdowns use. `ids` returns exactly those rows (activeOnly does not
     * apply) so a dropdown can label a saved value that is not on its current page.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Client::query();

        if (($ids = $this->idList($request)) !== null) {
            $query->whereIn('id', $ids);
        } elseif ($request->boolean('activeOnly')) {
            $query->where('is_active', true);
        }

        if ($search = $request->input('search')) {
            $query->where(fn ($q) => $q
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('legal_name', "%{$search}%")
                ->orWhereLike('contact_name', "%{$search}%"));
        }

        // `id` as a tiebreaker keeps page boundaries stable when two clients share a name.
        $query->orderBy('name')->orderBy('id');

        if ($this->wantsPaging($request)) {
            return response()->json($query->paginate($this->perPage($request)));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request);

        $client = Client::create($data);
        $client->created_by = $request->user()?->name;
        $client->save();

        return response()->json(['data' => $client], 201);
    }

    public function update(Request $request, Client $client): JsonResponse
    {
        $data = $this->validatePayload($request, $client);

        $client->updated_by = $request->user()?->name;
        $client->update($data);

        // Job orders keep a denormalised owner_name snapshot for lists —
        // follow a rename so old calls don't show a stale client name.
        if ($client->wasChanged('name')) {
            JobOrder::withTrashed()
                ->where('owner_id', $client->id)
                ->update(['owner_name' => $client->name]);
        }

        return response()->json(['data' => $client->fresh()]);
    }

    public function destroy(Client $client): Response|JsonResponse
    {
        if (JobOrder::where('owner_id', $client->id)->exists()) {
            return response()->json([
                'message' => 'This client has job orders; deactivate it instead of deleting.',
            ], 422);
        }

        // A soft delete never fires the foreign key. The guard is here so a deleted client does not leave a price list behind.
        if (ServiceItemPrice::where('client_id', $client->id)->exists()) {
            return response()->json([
                'message' => 'This client has catalog prices; deactivate it instead of deleting.',
            ], 422);
        }

        $client->delete();

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, ?Client $current = null): array
    {
        $blank = fn ($v) => ($v === '' ? null : $v);

        $request->merge([
            'name' => trim((string) $request->input('name')),
            'legal_name' => $blank($request->input('legalName')),
            'billing_address' => $blank($request->input('billingAddress')),
            'contact_name' => $blank($request->input('contactName')),
            'contact_email' => $blank($request->input('contactEmail')),
            'contact_phone' => $blank($request->input('contactPhone')),
        ]);

        // B3 billing defaults. Partial: a form that does not send them (an older SPA bundle) keeps them.
        foreach (['defaultCurrency' => 'default_currency', 'paymentTermsDays' => 'payment_terms_days'] as $key => $column) {
            if (array_key_exists($key, $request->all())) {
                $request->merge([$column => $request->input($key) === '' ? null : $request->input($key)]);
            }
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'billing_address' => ['nullable', 'string'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'default_currency' => ['sometimes', 'required', Rule::in(Invoice::CURRENCIES)],
            'payment_terms_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
            'isActive' => ['nullable', 'boolean'],
        ]);

        // Case-insensitive duplicate check, mirroring the partial unique
        // index (Rule::unique is case-sensitive on Postgres).
        $duplicate = Client::whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])
            ->when($current, fn ($q) => $q->whereKeyNot($current->id))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'name' => ['A client with this name already exists.'],
            ]);
        }

        if ($request->filled('isActive')) {
            $data['is_active'] = $request->boolean('isActive');
        }
        unset($data['isActive']);

        return $data;
    }
}
