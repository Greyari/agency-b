<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * Class InvoiceLifecycle
 * ============================================================================
 * Deskripsi: Mesin transisi status siklus hidup invoice (spec §5.3): `issue`
 *            (draft -> sent), `markPaid` (sent -> paid), `revise` (sent -> void
 *            + draft revisi baru), dan `discardDraft` (hapus draft atau pulihkan
 *            versi induk bila revisi dibatalkan).
 *
 * ALUR KERJA (LIFECYCLE TRANSACTION FLOW):
 * 1. Setiap transisi berjalan dalam satu `DB::transaction()` dan langsung mengunci
 *    baris `Invoice` (`lockForUpdate()`) agar dua pemanggil bersamaan tidak membaca
 *    status lama.
 * 2. Pada `issue()`: seluruh validasi (baris item, total > 0, profil perusahaan,
 *    rekening bank default, batas anti over-billing) dieksekusi SEBELUM meminta
 *    nomor urut dari `DocumentNumbers` agar kegagalan tidak membakar nomor.
 * ============================================================================
 */
final class InvoiceLifecycle
{
    /**
     * Inisialisasi layanan siklus hidup invoice.
     *
     * @param  InvoiceBilling  $billing  Layanan pengecekan batas penagihan & penguncian item
     * @param  DocumentNumbers  $numbers  Alokator nomor urut dokumen tahunan
     * @param  CompanyProfile  $profile  Layanan profil perusahaan untuk snapshot penerbitan
     */
    public function __construct(
        private readonly InvoiceBilling $billing,
        private readonly DocumentNumbers $numbers,
        private readonly CompanyProfile $profile,
    ) {}

    // ============================================================================
    // 1. PENERBITAN, PELUNASAN, REVISI & PEMBATALAN DRAFT (TRANSITIONS)
    // ============================================================================

