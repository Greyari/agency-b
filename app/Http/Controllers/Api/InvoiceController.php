<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    private const WITH = ['jobOrder:id,jo_number,vessel_name,owner_name', 'client:id,name', 'lines', 'lines.attachments'];

    public function index(Request $request): JsonResponse
    {
        $query = Invoice::query()->with(self::WITH);

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($type = $request->input('type')) {
            $query->where('type', $type);
        }

        if ($currency = $request->input('currency')) {
            $query->where('currency', $currency);
        }

        // `portCallId` is the pre-B3 spelling, still sent by a browser tab running the old SPA bundle. Accepted
        // for one release, like the port-calls routes; remove in B4.
        if ($jobOrderId = $request->input('jobOrderId', $request->input('portCallId'))) {
            $query->where('job_order_id', $jobOrderId);
        }

        if ($clientId = $request->input('clientId')) {
            $query->where('client_id', $clientId);
        }

        if ($from = $request->input('from')) {
            $query->whereDate('invoice_date', '>=', $from);
        }

        if ($to = $request->input('to')) {
            $query->whereDate('invoice_date', '<=', $to);
        }

        if ($search = $request->input('search')) {
            $query->where(fn ($q) => $q
                ->whereLike('invoice_number', "%{$search}%")
                ->orWhereLike('billed_to', "%{$search}%"));
        }

        return response()->json(
            $query->orderByDesc('created_at')
                ->paginate(max(1, min($request->integer('perPage', 25), 200)))
        );
    }

    public function show(Invoice $invoice): JsonResponse
    {
        return response()->json(['data' => $invoice->load(self::WITH)]);
    }

    /**
     * GET /api/v1/invoices/next-number — propose the next AST.INV sequence for
     * the given year (query ?year=YYYY, defaults to the current year). The
     * number stays editable in the UI; this is a convenience, not a lock.
     */
    public function nextNumber(Request $request): JsonResponse
    {
        $year = $request->integer('year') ?: (int) now()->format('Y');

        // Existing numbers look like NNNN/AST.INV/ROMAN/YYYY — pull the max
        // leading counter across every invoice of this year (any type/status).
        $max = Invoice::withTrashed()
            ->where('invoice_number', 'like', '%/'.$year)
            ->get('invoice_number')
            ->map(fn (Invoice $i) => (int) (explode('/', $i->invoice_number)[0] ?? 0))
            ->max() ?? 0;

        $roman = ['', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][(int) now()->format('n')];
        $seq = str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);

        return response()->json(['data' => ['number' => "{$seq}/AST.INV/{$roman}/{$year}", 'sequence' => $max + 1]]);
    }

    /**
     * POST /api/v1/invoices — { jobOrderId, invoiceNumber, …, lines: [{description, amount}] }.
     */
    public function store(Request $request): JsonResponse
    {
        [$data, $lines] = $this->validatePayload($request);

        try {
            $invoice = DB::transaction(function () use ($data, $lines, $request) {
                $invoice = Invoice::create($data);
                $invoice->created_by = $request->user()?->name;
                $invoice->save();

                $this->replaceLines($invoice, $lines);
                $invoice->recalculateTotal();

                return $invoice;
            });
        } catch (UniqueConstraintViolationException) {
            // Lost a concurrent race for this number+type (the partial unique
            // index caught it after validation passed) — report as a 422.
            throw $this->duplicateNumber();
        }

        return response()->json(['data' => $invoice->load(self::WITH)], 201);
    }

    /**
     * PUT /api/v1/invoices/{invoice} — header + full line replacement.
     */
    public function update(Request $request, Invoice $invoice): JsonResponse
    {
        // Paid invoices are locked against silent edits; move them out of
        // Paid first (deliberate two-step, mirrors the owner's paper flow).
        if ($invoice->status === 'paid') {
            return response()->json([
                'message' => 'Paid invoices are locked. Set the status back before editing.',
            ], 422);
        }

        [$data, $lines] = $this->validatePayload($request, $invoice);

        try {
            DB::transaction(function () use ($invoice, $data, $lines, $request) {
                $invoice->updated_by = $request->user()?->name;
                $invoice->update($data);

                $this->replaceLines($invoice, $lines);
                $invoice->recalculateTotal();
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateNumber();
        }

        return response()->json(['data' => $invoice->fresh(self::WITH)]);
    }

    /**
     * POST /api/v1/invoices/{invoice}/status — { status: draft|sent|paid }.
     * Moving OUT of paid is how Finance unlocks an invoice for correction.
     */
    public function setStatus(Request $request, Invoice $invoice): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(Invoice::STATUSES)]]);

        // Drafts may be empty (the master draft starts that way); what goes to the
        // client may not.
        if ($data['status'] !== 'draft' && $invoice->lines()->doesntExist()) {
            return response()->json([
                'message' => 'An invoice without lines cannot be sent or marked paid.',
            ], 422);
        }

        $invoice->updated_by = $request->user()?->name;
        $invoice->status = $data['status'];

        // Stamp lifecycle timestamps for the revenue report; keep the first
        // sent_at, and clear paid_at when an invoice is unlocked from paid.
        if ($data['status'] === 'sent' && $invoice->sent_at === null) {
            $invoice->sent_at = now();
        }
        $invoice->paid_at = $data['status'] === 'paid' ? ($invoice->paid_at ?? now()) : null;

        $invoice->save();

        return response()->json(['data' => $invoice->fresh(self::WITH)]);
    }

    /**
     * POST /api/v1/invoices/{invoice}/convert-to-final — clone a proforma into
     * a draft final keeping the same AST.INV number (the partial unique index
     * permits a proforma and its final to share one number).
     */
    public function convertToFinal(Request $request, Invoice $invoice): JsonResponse
    {
        if ($invoice->type !== 'proforma') {
            return response()->json(['message' => 'Only a proforma invoice can be converted to final.'], 422);
        }

        if (Invoice::where('invoice_number', $invoice->invoice_number)->where('type', 'final')->exists()) {
            return response()->json(['message' => 'A final invoice already exists for this number.'], 422);
        }

        $final = DB::transaction(function () use ($invoice, $request) {
            $final = $invoice->replicate(['sent_at', 'paid_at']);
            $final->type = 'final';
            $final->status = 'draft';
            $final->created_by = $request->user()?->name;
            $final->updated_by = null;
            $final->save();

            // Copy every line whole: cost and category feed the profit report. Each
            // attachment gets its own record pointing at the same stored file, which is
            // only removed once no record references it any more.
            foreach ($invoice->lines()->with('attachments')->get() as $line) {
                $copy = $final->lines()->create(
                    $line->only(['description', 'category_id', 'cost', 'amount', 'sort_order'])
                );

                foreach ($line->attachments as $attachment) {
                    $copy->attachments()->create(
                        $attachment->only(['file_path', 'file_name', 'mime_type', 'size'])
                    );
                }
            }
            $final->recalculateTotal();

            return $final;
        });

        return response()->json(['data' => $final->load(self::WITH)], 201);
    }

    public function destroy(Invoice $invoice): Response|JsonResponse
    {
        // A paid invoice records money received — deleting it would free its
        // AST.INV number for reissue and break the audit trail.
        if ($invoice->status === 'paid') {
            return response()->json([
                'message' => 'Paid invoices cannot be deleted. Set the status back first.',
            ], 422);
        }

        $invoice->delete();

        return response()->noContent();
    }

    private function replaceLines(Invoice $invoice, array $lines): void
    {
        $existingLineIds = $invoice->lines()->pluck('id')->toArray();
        $newLineIds = [];

        foreach ($lines as $i => $line) {
            if (! empty($line['id'])) {
                if (in_array($line['id'], $existingLineIds)) {
                    $invoiceLine = InvoiceLine::find($line['id']);
                    $invoiceLine->update([
                        'description' => $line['description'],
                        'category_id' => $line['category_id'] ?? null,
                        'cost' => $line['cost'] ?? 0,
                        'amount' => $line['amount'],
                        'sort_order' => $i,
                    ]);
                    $newLineIds[] = $invoiceLine->id;
                }
            } else {
                $invoiceLine = InvoiceLine::create([
                    'invoice_id' => $invoice->id,
                    'description' => $line['description'],
                    'category_id' => $line['category_id'] ?? null,
                    'cost' => $line['cost'] ?? 0,
                    'amount' => $line['amount'],
                    'sort_order' => $i,
                ]);
                $newLineIds[] = $invoiceLine->id;
            }
        }

        $linesToDelete = array_diff($existingLineIds, $newLineIds);
        if (! empty($linesToDelete)) {
            $invoice->lines()->whereIn('id', $linesToDelete)->delete();
        }
    }

    private function duplicateNumber(): ValidationException
    {
        return ValidationException::withMessages([
            'invoice_number' => ['This invoice number already exists for this type.'],
        ]);
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>}
     */
    private function validatePayload(Request $request, ?Invoice $current = null): array
    {
        $blank = fn ($v) => ($v === '' ? null : $v);

        // Defaults come from the current record on update so a header-only PUT
        // can't silently reset type/currency (regression: they reset to
        // proforma/USD). On create they fall back to the domain defaults.
        $request->merge([
            // `portCallId`: pre-B3 spelling, accepted for one release (see index()).
            'job_order_id' => $request->input('jobOrderId', $request->input('portCallId')),
            'client_id' => $blank($request->input('clientId')),
            'invoice_number' => $request->input('invoiceNumber'),
            'type' => $request->input('type', $current?->type ?? 'proforma'),
            'currency' => $request->input('currency', $current?->currency ?? 'USD'),
            'invoice_date' => $blank($request->input('invoiceDate')),
            'billed_to' => $blank($request->input('billedTo')),
            'notes' => $blank($request->input('notes')),
        ]);

        $validated = $request->validate([
            'job_order_id' => ['required', 'uuid', Rule::exists('job_orders', 'id')->whereNull('deleted_at')],
            'client_id' => ['nullable', 'uuid', 'exists:clients,id'],
            'invoice_number' => [
                'required', 'string', 'max:100',
                // Unique per type (proforma → final may keep one number);
                // backed by the invoices_number_type_unique partial index.
                Rule::unique('invoices', 'invoice_number')
                    ->where('type', $request->input('type'))
                    ->whereNull('deleted_at')
                    ->ignore($current?->id),
            ],
            'type' => [Rule::in(Invoice::TYPES)],
            'currency' => [Rule::in(Invoice::CURRENCIES)],
            'invoice_date' => ['nullable', 'date'],
            'billed_to' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            // May be empty: a draft is saved header-first and PR requests fill it later.
            // Sending an empty invoice is refused in setStatus() instead.
            'lines' => ['present', 'array'],
            'lines.*.id' => ['nullable', 'uuid'],
            'lines.*.description' => ['required', 'string'],
            'lines.*.category_id' => ['nullable', 'uuid', 'exists:invoice_line_categories,id'],
            'lines.*.cost' => ['nullable', 'numeric'],
            // Negative amounts are legitimate (discount/credit lines in the
            // source AST invoices) — do not add min:0.
            'lines.*.amount' => ['required', 'numeric'],
        ]);

        $lines = $validated['lines'];
        unset($validated['lines']);

        return [$validated, $lines];
    }
}
