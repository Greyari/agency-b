<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ParsesLookupParams;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Services\InvoiceDrafts;
use App\Services\InvoiceLifecycle;
use App\Services\InvoicePdf;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * ============================================================================
 * Class InvoiceController
 * ============================================================================
 * Deskripsi: Controller RESTful untuk manajemen invoice, tipis di atas layanan
 *            `InvoiceDrafts` (pembuatan & penyuntingan draft) dan `InvoiceLifecycle`
 *            (terbit, tandai lunas, revisi, dan pembatalan draft). Seluruh input
 *            klien divalidasi ketat sebelum menyentuh DB (UUID, rentang tanggal
 *            PostgreSQL, dan bebas byte NUL / UTF-8 rusak).
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `index()` / `show()` / `pdf()` : Daftar ringkas (total via `withSum`), detail lengkap
 *                                     beserta snapshot bank & riwayat revisi, serta unduhan PDF.
 * 2. `store()` / `update()` / `destroy()` : Kelola draft invoice melalui `InvoiceDrafts`
 *                                           & `InvoiceLifecycle::discardDraft()`.
 * 3. `issue()` / `markPaid()` / `revise()` : Transisi status resmi melalui `InvoiceLifecycle`.
 * ============================================================================
 */
class InvoiceController extends Controller
{
    use ParsesLookupParams;

    // ============================================================================
    // 1. KONSTANTA RELASI, VALIDASI & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Proyeksi kolom minimal job order untuk daftar & detail invoice. */
    private const JOB_ORDER = 'jobOrder:id,jo_number,agency_vessel_id,vessel_name,secondary_vessel_name,call_type,subject,owner_id,owner_name,currency,status,eta,etd';

    /** Daftar relasi eager-load standar detail invoice. */
    private const WITH = [
        self::JOB_ORDER,
        'jobOrder.vessel:id,name,flag,grt,grt_numeric,loa_meters,trade_type',
        'jobOrder.client:id,name,billing_address,contact_name,contact_email,contact_phone',
        'lines.category:id,name',
        'issuer:id,name',
        'lessProforma:id,invoice_number,revision,type,status',
        'payments.bankAccount:id,bank_name,account_number,currency',
        'payments.recorder:id,name',
    ];

    /** PostgreSQL menolak byte NUL dan UTF-8 rusak (22021); modifier `u` menegakkannya di validasi. */
    private const CLEAN_TEXT = 'regex:/^[^\x00]*$/u';

    /** `date_format` menerima 0000-01-01 yang ditolak PostgreSQL (22008). */
    private const DATE = ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'];