    /**
     * Menerbitkan draft invoice menjadi `sent`. Revisi mempertahankan nomor induknya
     * meski tanggal berpindah bulan; hanya tanggal, jatuh tempo, bank, snapshot, dan
     * penerbit yang ditulis baru.
     *
     * @param  Invoice  $invoice  Invoice berstatus `draft`
     * @param  User  $by  Pengguna penerbit
     * @return Invoice Invoice berstatus `sent` dengan `issue_snapshot`
     *
     * @throws ValidationException Jika syarat penerbitan tidak terpenuhi
     */
    public function issue(Invoice $invoice, User $by): Invoice
    {
        return DB::transaction(function () use ($invoice, $by) {
            // [Tahap 1] Kunci invoice dan pastikan status masih draft
            $locked = $this->lock($invoice);

            if ($locked->status !== 'draft') {
                $this->fail('status', 'Only a draft can be issued.');
            }

            // [Tahap 2] Validasi keberadaan item tagihan, total positif, profil perusahaan, dan rekening bank
            $lines = $locked->lines()->get();
            $itemLines = $lines->whereNotNull('job_order_item_id');
            $billableLines = $lines->filter(
                fn ($l) => $l->job_order_item_id !== null
                    || (in_array($l->line_kind, ['item', 'sub_item', 'handling_fee'], true) && Money::of($l->amount ?? 0)->isPositive()),
            );

            if ($billableLines->isEmpty()) {
                $this->fail('lines', 'An invoice needs at least one billable item.');
            }

            $subtotal = Money::sum($lines->pluck('amount'));

            if (! $subtotal->isPositive()) {
                $this->fail('lines', 'The total of an invoice must be more than zero.');
            }

            if ($locked->type !== 'proforma' && $locked->advance_deduction !== null) {
                if (! $subtotal->minus(Money::of($locked->advance_deduction))->isPositive()) {
                    $this->fail('lines', 'The total after advance deduction must be more than zero.');
                }
            }

            $profile = $this->profile->get();

            if (blank($profile['name'])) {
                $this->fail('company_profile', 'Fill in the company profile first: Settings, Billing.');
            }

            $bank = BankAccount::where('currency', $locked->currency)->where('is_default', true)->where('is_active', true)->first();

            if ($bank === null) {
                $this->fail('bank_account', "No default bank account for {$locked->currency}. An administrator adds one under Settings, Billing.");
            }

            // [Tahap 3] Kunci item job sheet (bila ada) dan pastikan tidak terjadi over-billing
            $items = $itemLines->isNotEmpty()
                ? $this->billing->lockItems($itemLines->pluck('job_order_item_id')->all())
                : collect();

            if ($itemLines->isNotEmpty()) {
                if ($locked->type === 'proforma') {
                    $sumByItem = [];
                    foreach ($itemLines as $line) {
                        $sumByItem[$line->job_order_item_id] = ($sumByItem[$line->job_order_item_id] ?? BigDecimal::zero())->plus(Money::of($line->amount));
                    }

                    foreach ($sumByItem as $itemId => $amount) {
                        if ($amount->isGreaterThan(Money::of($items[$itemId]->billing_amount ?? 0))) {
                            $this->fail('lines', 'These items would be billed for more than their billing amount: '.$items[$itemId]->description.'.');
                        }
                    }
                } else {
                    // This invoice's own lines are in the sum already, because a draft counts.
                    $this->billing->assertFits($items, [], null, 'lines');
                }
            }

            // [Tahap 4] Sinkronkan qty/unit_price baris, alokasikan nomor (kecuali proforma), dan bekukan snapshot
            $jobOrder = $locked->jobOrder;
            $client = $jobOrder->client()->withTrashed()->first();
            $vessel = $jobOrder->vessel()->withTrashed()->first();

            $date = $locked->invoice_date ?? Carbon::parse(Carbon::now(DocumentNumbers::TIMEZONE)->toDateString());
            $days = $client?->payment_terms_days;

            foreach ($itemLines as $line) {
                $item = $items[$line->job_order_item_id];

                if ($line->line_kind !== 'handling_fee') {
                    $line->qty = $item->qty;
                    $line->unit_price = $item->unit_price;
                    $line->save();
                }
            }

            // Proforma never consumes an official AST.INV sequence number.
            if ($locked->type !== 'proforma' && $locked->invoice_number === null) {
                $locked->invoice_number = Invoice::formatNumber(
                    $this->numbers->next(DocumentNumbers::INVOICE, (int) $date->format('Y')),
                    $date,
                );
            }

            $locked->status = 'sent';
            $locked->invoice_date = $date;
            $locked->due_date = $days === null ? null : $date->copy()->addDays($days);
            $locked->bank_account_id = $bank->id;
            $locked->issued_at = now();
            $locked->issued_by = $by->id;
            $locked->updated_by = $by->name;
            $locked->issue_snapshot = [
                'company' => $profile,
                'client' => InvoiceSnapshot::client($jobOrder, $client),
                'job_order' => InvoiceSnapshot::jobOrder($jobOrder, $vessel),
                'bank' => InvoiceSnapshot::bank($bank),
            ];
            $locked->save();

            Audit::record(Audit::DATA, 'invoice.issued', 'Invoice issued', $locked, ['display_number' => $locked->display_number], $by);

            return $locked->fresh();
        });
    }

