<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Services\InvoiceBilling;
use App\Services\InvoiceDrafts;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * Class BillingSheetSyncController
 * ============================================================================
 * Deskripsi: Controller sinkronisasi 1-klik Live Billing Sheet (`sync-billing-sheet`)
 *            serta pembanding perubahan sejak revisi terbit terakhir (`billing-diff`)
 *            untuk menandai baris baru/berubah berwarna kuning di antarmuka web.
 *
 * ALUR KERJA (1-SCREEN BILLING SYNC & DIFF):
 * 1. `sync()` : Mengambil seluruh item job sheet berurutan (`sort_order`) yang
 *               sudah siap ditagih (`ready`) & masih tersisa untuk ditagih, lalu
 *               membuat atau memperbarui draft invoice melalui `InvoiceDrafts`.
 * 2. `diff()` : Membandingkan seluruh `job_order_items` aktif terhadap invoice
 *               terbit (`sent`/`paid`) terbaru milik job order tersebut, dan
 *               mengembalikan `added_item_ids` + `changed_item_ids`.
 * ============================================================================
 */
class BillingSheetSyncController extends Controller
{
    private const DATE = ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'];

    public function __construct(
        private readonly InvoiceDrafts $drafts,
        private readonly InvoiceBilling $billing,
    ) {}

