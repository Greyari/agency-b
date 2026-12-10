<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\DocumentNumbers;
use App\Support\Audit;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * Class InvoicePaymentController
 * ============================================================================
 * Deskripsi: Controller pencatatan pembayaran cicilan / termin invoice
 *            (`GET /invoices/{invoice}/payments`, `POST /invoices/{invoice}/payments`,
 *            `DELETE /invoice-payments/{payment}`).
 *
 * ALUR KERJA (INSTALLMENT FLOW):
 * 1. `index()`   : Daftar pembayaran urut kronologis + ringkasan total/terbayar/sisa.
 * 2. `store()`   : Kunci baris `Invoice`, tolak bila draft/void atau melebihi
 *                  `balance_due`, simpan pembayaran, dan otomatis ubah status ke
 *                  `paid` apabila total pembayaran telah melunasi `total`.
 * 3. `destroy()` : Kunci baris `Invoice`, hapus pembayaran, dan kembalikan status
 *                  dari `paid` ke `sent` apabila saldo tersisa menjadi > 0.
 * ============================================================================
 */
class InvoicePaymentController extends Controller
{
    private const DATE = ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'];

    /**
     * Menampilkan daftar cicilan pembayaran pada invoice beserta ringkasan saldo.
     */
    public function index(Invoice $invoice): JsonResponse
    {
        $invoice->load(['lines', 'payments.bankAccount:id,bank_name,account_number,currency', 'payments.recorder:id,name']);

        return response()->json([
            'data' => $invoice->payments,
            'meta' => [
                'currency' => $invoice->currency,
                'total' => $invoice->total,
                'paid_amount' => $invoice->paid_amount,
                'balance_due' => $invoice->balance_due,
            ],
        ]);
    }

    /**
     * Mencatat satu pembayaran cicilan pada invoice terbit (`can_do:invoices.issue`).
     */
    public function store(Request $request, Invoice $invoice): JsonResponse
    {
        $data = $request->validate([
            'paymentDate' => self::DATE,
            'amount' => ['bail', 'required', 'numeric', 'gt:0', 'max:9999999999999.99', 'decimal:0,2'],
            'bankAccountId' => ['bail', 'nullable', 'uuid', Rule::exists('bank_accounts', 'id')],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($data['paymentDate'] > Carbon::now(DocumentNumbers::TIMEZONE)->toDateString()) {
            throw ValidationException::withMessages(['paymentDate' => ['The payment date cannot be in the future.']]);
        }

        $user = $request->user();

        [$payment, $updatedInvoice] = DB::transaction(function () use ($invoice, $data, $user) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['sent', 'paid'], true)) {
                throw ValidationException::withMessages(['status' => ['Payments can only be recorded on issued invoices.']]);
            }

            $locked->load('lines');
            $total = Money::of($locked->total);
            $paidSoFar = Money::sum($locked->payments()->pluck('amount'));
            $balance = $total->minus($paidSoFar);
            $incoming = Money::of($data['amount']);

            if (! $balance->isPositive() || $incoming->isGreaterThan($balance)) {
                $maxStr = Money::format($balance->isPositive() ? $balance : BigDecimal::zero());
                throw ValidationException::withMessages(['amount' => ["Payment amount exceeds the remaining balance due ({$maxStr})."]]);
            }

            $payment = InvoicePayment::create([
                'invoice_id' => $locked->id,
                'payment_date' => $data['paymentDate'],
                'amount' => Money::format($incoming),
                'bank_account_id' => $data['bankAccountId'] ?? null,
                'reference' => filled($data['reference'] ?? null) ? trim((string) $data['reference']) : null,
                'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                'recorded_by' => $user?->id,
            ]);

            $newPaid = $paidSoFar->plus($incoming);

            if ($total->isPositive() && $newPaid->isGreaterThanOrEqualTo($total)) {
                $locked->status = 'paid';
                $locked->paid_at = Carbon::parse($data['paymentDate'].' 12:00:00', DocumentNumbers::TIMEZONE)->utc();
                $locked->updated_by = $user?->name;
                $locked->save();
            }

            Audit::record(Audit::DATA, 'invoice.payment_recorded', 'Invoice payment recorded', $locked, [
                'display_number' => $locked->display_number,
                'amount' => $payment->amount,
                'payment_date' => $data['paymentDate'],
                'reference' => $payment->reference,
            ], $user);

            $payment->load(['bankAccount:id,bank_name,account_number,currency', 'recorder:id,name']);

            return [$payment, $locked->fresh(['lines', 'payments'])];
        });

        return response()->json([
            'data' => $payment,
            'invoice' => [
                'id' => $updatedInvoice->id,
                'status' => $updatedInvoice->status,
                'paid_at' => $updatedInvoice->paid_at,
                'total' => $updatedInvoice->total,
                'paid_amount' => $updatedInvoice->paid_amount,
                'balance_due' => $updatedInvoice->balance_due,
            ],
        ], 201);
    }

    /**
     * Menghapus satu pembayaran cicilan dan membuka kembali status `sent` bila saldo tersisa > 0 (`can_do:invoices.issue`).
     */
    public function destroy(Request $request, InvoicePayment $payment): Response
    {
        $user = $request->user();

        DB::transaction(function () use ($payment, $user): void {
            $locked = Invoice::whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['sent', 'paid'], true)) {
                throw ValidationException::withMessages(['status' => ['Payments can only be removed from sent or paid invoices.']]);
            }

            $amount = $payment->amount;
            $payment->delete();

            $locked->load('lines');
            $newPaid = Money::sum($locked->payments()->pluck('amount'));

            if ($locked->status === 'paid' && $newPaid->isLessThan(Money::of($locked->total))) {
                $locked->status = 'sent';
                $locked->paid_at = null;
                $locked->updated_by = $user?->name;
                $locked->save();
            }

            Audit::record(Audit::DATA, 'invoice.payment_deleted', 'Invoice payment removed', $locked, [
                'display_number' => $locked->display_number,
                'amount' => $amount,
            ], $user);
        });

        return response()->noContent();
    }
}