    /**
     * Menandai invoice berstatus `sent` menjadi `paid` (final). Tanggal bayar opsional
     * disimpan pada pukul 12:00 WIB dan dikonversi ke UTC agar hari kalender stabil.
     *
     * @param  Invoice  $invoice  Invoice berstatus `sent`
     * @param  string|null  $paidAt  Tanggal pembayaran `Y-m-d` (atau null untuk sekarang)
     * @param  User  $by  Pengguna pencatat pelunasan
     * @return Invoice Invoice berstatus `paid`
     *
     * @throws ValidationException Jika status bukan `sent` atau tanggal tidak valid
     */
    public function markPaid(Invoice $invoice, ?string $paidAt, User $by): Invoice
    {
        return DB::transaction(function () use ($invoice, $paidAt, $by) {
            // [Tahap 1] Kunci invoice dan verifikasi status sent
            $locked = $this->lock($invoice);

            if ($locked->status !== 'sent') {
                $this->fail('status', 'Only a sent invoice can be marked paid.');
            }

            // [Tahap 2] Validasi rentang tanggal bayar terhadap tanggal invoice dan hari ini (WIB)
            if ($paidAt !== null) {
                if ($paidAt < $locked->invoice_date->toDateString()) {
                    $this->fail('paidAt', 'The payment date cannot be before the invoice date.');
                }

                if ($paidAt > Carbon::now(DocumentNumbers::TIMEZONE)->toDateString()) {
                    $this->fail('paidAt', 'The payment date cannot be in the future.');
                }
            }

            // [Tahap 3] Catat pembayaran pelunasan untuk sisa saldo (bila > 0), simpan status paid, dan catat audit
            $locked->load('lines');
            $remaining = Money::of($locked->total)->minus(Money::sum($locked->payments()->pluck('amount')));

            if ($remaining->isPositive()) {
                InvoicePayment::create([
                    'invoice_id' => $locked->id,
                    'payment_date' => $paidAt ?? Carbon::now(DocumentNumbers::TIMEZONE)->toDateString(),
                    'amount' => Money::format($remaining),
                    'bank_account_id' => $locked->bank_account_id,
                    'reference' => 'Full settlement',
                    'recorded_by' => $by->id,
                ]);
            }

            $locked->status = 'paid';
            $locked->paid_at = $paidAt === null ? now() : Carbon::parse($paidAt.' 12:00:00', DocumentNumbers::TIMEZONE)->utc();
            $locked->updated_by = $by->name;
            $locked->save();

            Audit::record(Audit::DATA, 'invoice.paid', 'Invoice marked paid', $locked, ['display_number' => $locked->display_number], $by);

            return $locked->fresh();
        });
    }

    /**
     * Merevisi invoice berstatus `sent`: menandai versi lama sebagai `void` beserta alasan,
     * lalu membuat draft baru dengan nomor induk sama, `revision + 1`, dan salinan baris.
     *
     * @param  Invoice  $invoice  Invoice berstatus `sent`
     * @param  string  $reason  Alasan revisi
     * @param  User  $by  Pengguna pembuat revisi
     * @return Invoice Draft revisi baru
     *
     * @throws ValidationException Jika invoice berstatus `paid` atau bukan `sent`
     */
    public function revise(Invoice $invoice, string $reason, User $by): Invoice
    {
        return DB::transaction(function () use ($invoice, $reason, $by) {
            // [Tahap 1] Kunci invoice dan pastikan status sent (paid tidak dapat direvisi)
            $locked = $this->lock($invoice);

            if ($locked->status === 'paid') {
                $this->fail('status', 'A paid invoice cannot be revised.');
            }

            if ($locked->status !== 'sent') {
                $this->fail('status', 'Only a sent invoice can be revised.');
            }

            // [Tahap 2] Kunci item terkait dan void-kan invoice versi saat ini
            $lines = $locked->lines()->get();
            $this->billing->lockItems($lines->whereNotNull('job_order_item_id')->pluck('job_order_item_id')->all());

            $locked->updated_by = $by->name;
            $locked->update(['status' => 'void', 'voided_at' => now(), 'void_reason' => $reason]);

            // [Tahap 3] Buat draft revisi baru yang menyalin seluruh baris dari versi sebelumnya
            $draft = new Invoice([
                ...$locked->only(['job_order_id', 'type', 'currency', 'invoice_date', 'less_proforma_id', 'advance_deduction', 'notes']),
                'status' => 'draft',
                'invoice_number' => $locked->invoice_number,
                'revision' => $locked->revision + 1,
                'revises_invoice_id' => $locked->id,
            ]);
            $draft->created_by = $by->name;
            $draft->save();

            $clonedByOldId = [];
            foreach ($lines as $line) {
                $clonedByOldId[$line->id] = $draft->lines()->create($line->only([
                    'job_order_item_id', 'line_kind', 'service_date', 'crew_name', 'formula_text',
                    'discount_pct', 'description', 'qty', 'unit_price', 'amount', 'category_id', 'sort_order',
                ]));
            }

            foreach ($lines as $line) {
                if ($line->parent_line_id !== null && isset($clonedByOldId[$line->parent_line_id])) {
                    $clonedByOldId[$line->id]->update(['parent_line_id' => $clonedByOldId[$line->parent_line_id]->id]);
                }
            }

            Audit::record(Audit::DATA, 'invoice.revised', 'Invoice revised', $locked, [
                'reason' => $reason,
                'display_number' => $locked->display_number,
                'revision_display_number' => $draft->display_number,
            ], $by);

            return $draft->fresh();
        });
    }