    /**
     * Aturan validasi bersama untuk payload array `lines`.
     *
     * @return array<string, mixed>
     */
    private static function lineRules(): array
    {
        return [
            // `list`: the keys become sort_order, and a named key would be a 22P02.
            'lines' => ['present', 'array', 'list', 'max:'.Invoice::MAX_LINES],
            'lines.*' => ['array'],
            'lines.*.jobOrderItemId' => ['bail', 'nullable', 'uuid'],
            'lines.*.lineKind' => ['nullable', Rule::in(InvoiceLine::KINDS)],
            'lines.*.serviceDate' => self::DATE,
            'lines.*.crewName' => ['nullable', 'string', 'max:120', self::CLEAN_TEXT],
            'lines.*.formulaText' => ['nullable', 'string', 'max:1000', self::CLEAN_TEXT],
            'lines.*.discountPct' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'lines.*.parentLineId' => ['bail', 'nullable', 'uuid'],
            'lines.*.parentIndex' => ['nullable', 'integer', 'min:0'],
            'lines.*.description' => ['nullable', 'string', 'max:2000', self::CLEAN_TEXT],
            'lines.*.qty' => ['nullable', 'numeric', 'min:0', 'max:999999999.999', 'decimal:0,3'],
            'lines.*.unitPrice' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'],
            'lines.*.categoryId' => ['bail', 'nullable', 'uuid', 'exists:invoice_line_categories,id'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:-9999999999999.99', 'max:9999999999999.99', 'decimal:0,2'],
            'lines.*.percent' => ['nullable', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
        ];
    }

    /**
     * Inisialisasi controller dengan layanan draft dan siklus hidup invoice.
     *
     * @param  InvoiceDrafts  $drafts  Layanan pembuatan & penyuntingan draft
     * @param  InvoiceLifecycle  $lifecycle  Layanan transisi status resmi invoice
     */
    public function __construct(
        private readonly InvoiceDrafts $drafts,
        private readonly InvoiceLifecycle $lifecycle,
    ) {}

    // ============================================================================
    // 2. ATURAN FILTER BERSAMA (SHARED FILTER RULES)
    // ============================================================================

    /**
     * Aturan validasi filter daftar invoice, dipakai bersama `ExportController`.
     *
     * @return array<string, mixed> Aturan validasi filter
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

    // ============================================================================
    // 3. ENDPOINT BACA & UNDUH PDF (READ HANDLERS)
    // ============================================================================

    /**
     * Menampilkan daftar invoice berhalaman dengan total agregat `lines_sum`.
     * `GET /invoices`.
     *
     * @param  Request  $request  Parameter filter dan paginasi
     * @return JsonResponse Paginator daftar invoice
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(self::filterRules());

        $query = Invoice::query()
            ->with([self::JOB_ORDER])
            ->withSum('lines as lines_sum', 'amount')
            ->withSum('payments as payments_sum', 'amount')
            ->filtered($filters);

        return response()->json(
            $query->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request, 25, 200))
        );
    }

    /**
     * Menampilkan detail satu invoice beserta snapshot rekening bank dan riwayat revisi.
     * `GET /invoices/{invoice}`.
     *
     * @param  Invoice  $invoice  Model invoice target
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function show(Invoice $invoice): JsonResponse
    {
        return response()->json(['data' => [
            ...$this->serializeInvoice($invoice),
            'bank_account' => $invoice->issue_snapshot['bank'] ?? null,
            'revisions' => $this->revisions($invoice),
        ]]);
    }

    /**
     * Mengunduh dokumen PDF invoice (terbuka bagi semua role terautentikasi karena
     * bebas kolom biaya) dan mencatat aktivitas unduhan ke jejak audit.
     * `GET /invoices/{invoice}/pdf`.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  Invoice  $invoice  Model invoice target
     * @param  InvoicePdf  $pdf  Layanan renderer PDF invoice
     * @return Response Respons unduhan PDF
     */
    public function pdf(Request $request, Invoice $invoice, InvoicePdf $pdf): Response
    {
        $invoice->load(['jobOrder', 'lines']);

        Audit::record(Audit::EXPORT, 'invoice.pdf_downloaded', 'Downloaded an invoice PDF', $invoice, ['display_number' => $invoice->display_number, 'status' => $invoice->status], $request->user());

        return $pdf->download($invoice);
    }

    // ============================================================================
    // 4. ENDPOINT DRAFT & TRANSISI STATUS (WRITE & LIFECYCLE HANDLERS)
    // ============================================================================

    /**
     * Membuat draft invoice baru dari item job sheet (`POST /invoices`).
     *
     * @param  Request  $request  Payload camelCase draft baru
     * @return JsonResponse Respons JSON `{ data: ... }` (201 Created)
     */
    public function store(Request $request): JsonResponse
    {
        $this->blankToNull($request, ['invoiceDate', 'notes', 'lessProformaId', 'advanceDeduction', 'manualInvoiceNumber']);

        $data = $request->validate([
            'jobOrderId' => ['bail', 'required', 'uuid', Rule::exists('job_orders', 'id')->whereNull('deleted_at')],
            'type' => ['required', Rule::in(Invoice::TYPES)],
            'invoiceDate' => self::DATE,
            'manualInvoiceNumber' => ['nullable', 'string', 'max:100', self::CLEAN_TEXT],
            'lessProformaId' => ['bail', 'sometimes', 'nullable', 'uuid', 'exists:invoices,id'],
            'advanceDeduction' => ['bail', 'sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'],
            'notes' => ['nullable', 'string', 'max:5000', self::CLEAN_TEXT],
            'currency' => ['prohibited'],
            'invoiceNumber' => ['prohibited'],
            'status' => ['prohibited'],
            ...self::lineRules(),
        ]);

        $invoice = $this->drafts->create(
            JobOrder::findOrFail($data['jobOrderId']),
            [
                'type' => $data['type'],
                'invoice_date' => $data['invoiceDate'] ?? null,
                'invoice_number' => $data['manualInvoiceNumber'] ?? null,
                'less_proforma_id' => $data['lessProformaId'] ?? null,
                'advance_deduction' => $data['advanceDeduction'] ?? null,
                'notes' => $data['notes'] ?? null,
            ],
            $data['lines'],
            $request->user()?->name,
        );

        return response()->json(['data' => $this->serializeInvoice($invoice)], 201);
    }

    /**
     * Memperbarui draft invoice secara parsial (`PUT /invoices/{invoice}`).
     *
     * @param  Request  $request  Payload pembaruan camelCase
     * @param  Invoice  $invoice  Model draft invoice target
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function update(Request $request, Invoice $invoice): JsonResponse
    {
        $this->blankToNull($request, ['invoiceDate', 'notes', 'lessProformaId', 'advanceDeduction', 'manualInvoiceNumber']);

        $linesSent = array_key_exists('lines', $request->all());

        $data = $request->validate([
            'type' => ['sometimes', 'required', Rule::in(Invoice::TYPES)],
            'invoiceDate' => ['sometimes', ...self::DATE],
            'manualInvoiceNumber' => ['sometimes', 'nullable', 'string', 'max:100', self::CLEAN_TEXT],
            'lessProformaId' => ['bail', 'sometimes', 'nullable', 'uuid', 'exists:invoices,id'],
            'advanceDeduction' => ['bail', 'sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000', self::CLEAN_TEXT],
            'jobOrderId' => ['prohibited'],
            'currency' => ['prohibited'],
            'invoiceNumber' => ['prohibited'],
            'status' => ['prohibited'],
            'revision' => ['prohibited'],
            ...($linesSent ? self::lineRules() : []),
        ]);

        $header = [];

        foreach ([
            'type' => 'type',
            'invoiceDate' => 'invoice_date',
            'manualInvoiceNumber' => 'invoice_number',
            'lessProformaId' => 'less_proforma_id',
            'advanceDeduction' => 'advance_deduction',
            'notes' => 'notes',
        ] as $key => $column) {
            if (array_key_exists($key, $data)) {
                $header[$column] = $data[$key];
            }
        }

        $updated = $this->drafts->update($invoice, $header, $linesSent ? $data['lines'] : null, $request->user()?->name);

        return response()->json(['data' => $this->serializeInvoice($updated)]);
    }

    /**
     * Menghapus draft invoice (atau membatalkan draft revisi dan memulihkan versi sebelumnya).
     * `DELETE /invoices/{invoice}`.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  Invoice  $invoice  Model draft invoice target
     * @return Response 204 No Content
     */
    public function destroy(Request $request, Invoice $invoice): Response
    {
        $this->lifecycle->discardDraft($invoice, $request->user());

        return response()->noContent();
    }

    /**
     * Menerbitkan draft invoice menjadi `sent` (`POST /invoices/{invoice}/issue`).
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  Invoice  $invoice  Model draft invoice target
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function issue(Request $request, Invoice $invoice): JsonResponse
    {
        return response()->json(['data' => $this->serializeInvoice($this->lifecycle->issue($invoice, $request->user()))]);
    }

    /**
     * Menandai invoice terbit sebagai lunas (`POST /invoices/{invoice}/mark-paid`).
     *
     * @param  Request  $request  Payload `{ paidAt? }`
     * @param  Invoice  $invoice  Model invoice berstatus `sent`
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function markPaid(Request $request, Invoice $invoice): JsonResponse
    {
        $this->blankToNull($request, ['paidAt']);

        $data = $request->validate(['paidAt' => self::DATE]);

        return response()->json(['data' => $this->serializeInvoice($this->lifecycle->markPaid($invoice, $data['paidAt'] ?? null, $request->user()))]);
    }

    /**
     * Merevisi invoice berstatus `sent` menjadi `void` dan menghasilkan draft revisi baru.
     * `POST /invoices/{invoice}/revise`.
     *
     * @param  Request  $request  Payload `{ reason }`
     * @param  Invoice  $invoice  Model invoice berstatus `sent`
     * @return JsonResponse Respons JSON `{ data: ... }` draft revisi baru (201 Created)
     */
    public function revise(Request $request, Invoice $invoice): JsonResponse
    {
        if (is_string($request->input('reason'))) {
            $request->merge(['reason' => trim($request->input('reason'))]);
        }

        $data = $request->validate(['reason' => ['required', 'string', 'max:500', self::CLEAN_TEXT]]);

        return response()->json(['data' => $this->serializeInvoice($this->lifecycle->revise($invoice, $data['reason'], $request->user()))], 201);
    }

    /**
     * Membuat versi baru (`v2`, `v3`, ...) dari invoice yang ada untuk kunjungan kapal yang sama
     * dengan menyimpan snapshot baris terbaru secara langsung (`POST /invoices/{invoice}/versions`).
     */
    public function createVersion(Request $request, Invoice $invoice): JsonResponse
    {
        $this->blankToNull($request, ['invoiceDate', 'notes', 'lessProformaId', 'advanceDeduction', 'manualInvoiceNumber']);

        $data = $request->validate([
            'type' => ['sometimes', 'required', Rule::in(Invoice::TYPES)],
            'invoiceDate' => ['sometimes', ...self::DATE],
            'manualInvoiceNumber' => ['sometimes', 'nullable', 'string', 'max:100', self::CLEAN_TEXT],
            'lessProformaId' => ['bail', 'sometimes', 'nullable', 'uuid', 'exists:invoices,id'],
            'advanceDeduction' => ['bail', 'sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000', self::CLEAN_TEXT],
            ...self::lineRules(),
        ]);

        $newVersion = $this->drafts->createVersion(
            $invoice,
            [
                'type' => $data['type'] ?? $invoice->type,
                'invoice_date' => array_key_exists('invoiceDate', $data) ? $data['invoiceDate'] : $invoice->invoice_date?->format('Y-m-d'),
                'invoice_number' => array_key_exists('manualInvoiceNumber', $data) ? $data['manualInvoiceNumber'] : $invoice->invoice_number,
                'less_proforma_id' => array_key_exists('lessProformaId', $data) ? $data['lessProformaId'] : $invoice->less_proforma_id,
                'advance_deduction' => array_key_exists('advanceDeduction', $data) ? $data['advanceDeduction'] : $invoice->advance_deduction,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $invoice->notes,
            ],
            $data['lines'],
            $request->user()?->name,
        );

        return response()->json(['data' => [
            ...$this->serializeInvoice($newVersion),
            'bank_account' => $newVersion->issue_snapshot['bank'] ?? null,
            'revisions' => $this->revisions($newVersion),
        ]], 201);
    }

    // ============================================================================
    // 5. HELPER RIWAYAT REVISI & NORMALISASI INPUT (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memuat relasi detail invoice dan menyisipkan skalar `service_date` (`Y-m-d` atau
     * `null` untuk baris diskon) per baris tanpa memicu serialisasi `JobOrderItem` / `pricing_status`.
     *
     * @param  Invoice  $invoice  Model invoice target
     * @return array<string, mixed> Payload invoice terstruktur untuk respons JSON
     */
    private function serializeInvoice(Invoice $invoice): array
    {
        $invoice->load(self::WITH);
        $data = $invoice->toArray();

        $itemIds = $invoice->lines->pluck('job_order_item_id')->filter()->unique()->values()->all();
        $dates = $itemIds === []
            ? []
            : DB::table('job_order_items')->whereIn('id', $itemIds)->pluck('service_date', 'id')->all();

        foreach ($data['lines'] ?? [] as $index => $line) {
            if (! empty($line['service_date'])) {
                $data['lines'][$index]['service_date'] = substr((string) $line['service_date'], 0, 10);

                continue;
            }

            $raw = $line['job_order_item_id'] !== null ? ($dates[$line['job_order_item_id']] ?? null) : null;
            $data['lines'][$index]['service_date'] = $raw !== null ? substr((string) $raw, 0, 10) : null;
        }

        return $data;
    }

    /**
     * Mengambil seluruh versi revisi untuk nomor invoice yang sama secara berurutan.
     *
     * @param  Invoice  $invoice  Model invoice
     * @return list<array<string, mixed>> Daftar versi revisi invoice
     */
    private function revisions(Invoice $invoice): array
    {
        $columns = ['id', 'invoice_number', 'revision', 'revises_invoice_id', 'status', 'void_reason', 'voided_at', 'issued_at'];

        if ($invoice->invoice_number !== null) {
            $rows = Invoice::where('invoice_number', $invoice->invoice_number)->orderBy('revision')->get($columns);
        } else {
            // Telusuri rantai versi `revises_invoice_id` pada job order yang sama agar v1, v2, v3 selalu tampil utuh.
            $allInJobOrder = Invoice::where('job_order_id', $invoice->job_order_id)->get($columns)->keyBy('id');
            $root = $invoice;
            $guard = 0;
            while ($root->revises_invoice_id !== null && $allInJobOrder->has($root->revises_invoice_id) && $guard < 50) {
                $root = $allInJobOrder->get($root->revises_invoice_id);
                $guard++;
            }

            $chain = collect([$root]);
            $visited = [$root->id => true];
            $frontier = [$root->id];
            while ($frontier !== []) {
                $next = [];
                foreach ($allInJobOrder as $candidate) {
                    if ($candidate->revises_invoice_id !== null && in_array($candidate->revises_invoice_id, $frontier, true) && ! isset($visited[$candidate->id])) {
                        $visited[$candidate->id] = true;
                        $chain->push($candidate);
                        $next[] = $candidate->id;
                    }
                }
                $frontier = $next;
            }
            $rows = $chain->sortBy('revision')->values();
        }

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

    /**
     * Mengonversi string kosong (`''`) pada kunci tertentu di request menjadi `null`.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @param  list<string>  $keys  Daftar kunci camelCase yang dinormalisasi
     */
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
