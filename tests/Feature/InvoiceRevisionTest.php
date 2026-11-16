<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\User;
use App\Services\InvoiceBilling;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/** Spec §5.3: a sent invoice is revised, never edited. The old version goes void, a new draft carries the number with -R1. */
final class InvoiceRevisionTest extends TestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

    private User $user;

    private JobOrder $jo;

    private JobOrderItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->actAs('Admin');
        $this->jo = $this->jobOrderFor($this->client('Acme Shipping'));
        $this->billingSetup();
        $this->item = $this->readyItem($this->jo, '100.00', ['description' => 'Towage', 'qty' => '2.000', 'unit_price' => '50.00']);
    }

    private function sent(array $over = []): Invoice
    {
        return $this->sentInvoice($this->jo, [$this->billLine($this->item)], array_merge(['invoiceDate' => '2026-03-01', 'notes' => 'Original'], $over));
    }

    private function revise(Invoice|string $invoice, ?string $reason = 'Client asked for a discount'): TestResponse
    {
        $id = $invoice instanceof Invoice ? $invoice->id : $invoice;

        return $this->postJson("/api/v1/invoices/{$id}/revise", $reason === null ? [] : ['reason' => $reason]);
    }

    private function billed(): string
    {
        return Money::format(app(InvoiceBilling::class)->billedByItem([$this->item->id])[$this->item->id]);
    }

    /* ── revising ──────────────────────────────────────────────────────────── */

    public function test_revising_voids_the_old_version_and_opens_a_draft_with_the_same_number(): void
    {
        $sent = $this->sent();
        $this->travel(5)->days();
        $oldLine = InvoiceLine::where('invoice_id', $sent->id)->sole();

        $draftId = $this->revise($sent)
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.invoice_number', '0001/AST.INV/III/2026')
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.display_number', '0001/AST.INV/III/2026-R1')
            ->assertJsonPath('data.revises_invoice_id', $sent->id)
            ->assertJsonPath('data.type', 'pre_departure')
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.invoice_date', '2026-03-01')
            ->assertJsonPath('data.notes', 'Original')
            // What only an issue writes starts empty.
            ->assertJsonPath('data.due_date', null)
            ->assertJsonPath('data.bank_account_id', null)
            ->assertJsonPath('data.issued_at', null)
            ->assertJsonPath('data.issued_by', null)
            ->assertJsonPath('data.issuer', null)
            ->assertJsonPath('data.lines.0.job_order_item_id', $this->item->id)
            ->assertJsonPath('data.lines.0.description', 'Towage')
            ->assertJsonPath('data.lines.0.qty', '2.000')
            ->assertJsonPath('data.lines.0.unit_price', '50.00')
            ->assertJsonPath('data.lines.0.amount', '100.00')
            ->assertJsonPath('data.lines.0.category_id', $this->item->category_id)
            ->assertJsonPath('data.total', '100.00')
            ->json('data.id');

        $old = $sent->fresh();
        $this->assertSame('void', $old->status);
        $this->assertSame('Client asked for a discount', $old->void_reason);
        $this->assertNotNull($old->voided_at);
        $this->assertSame($oldLine->id, InvoiceLine::where('invoice_id', $old->id)->sole()->id, 'the void version keeps its lines');
        $this->assertNotNull($old->issue_snapshot, 'and what was printed');
        $this->assertNull(Invoice::findOrFail($draftId)->issue_snapshot);

        $this->assertSame('100.00', $this->billed(), 'the draft bills what the void version no longer does');
    }

    public function test_revising_is_on_the_trail_with_the_reason_and_both_numbers(): void
    {
        $sent = $this->sent();

        $this->revise($sent, 'A typo')->assertCreated();

        $row = Activity::where('event', 'invoice.revised')->sole();
        $this->assertSame('data', $row->log_name);
        $this->assertSame((string) $this->user->id, (string) $row->causer_id);
        $this->assertSame('A typo', $row->properties['reason']);
        $this->assertSame('0001/AST.INV/III/2026', $row->properties['display_number']);
        $this->assertSame('0001/AST.INV/III/2026-R1', $row->properties['revision_display_number']);
    }

    /** @return array<string, array{0: ?string}> */
    public static function badReasons(): array
    {
        return ['missing' => [null], 'blank' => ['   '], 'too long' => ['long']];
    }

    #[DataProvider('badReasons')]
    public function test_a_revision_needs_a_reason(?string $reason): void
    {
        $sent = $this->sent();

        $this->revise($sent, $reason === 'long' ? str_repeat('x', 501) : $reason)->assertUnprocessable()->assertJsonValidationErrors(['reason']);

        $this->assertSame('sent', $sent->fresh()->status);
        $this->assertSame(1, Invoice::count());
    }

    public function test_a_reason_of_exactly_500_characters_after_trimming_is_accepted(): void
    {
        $this->revise($this->sent(), '  '.str_repeat('x', 500).'  ')->assertCreated();
    }

    public function test_a_draft_cannot_be_revised(): void
    {
        $id = $this->postDraft($this->jo, [$this->billLine($this->item)])->json('data.id');

        $this->revise($id)->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_a_paid_invoice_cannot_be_revised_and_says_so(): void
    {
        $sent = $this->sent();
        $this->postJson("/api/v1/invoices/{$sent->id}/mark-paid")->assertOk();

        $this->revise($sent)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status'])
            ->assertJsonPath('errors', fn (array $errors) => $errors['status'][0] === 'A paid invoice cannot be revised.');
    }

    public function test_a_void_version_cannot_be_revised_again(): void
    {
        $sent = $this->sent();
        $this->revise($sent)->assertCreated();

        $this->revise($sent)->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->assertSame(2, Invoice::count());
    }

    public function test_finance_revises_and_ops_does_not(): void
    {
        $sent = $this->sent();

        $this->actAs('Ops');
        $this->revise($sent)->assertForbidden();

        $this->actAs('Finance');
        $this->revise($sent)->assertCreated();
    }

    /* ── editing the revision draft ────────────────────────────────────────── */

    public function test_the_draft_can_take_a_discount_a_smaller_portion_or_lose_a_line(): void
    {
        $other = $this->readyItem($this->jo, '50.00', ['description' => 'Launch']);
        $sent = $this->sentInvoice($this->jo, [$this->billLine($this->item), $this->billLine($other)], ['invoiceDate' => '2026-03-01']);
        $draftId = $this->revise($sent)->assertCreated()->assertJsonPath('data.total', '150.00')->json('data.id');

        // A discount.
        $this->putJson("/api/v1/invoices/{$draftId}", ['lines' => [
            $this->billLine($this->item), $this->billLine($other), ['description' => 'Goodwill', 'amount' => '-15.00'],
        ]])->assertOk()->assertJsonPath('data.total', '135.00');

        // A smaller portion: only its own line counts itself out, so 60.00 fits.
        $this->putJson("/api/v1/invoices/{$draftId}", ['lines' => [$this->billLine($this->item, '60.00'), $this->billLine($other)]])
            ->assertOk()->assertJsonPath('data.total', '110.00');
        $this->assertSame('60.00', $this->billed());

        // A line removed and billed on another draft.
        $this->putJson("/api/v1/invoices/{$draftId}", ['lines' => [$this->billLine($this->item, '60.00')]])->assertOk();
        $this->postDraft($this->jo, [$this->billLine($other)], ['type' => 'additional'])->assertCreated()->assertJsonPath('data.lines.0.amount', '50.00');
    }

    /* ── issuing it again ──────────────────────────────────────────────────── */

    public function test_reissuing_keeps_the_number_and_takes_no_counter_value(): void
    {
        $sent = $this->sent();
        $this->assertSame(1, $this->invoiceCounter(2026));
        $draftId = $this->revise($sent)->assertCreated()->json('data.id');

        // Even when the revision's date moved to another month: the number is not rewritten.
        $this->putJson("/api/v1/invoices/{$draftId}", ['invoiceDate' => '2026-05-20'])->assertOk();

        $this->postJson("/api/v1/invoices/{$draftId}/issue")
            ->assertOk()
            ->assertJsonPath('data.status', 'sent')
            ->assertJsonPath('data.invoice_number', '0001/AST.INV/III/2026')
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.display_number', '0001/AST.INV/III/2026-R1')
            ->assertJsonPath('data.invoice_date', '2026-05-20')
            ->assertJsonPath('data.issued_by', $this->user->id);

        $this->assertSame(1, $this->invoiceCounter(2026));
        $this->assertSame('void', $sent->fresh()->status);

        $new = Invoice::findOrFail($draftId);
        $this->assertNotNull($new->issue_snapshot);
        $this->assertNotNull($new->bank_account_id);
        $this->assertNotNull($new->issued_at);
    }

    public function test_a_second_revision_is_r2_and_the_detail_lists_the_chain_in_order(): void
    {
        $sent = $this->sent();
        $r1 = $this->revise($sent, 'First')->json('data.id');
        $this->postJson("/api/v1/invoices/{$r1}/issue")->assertOk();
        $r2 = $this->revise($r1, 'Second')->assertCreated()->assertJsonPath('data.display_number', '0001/AST.INV/III/2026-R2')->assertJsonPath('data.revision', 2)->json('data.id');

        $chain = $this->getJson("/api/v1/invoices/{$r2}")->assertOk()->json('data.revisions');

        $this->assertSame([$sent->id, $r1, $r2], array_column($chain, 'id'));
        $this->assertSame([0, 1, 2], array_column($chain, 'revision'));
        $this->assertSame(['0001/AST.INV/III/2026', '0001/AST.INV/III/2026-R1', '0001/AST.INV/III/2026-R2'], array_column($chain, 'display_number'));
        $this->assertSame(['void', 'void', 'draft'], array_column($chain, 'status'));
        $this->assertSame(['First', 'Second', null], array_column($chain, 'void_reason'));
        $this->assertNotNull($chain[0]['voided_at']);
        $this->assertNotNull($chain[0]['issued_at']);
        $this->assertNull($chain[2]['issued_at']);

        // The same chain from any version of it.
        $this->assertSame([$sent->id, $r1, $r2], array_column($this->getJson("/api/v1/invoices/{$sent->id}")->json('data.revisions'), 'id'));
    }

    /* ── discarding ────────────────────────────────────────────────────────── */

    public function test_discarding_a_revision_draft_restores_the_previous_version_intact(): void
    {
        $sent = $this->sent();
        $before = $sent->fresh();
        $draftId = $this->revise($sent)->json('data.id');
        $lineId = InvoiceLine::where('invoice_id', $draftId)->sole()->id;

        $this->deleteJson("/api/v1/invoices/{$draftId}")->assertNoContent();

        $this->assertDatabaseMissing('invoices', ['id' => $draftId]);
        $this->assertDatabaseMissing('invoice_lines', ['id' => $lineId]);

        $restored = $sent->fresh();
        $this->assertSame('sent', $restored->status);
        $this->assertNull($restored->voided_at);
        $this->assertNull($restored->void_reason);
        $this->assertSame($before->invoice_number, $restored->invoice_number);
        $this->assertSame($before->bank_account_id, $restored->bank_account_id);
        $this->assertSame($before->issued_by, $restored->issued_by);
        $this->assertEquals($before->issued_at, $restored->issued_at);
        $this->assertEquals($before->due_date, $restored->due_date);
        $this->assertSame($before->issue_snapshot, $restored->issue_snapshot);
        $this->assertSame('100.00', $this->billed());

        $row = Activity::where('event', 'invoice.revision_discarded')->sole();
        $this->assertSame($sent->id, $row->subject_id);
        $this->assertSame('0001/AST.INV/III/2026', $row->properties['display_number']);
        $this->assertSame((string) $this->user->id, (string) $row->causer_id);
    }

    public function test_discarding_r2_gives_r1_back_sent(): void
    {
        $sent = $this->sent();
        $r1 = $this->revise($sent, 'First')->json('data.id');
        $this->postJson("/api/v1/invoices/{$r1}/issue")->assertOk();
        $r2 = $this->revise($r1, 'Second')->json('data.id');

        $this->deleteJson("/api/v1/invoices/{$r2}")->assertNoContent();

        $this->assertSame('sent', Invoice::findOrFail($r1)->status);
        $this->assertSame('0001/AST.INV/III/2026-R1', Invoice::findOrFail($r1)->display_number);
        $this->assertSame('void', $sent->fresh()->status);
        $this->assertSame('First', $sent->fresh()->void_reason);
    }

    public function test_a_discarded_revision_leaves_its_number_free_for_the_next_one(): void
    {
        $sent = $this->sent();
        $first = $this->revise($sent, 'First try')->json('data.id');
        $this->deleteJson("/api/v1/invoices/{$first}")->assertNoContent();

        $this->revise($sent, 'Second try')
            ->assertCreated()
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.display_number', '0001/AST.INV/III/2026-R1');
        $this->assertSame('Second try', $sent->fresh()->void_reason);
    }

    public function test_discarding_is_refused_when_the_freed_portion_is_on_another_draft(): void
    {
        $sent = $this->sent();
        $draftId = $this->revise($sent)->json('data.id');
        $this->putJson("/api/v1/invoices/{$draftId}", ['lines' => []])->assertOk();
        $otherId = $this->postDraft($this->jo, [$this->billLine($this->item)])->assertCreated()->json('data.id');

        $this->deleteJson("/api/v1/invoices/{$draftId}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['invoice'])
            ->assertJsonPath('errors', fn (array $errors) => str_contains($errors['invoice'][0], 'Towage'));

        // Nothing changed.
        $this->assertSame('void', $sent->fresh()->status);
        $this->assertModelExists(Invoice::findOrFail($draftId));
        $this->assertSame('100.00', $this->billed());

        // The way out: the other draft goes first.
        $this->deleteJson("/api/v1/invoices/{$otherId}")->assertNoContent();
        $this->deleteJson("/api/v1/invoices/{$draftId}")->assertNoContent();
        $this->assertSame('sent', $sent->fresh()->status);
    }

    public function test_discarding_is_refused_when_the_billing_of_the_item_was_lowered(): void
    {
        $sent = $this->sent();
        $draftId = $this->revise($sent)->json('data.id');
        $this->putJson("/api/v1/invoices/{$draftId}", ['lines' => [$this->billLine($this->item, '60.00')]])->assertOk();
        $this->putItem($this->item->id, ['billingAmount' => '60.00'])->assertOk();

        $this->deleteJson("/api/v1/invoices/{$draftId}")->assertUnprocessable()->assertJsonValidationErrors(['invoice']);
        $this->assertSame('void', $sent->fresh()->status);
        $this->assertSame(1, InvoiceLine::where('invoice_id', $draftId)->count());

        $this->putItem($this->item->id, ['billingAmount' => '100.00'])->assertOk();
        $this->deleteJson("/api/v1/invoices/{$draftId}")->assertNoContent();
        $this->assertSame('sent', $sent->fresh()->status);
    }

    public function test_a_plain_draft_is_simply_gone_and_its_item_is_free(): void
    {
        $id = $this->postDraft($this->jo, [$this->billLine($this->item), ['description' => 'Goodwill', 'amount' => '-1.00']])->json('data.id');

        $this->deleteJson("/api/v1/invoices/{$id}")->assertNoContent();

        $this->assertDatabaseMissing('invoices', ['id' => $id]);
        $this->assertSame(0, InvoiceLine::count());
        $this->assertSame('0.00', $this->billed());
        $this->assertSame(0, Activity::where('event', 'invoice.revision_discarded')->count());
    }

    public function test_only_a_draft_can_be_deleted(): void
    {
        $sent = $this->sent();
        $this->deleteJson("/api/v1/invoices/{$sent->id}")->assertUnprocessable()->assertJsonValidationErrors(['status']);

        $this->postJson("/api/v1/invoices/{$sent->id}/mark-paid")->assertOk();
        $this->deleteJson("/api/v1/invoices/{$sent->id}")->assertUnprocessable()->assertJsonValidationErrors(['status']);

        $other = $this->readyItem($this->jo, '10.00');
        $second = $this->sentInvoice($this->jo, [$this->billLine($other)]);
        $this->revise($second)->assertCreated();
        $this->deleteJson("/api/v1/invoices/{$second->id}")->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_finance_cannot_delete_a_draft(): void
    {
        $sent = $this->sent();
        $draftId = $this->revise($sent)->json('data.id');

        $this->actAs('Finance');
        $this->deleteJson("/api/v1/invoices/{$draftId}")->assertForbidden();

        $this->assertModelExists(Invoice::findOrFail($draftId));
        $this->assertSame('void', $sent->fresh()->status);
    }

    /* ── cancelling without a replacement (D28) ────────────────────────────── */

    public function test_revising_and_emptying_cancels_a_sent_invoice(): void
    {
        $sent = $this->sent();
        $draftId = $this->revise($sent, 'Cancelled by the client')->json('data.id');

        $this->putJson("/api/v1/invoices/{$draftId}", ['lines' => []])->assertOk()->assertJsonPath('data.total', '0.00');

        $this->assertSame('void', $sent->fresh()->status);
        $this->assertSame('0.00', $this->billed());
        $this->assertSame(0, InvoiceLine::where('invoice_id', $draftId)->count());

        // An empty draft has no number to burn and cannot go out by accident.
        $this->postJson("/api/v1/invoices/{$draftId}/issue")->assertUnprocessable()->assertJsonValidationErrors(['lines']);
    }
}
