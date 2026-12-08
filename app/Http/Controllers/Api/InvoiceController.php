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
    private const JOB_ORDER = 'jobOrder:id,jo_number,vessel_name,owner_id,owner_name,currency,status';

    /** Daftar relasi eager-load standar detail invoice. */
    private const WITH = [self::JOB_ORDER, 'lines.category:id,name', 'issuer:id,name'];

    /** PostgreSQL menolak byte NUL dan UTF-8 rusak (22021); modifier `u` menegakkannya di validasi. */
    private const CLEAN_TEXT = 'regex:/^[^\x00]*$/u';

    /** `date_format` menerima 0000-01-01 yang ditolak PostgreSQL (22008). */
    private const DATE = ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'];

    /** Aturan validasi bersama untuk payload array `lines`. */
    private const LINE_RULES = [
        // `list`: the keys become sort_order, and a named key would be a 22P02.
        'lines' => ['present', 'array', 'list', 'max:'.Invoice::MAX_LINES],
        'lines.*' => ['array'],
        'lines.*.jobOrderItemId' => ['bail', 'nullable', 'uuid'],
        'lines.*.description' => ['nullable', 'string', 'max:2000', self::CLEAN_TEXT],
        'lines.*.amount' => ['nullable', 'numeric', 'min:-9999999999999.99', 'max:9999999999999.99', 'decimal:0,2'],
        'lines.*.percent' => ['nullable', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
    ];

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
        $invoice->load(self::WITH);

        return response()->json(['data' => [
            ...$invoice->toArray(),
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

    /**
     * Memperbarui draft invoice secara parsial (`PUT /invoices/{invoice}`).
     *
     * @param  Request  $request  Payload pembaruan camelCase
     * @param  Invoice  $invoice  Model draft invoice target
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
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
        return response()->json(['data' => $this->lifecycle->issue($invoice, $request->user())->load(self::WITH)]);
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

        return response()->json(['data' => $this->lifecycle->markPaid($invoice, $data['paidAt'] ?? null, $request->user())->load(self::WITH)]);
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

        return response()->json(['data' => $this->lifecycle->revise($invoice, $data['reason'], $request->user())->load(self::WITH)], 201);
    }

    // ============================================================================
    // 5. HELPER RIWAYAT REVISI & NORMALISASI INPUT (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Mengambil seluruh versi revisi untuk nomor invoice yang sama secara berurutan.
     *
     * @param  Invoice  $invoice  Model invoice
     * @return list<array<string, mixed>> Daftar versi revisi invoice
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