    /**
     * Menyinkronkan seluruh baris Billing Sheet saat ini menjadi draft invoice baru
     * atau memperbarui draft invoice yang sedang aktif (`POST /job-orders/{jobOrder}/sync-billing-sheet`).
     */
    public function sync(Request $request, JobOrder $jobOrder): JsonResponse
    {
        $data = $request->validate([
            'invoiceId' => ['bail', 'nullable', 'uuid', 'exists:invoices,id'],
            'type' => ['nullable', Rule::in(Invoice::TYPES)],
            'invoiceDate' => self::DATE,
            'notes' => ['nullable', 'string', 'max:5000'],
            'lessProformaId' => ['bail', 'nullable', 'uuid', 'exists:invoices,id'],
            'advanceDeduction' => ['bail', 'nullable', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'],
        ]);

        $target = null;

        if (! empty($data['invoiceId'])) {
            $target = Invoice::whereKey($data['invoiceId'])->firstOrFail();

            if ($target->job_order_id !== $jobOrder->id) {
                throw ValidationException::withMessages(['invoiceId' => ['This invoice does not belong to this job order.']]);
            }

            if ($target->status !== 'draft') {
                throw ValidationException::withMessages(['invoiceId' => ['Only a draft invoice can be synced; create a new revision first.']]);
            }
        }

        $type = $data['type'] ?? $target?->type ?? 'pre_departure';
        $items = $jobOrder->items()
            ->with('serviceItem:id,pricing_type')
            ->orderBy('sort_order')->orderBy('service_date')->orderBy('created_at')->orderBy('id')
            ->get();

        $billed = $type === 'proforma'
            ? array_fill_keys($items->pluck('id')->all(), BigDecimal::zero())
            : $this->billing->billedByItem($items->pluck('id')->all(), $target?->id);

        $linesPayload = [];

        foreach ($items as $item) {
            if ($item->pricing_status !== 'ready' || $item->billing_amount === null) {
                continue;
            }

            $left = Money::of($item->billing_amount)->minus($billed[$item->id] ?? BigDecimal::zero());

            if ($left->isPositive()) {
                $linesPayload[] = ['jobOrderItemId' => $item->id];
            }
        }

        if ($linesPayload === []) {
            throw ValidationException::withMessages(['lines' => ['No priced unbilled items are available to sync.']]);
        }

        $userName = $request->user()?->name;

        if ($target !== null) {
            $header = [];

            foreach ([
                'type' => 'type',
                'invoiceDate' => 'invoice_date',
                'notes' => 'notes',
                'lessProformaId' => 'less_proforma_id',
                'advanceDeduction' => 'advance_deduction',
            ] as $key => $column) {
                if (array_key_exists($key, $data)) {
                    $header[$column] = $data[$key];
                }
            }

            $invoice = $this->drafts->update($target, $header, $linesPayload, $userName);
            $status = 200;
        } else {
            $invoice = $this->drafts->create(
                $jobOrder,
                [
                    'type' => $type,
                    'invoice_date' => $data['invoiceDate'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'less_proforma_id' => $data['lessProformaId'] ?? null,
                    'advance_deduction' => $data['advanceDeduction'] ?? null,
                ],
                $linesPayload,
                $userName,
            );
            $status = 201;
        }

        return response()->json(['data' => $this->serializeInvoice($invoice)], $status);
    }

    /**
     * Membandingkan item job sheet saat ini dengan invoice terbit terbaru (`sent` / `paid`)
     * untuk menyoroti baris tambahan atau yang berubah dengan highlight kuning di UI web.
     */
    public function diff(JobOrder $jobOrder): JsonResponse
    {
        $base = Invoice::query()
            ->where('job_order_id', $jobOrder->id)
            ->whereIn('status', ['sent', 'paid'])
            ->orderByDesc('issued_at')
            ->orderByDesc('revision')
            ->orderByDesc('created_at')
            ->first();

        if ($base === null) {
            return response()->json([
                'data' => [
                    'base_invoice_id' => null,
                    'base_display_number' => null,
                    'added_item_ids' => [],
                    'changed_item_ids' => [],
                ],
            ]);
        }

        $baseLinesByItem = $base->lines()->get()->whereNotNull('job_order_item_id')->groupBy('job_order_item_id');
        $items = $jobOrder->items()->orderBy('sort_order')->orderBy('service_date')->orderBy('created_at')->get();

        $added = [];
        $changed = [];

        foreach ($items as $item) {
            /** @var Collection<int, InvoiceLine>|null $itemLines */
            $itemLines = $baseLinesByItem->get($item->id);

            if ($itemLines === null || $itemLines->isEmpty()) {
                $added[] = $item->id;

                continue;
            }

            if ($this->itemChangedSinceBase($item, $itemLines)) {
                $changed[] = $item->id;
            }
        }

        return response()->json([
            'data' => [
                'base_invoice_id' => $base->id,
                'base_display_number' => $base->display_number,
                'added_item_ids' => $added,
                'changed_item_ids' => $changed,
            ],
        ]);
    }

    /**
     * Mendeteksi apakah nominal tagihan atau detail tampilan item berubah dibanding baris invoice dasar.
     *
     * @param  Collection<int, InvoiceLine>  $itemLines
     */
    private function itemChangedSinceBase(JobOrderItem $item, Collection $itemLines): bool
    {
        if ($item->billing_amount === null) {
            return true;
        }

        $billedSum = Money::sum($itemLines->pluck('amount'));

        if (! $billedSum->isEqualTo(Money::of($item->billing_amount))) {
            return true;
        }

        $mainLine = $itemLines->first(fn (InvoiceLine $l) => ($l->line_kind ?? 'item') !== 'handling_fee') ?? $itemLines->first();

        if ($mainLine === null) {
            return true;
        }

        if ($mainLine->description !== $item->description) {
            return true;
        }

        if (($mainLine->formula_text ?? null) !== ($item->formula_text ?? null)) {
            return true;
        }

        if ($mainLine->qty !== null && $item->qty !== null && ! Money::of($mainLine->qty)->isEqualTo(Money::of($item->qty))) {
            return true;
        }

        $lineDate = $mainLine->service_date?->format('Y-m-d');
        $itemDate = $item->service_date?->format('Y-m-d');

        return $lineDate !== null && $itemDate !== null && $lineDate !== $itemDate;
    }

    /**
     * Memproyeksikan invoice tersinkron dengan format seragam `InvoiceController`.
     *
     * @return array<string, mixed>
     */
    private function serializeInvoice(Invoice $invoice): array
    {
        $invoice->load([
            'jobOrder:id,jo_number,vessel_name,secondary_vessel_name,call_type,subject,owner_id,owner_name,currency,status',
            'lines.category:id,name',
            'issuer:id,name',
            'lessProforma:id,invoice_number,revision,type,status',
            'payments.bankAccount:id,bank_name,account_number,currency',
            'payments.recorder:id,name',
        ]);

        $data = $invoice->toArray();
        $itemIds = $invoice->lines->pluck('job_order_item_id')->filter()->unique()->values()->all();
        $dates = $itemIds === [] ? [] : DB::table('job_order_items')->whereIn('id', $itemIds)->pluck('service_date', 'id')->all();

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
}