    /**
     * Menghapus draft secara permanen. Bila draft tersebut adalah revisi, invoice induknya
     * dipulihkan kembali ke status `sent` setelah memastikan tidak terjadi over-billing.
     *
     * @param  Invoice  $invoice  Draft invoice target
     * @param  User  $by  Pengguna penghapus draft
     *
     * @throws ValidationException Jika bukan draft atau pemulihan induk memicu over-billing
     */
    public function discardDraft(Invoice $invoice, User $by): void
    {
        DB::transaction(function () use ($invoice, $by) {
            // [Tahap 1] Kunci draft dan invoice induk (urut ID untuk mencegah deadlock)
            $rows = Invoice::whereIn('id', array_filter([$invoice->id, $invoice->revises_invoice_id]))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $draft = $rows->get($invoice->id) ?? throw (new ModelNotFoundException)->setModel(Invoice::class, [$invoice->id]);

            if ($draft->status !== 'draft') {
                $this->fail('status', 'Only a draft can be deleted.');
            }

            $parent = $draft->revises_invoice_id === null ? null : $rows->get($draft->revises_invoice_id);

            if ($draft->revises_invoice_id !== null && $parent?->status !== 'void') {
                $this->fail('invoice', 'The previous version of this draft is not void, so it cannot be restored.');
            }

            // [Tahap 2] Verifikasi porsi baris invoice induk masih muat sebelum dipulihkan
            if ($parent !== null && $parent->type !== 'proforma') {
                $parentLines = $parent->lines()->whereNotNull('job_order_item_id')->get();

                /** @var array<string, BigDecimal> $amounts */
                $amounts = [];
                foreach ($parentLines as $line) {
                    $amounts[$line->job_order_item_id] = ($amounts[$line->job_order_item_id] ?? BigDecimal::zero())->plus(Money::of($line->amount));
                }

                // The check sees billed without this draft (and without the void parent), plus what the parent would bill again.
                $this->billing->assertFits($this->billing->lockItems(array_keys($amounts)), $amounts, $draft->id, 'invoice');
            }

            // [Tahap 3] Hapus draft beserta barisnya, lalu pulihkan induk ke sent bila ada
            $draft->lines()->get()->each->delete();
            $draft->delete();

            if ($parent !== null) {
                $parent->updated_by = $by->name;
                $parent->update(['status' => 'sent', 'voided_at' => null, 'void_reason' => null]);

                Audit::record(Audit::DATA, 'invoice.revision_discarded', 'Revision draft discarded', $parent, ['display_number' => $parent->display_number], $by);
            }
        });
    }

    // ============================================================================
    // 2. HELPER PENGUNCIAN & ERROR VALIDASI (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Mengunci baris `Invoice` dengan `FOR UPDATE`.
     *
     * @param  Invoice  $invoice  Invoice target
     * @return Invoice Instance invoice terkunci
     */
    private function lock(Invoice $invoice): Invoice
    {
        return Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Melempar `ValidationException` untuk satu kunci field.
     *
     * @param  string  $key  Kunci field validasi
     * @param  string  $message  Pesan kesalahan
     */
    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => [$message]]);
    }
}
