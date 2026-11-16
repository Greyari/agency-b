<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ParsesLookupParams;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\JobOrder;
use App\Services\InvoiceDrafts;
use App\Services\InvoiceLifecycle;
use App\Services\InvoicePdf;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Invoices, thin over InvoiceDrafts (a draft and its lines) and InvoiceLifecycle (the status moves). The rules live there.
 *
 * Everything from the client is validated before it reaches a query: on PostgreSQL a malformed uuid, a year 0 or a NUL byte is
 * a 500 otherwise, and SQLite forgives all three. Payload keys are camelCase and so are the keys of a 422; responses are snake_case.
 */
class InvoiceController extends Controller
{
    use ParsesLookupParams;

    private const JOB_ORDER = 'jobOrder:id,jo_number,vessel_name,owner_id,owner_name,currency,status';

    private const WITH = [self::JOB_ORDER, 'lines.category:id,name', 'issuer:id,name'];

    /** PostgreSQL refuses a NUL byte in text and invalid UTF-8 in any string (22021): the `u` flag makes the second one fail too. */
    private const CLEAN_TEXT = 'regex:/^[^\x00]*$/u';

    /** date_format accepts 0000-01-01, which PostgreSQL rejects (22008). */
    private const DATE = ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'];

    private const LINE_RULES = [
        // `list`: the keys become sort_order, and a named key would be a 22P02.
        'lines' => ['present', 'array', 'list', 'max:'.Invoice::MAX_LINES],
        'lines.*' => ['array'],
        'lines.*.jobOrderItemId' => ['bail', 'nullable', 'uuid'],
        'lines.*.description' => ['nullable', 'string', 'max:2000', self::CLEAN_TEXT],
        'lines.*.amount' => ['nullable', 'numeric', 'min:-9999999999999.99', 'max:9999999999999.99', 'decimal:0,2'],
        'lines.*.percent' => ['nullable', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
    ];

    public function __construct(
        private readonly InvoiceDrafts $drafts,
        private readonly InvoiceLifecycle $lifecycle,
    ) {}

    /**
     * The filters of GET invoices, shared with GET invoices/export so the two cannot drift apart.
     *
     * @return array<string, mixed>
     */
    public static function filterRules(): array
    {
        return [
            'status' => ['nullable', Rule::in(Invoice::STATUSES)],
            'type' => ['nullable', Rule::in(Invoice::TYPES)],
            'currency' => ['nullable', Rule::in(Invoice::CURRENCIES)],
            'jobOrderId' => ['nullable', 'uuid'],
            'clientId' => ['nullable', 'uuid'],
            'from' => self::DATE,
            'to' => self::DATE,
            'search' => ['nullable', 'string', 'max:100', self::CLEAN_TEXT],
        ];
    }

    /** GET /invoices — no lines on a list row: the total comes from an aggregate, and a real invoice can hold hundreds of lines. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(self::filterRules());

        $query = Invoice::query()
            ->with([self::JOB_ORDER])
            ->withSum('lines as lines_sum', 'amount')
            ->filtered($filters);

        return response()->json(
            $query->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request, 25, 200))
        );
    }

    /** GET /invoices/{invoice} — with what was printed on the bank's side, and every version of this number in order. */
    public function show(Invoice $invoice): JsonResponse
    {
        $invoice->load(self::WITH);

        return response()->json(['data' => [
            ...$invoice->toArray(),
            'bank_account' => $invoice->issue_snapshot['bank'] ?? null,
            'revisions' => $this->revisions($invoice),
        ]]);
    }

    /**
     * GET /invoices/{invoice}/pdf — open to every signed-in role, like reading the invoice: the page holds nothing a role is not
     * allowed to see (no cost, no category). Each download is on the trail.
     */
    public function pdf(Request $request, Invoice $invoice, InvoicePdf $pdf): Response
    {
        $invoice->load(['jobOrder', 'lines']);

        Audit::record(Audit::EXPORT, 'invoice.pdf_downloaded', 'Downloaded an invoice PDF', $invoice, ['display_number' => $invoice->display_number, 'status' => $invoice->status], $request->user());

        return $pdf->download($invoice);
    }

    /** POST /invoices */
    public function store(Request $request): JsonResponse
    {
        $this->blankToNull($request, ['invoiceDate', 'notes']);

        $data = $request->validate([
            'jobOrderId' => ['bail', 'required', 'uuid', Rule::exists('job_orders', 'id')->whereNull('deleted_at')],
            'type' => ['required', Rule::in(Invoice::TYPES)],
            'invoiceDate' => self::DATE,
            'notes' => ['nullable', 'string', 'max:5000', self::CLEAN_TEXT],
            'currency' => ['prohibited'],
            'invoiceNumber' => ['prohibited'],
            'status' => ['prohibited'],
            ...self::LINE_RULES,
        ]);

        $invoice = $this->drafts->create(
            JobOrder::findOrFail($data['jobOrderId']),
            ['type' => $data['type'], 'invoice_date' => $data['invoiceDate'] ?? null, 'notes' => $data['notes'] ?? null],
            $data['lines'],
            $request->user()?->name,
        );

        return response()->json(['data' => $invoice->load(self::WITH)], 201);
    }

    /** PUT /invoices/{invoice} — partial: what is not sent stays, an explicit null clears, and `lines` replaces every line. */
    public function update(Request $request, Invoice $invoice): JsonResponse
    {
        $this->blankToNull($request, ['invoiceDate', 'notes']);

        $linesSent = array_key_exists('lines', $request->all());

        $data = $request->validate([
            'type' => ['sometimes', 'required', Rule::in(Invoice::TYPES)],
            'invoiceDate' => ['sometimes', ...self::DATE],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000', self::CLEAN_TEXT],
            'jobOrderId' => ['prohibited'],
            'currency' => ['prohibited'],
            'invoiceNumber' => ['prohibited'],
            'status' => ['prohibited'],
            'revision' => ['prohibited'],
            ...($linesSent ? self::LINE_RULES : []),
        ]);

        $header = [];

        foreach (['type' => 'type', 'invoiceDate' => 'invoice_date', 'notes' => 'notes'] as $key => $column) {
            if (array_key_exists($key, $data)) {
                $header[$column] = $data[$key];
            }
        }

        $updated = $this->drafts->update($invoice, $header, $linesSent ? $data['lines'] : null, $request->user()?->name);

        return response()->json(['data' => $updated->load(self::WITH)]);
    }

    /** DELETE /invoices/{invoice} — a draft only. A revision draft gives the previous version back. */
    public function destroy(Request $request, Invoice $invoice): Response
    {
        $this->lifecycle->discardDraft($invoice, $request->user());

        return response()->noContent();
    }

    /** POST /invoices/{invoice}/issue */
    public function issue(Request $request, Invoice $invoice): JsonResponse
    {
        return response()->json(['data' => $this->lifecycle->issue($invoice, $request->user())->load(self::WITH)]);
    }

    /** POST /invoices/{invoice}/mark-paid — { paidAt? } */
    public function markPaid(Request $request, Invoice $invoice): JsonResponse
    {
        $this->blankToNull($request, ['paidAt']);

        $data = $request->validate(['paidAt' => self::DATE]);

        return response()->json(['data' => $this->lifecycle->markPaid($invoice, $data['paidAt'] ?? null, $request->user())->load(self::WITH)]);
    }

    /** POST /invoices/{invoice}/revise — { reason } */
    public function revise(Request $request, Invoice $invoice): JsonResponse
    {
        if (is_string($request->input('reason'))) {
            $request->merge(['reason' => trim($request->input('reason'))]);
        }

        $data = $request->validate(['reason' => ['required', 'string', 'max:500', self::CLEAN_TEXT]]);

        return response()->json(['data' => $this->lifecycle->revise($invoice, $data['reason'], $request->user())->load(self::WITH)], 201);
    }

    /**
     * @return list<array<string, mixed>> every version of this number, or just this row while it has none
     */
    private function revisions(Invoice $invoice): array
    {
        $columns = ['id', 'invoice_number', 'revision', 'status', 'void_reason', 'voided_at', 'issued_at'];

        $rows = $invoice->invoice_number === null
            ? collect([$invoice])
            : Invoice::where('invoice_number', $invoice->invoice_number)->orderBy('revision')->get($columns);

        return $rows->map(fn (Invoice $row) => [
            'id' => $row->id,
            'display_number' => $row->display_number,
            'revision' => $row->revision,
            'status' => $row->status,
            'void_reason' => $row->void_reason,
            'voided_at' => $row->voided_at,
            'issued_at' => $row->issued_at,
        ])->all();
    }

    /** @param list<string> $keys */
    private function blankToNull(Request $request, array $keys): void
    {
        $input = $request->all();

        foreach ($keys as $key) {
            if (array_key_exists($key, $input) && $input[$key] === '') {
                $request->merge([$key => null]);
            }
        }
    }
}
