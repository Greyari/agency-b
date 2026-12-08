<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/** A draft invoice: what it is born with, the rules of its lines, the partial PUT, and how the list and the detail read. */
final class InvoiceDraftTest extends TestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

    private JobOrder $jo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAs('Finance');
        $this->jo = $this->jobOrderFor($this->client('Acme Shipping'));
    }

    /* ── what a draft is ───────────────────────────────────────────────────── */

    public function test_a_draft_has_no_number_and_the_currency_of_its_job_order(): void
    {
        $jo = $this->jobOrderFor($this->client('Straits Lines'), 'SGD');
        $item = $this->readyItem($jo, '100.5');

        $response = $this->postDraft($jo, [$this->billLine($item)], ['notes' => 'Port fees', 'invoiceDate' => '2026-03-11'])
            ->assertCreated()
            ->assertJsonPath('data.invoice_number', null)
            ->assertJsonPath('data.display_number', null)
            ->assertJsonPath('data.revision', 0)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.type', 'pre_departure')
            ->assertJsonPath('data.currency', 'SGD')
            ->assertJsonPath('data.total', '100.50')
            ->assertJsonPath('data.billed_to', 'Straits Lines')
            ->assertJsonPath('data.notes', 'Port fees')
            ->assertJsonPath('data.invoice_date', '2026-03-11')
            ->assertJsonPath('data.job_order.id', $jo->id)
            ->assertJsonPath('data.lines.0.amount', '100.50')
            ->assertJsonPath('data.lines.0.is_discount', false)
            ->assertJsonMissingPath('data.issue_snapshot')
            ->assertJsonMissingPath('data.client_id')
            ->assertJsonMissingPath('data.lines_sum');

        $this->assertSame(auth()->user()->name, Invoice::findOrFail($response->json('data.id'))->created_by);
    }

    public function test_a_draft_may_hold_no_lines_and_its_total_is_zero(): void
    {
        $this->postDraft($this->jo, [])->assertCreated()->assertJsonPath('data.total', '0.00')->assertJsonCount(0, 'data.lines');
    }

    public function test_an_enquiry_can_be_invoiced(): void
    {
        $this->jo->update(['status' => 'enquiry']);

        $this->postDraft($this->jo, [])->assertCreated();
    }

    public function test_both_types_exist(): void
    {
        $this->postDraft($this->jo, [], ['type' => 'additional'])->assertCreated()->assertJsonPath('data.type', 'additional');
    }

    /* ── refused drafts ────────────────────────────────────────────────────── */

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badHeaders(): array
    {
        return [
            'no type' => [['type' => null], 'type'],
            'an unknown type' => [['type' => 'final'], 'type'],
            'a chosen currency' => [['currency' => 'SGD'], 'currency'],
            'a chosen number' => [['invoiceNumber' => '0001/AST.INV/I/2026'], 'invoiceNumber'],
            'a chosen status' => [['status' => 'sent'], 'status'],
            'a malformed job order' => [['jobOrderId' => 'abc'], 'jobOrderId'],
            'an unknown job order' => [['jobOrderId' => '0199ffff-0000-7000-8000-0000000000a1'], 'jobOrderId'],
            'a year zero date' => [['invoiceDate' => '0000-01-01'], 'invoiceDate'],
            'a date past the window' => [['invoiceDate' => '3000-01-01'], 'invoiceDate'],
            'a date with a time' => [['invoiceDate' => '2026-03-11 10:00:00'], 'invoiceDate'],
            'notes too long' => [['notes' => 'x'], 'notes'],
        ];
    }

    /** @param array<string, mixed> $over */
    #[DataProvider('badHeaders')]
    public function test_a_bad_header_is_a_422(array $over, string $key): void
    {
        if ($key === 'notes') {
            $over['notes'] = str_repeat('x', 5001);
        }

        $this->postDraft($this->jo, [], $over)->assertUnprocessable()->assertJsonValidationErrors([$key]);
        $this->assertSame(0, Invoice::count());
    }

    public function test_a_deleted_job_order_cannot_be_invoiced(): void
    {
        $this->jo->delete();

        $this->postDraft($this->jo, [])->assertUnprocessable()->assertJsonValidationErrors(['jobOrderId']);
    }

    public function test_a_lost_job_order_cannot_be_invoiced(): void
    {
        $this->jo->update(['status' => 'lost']);

        $this->postDraft($this->jo, [])->assertUnprocessable()->assertJsonValidationErrors(['jobOrderId']);
        $this->assertSame(0, Invoice::count());
    }

    public function test_lines_must_be_sent(): void
    {
        $this->postJson('/api/v1/invoices', ['jobOrderId' => $this->jo->id, 'type' => 'additional'])
            ->assertUnprocessable()->assertJsonValidationErrors(['lines']);
    }

    /* ── line rules ────────────────────────────────────────────────────────── */

    /**
     * `item` in a line stands for the id of a ready item for 100.00.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function badLines(): array
    {
        return [
            'both amount and percent' => [['jobOrderItemId' => 'item', 'amount' => '10.00', 'percent' => '10'], 'lines.0.percent'],
            'percent on a discount' => [['description' => 'Goodwill', 'amount' => '-10.00', 'percent' => '10'], 'lines.0.percent'],
            'a zero item amount' => [['jobOrderItemId' => 'item', 'amount' => '0.00'], 'lines.0.amount'],
            'a negative item amount' => [['jobOrderItemId' => 'item', 'amount' => '-1.00'], 'lines.0.amount'],
            'a positive line without an item' => [['description' => 'Agency fee', 'amount' => '10.00'], 'lines.0.amount'],
            'a zero line without an item' => [['description' => 'Agency fee', 'amount' => '0.00'], 'lines.0.amount'],
            'a line without an item and without an amount' => [['description' => 'Agency fee'], 'lines.0.amount'],
            'a discount without a description' => [['amount' => '-10.00'], 'lines.0.description'],
            'a blank discount description' => [['description' => '   ', 'amount' => '-10.00'], 'lines.0.description'],
            'three decimals' => [['jobOrderItemId' => 'item', 'amount' => '12.345'], 'lines.0.amount'],
            'above the ceiling' => [['jobOrderItemId' => 'item', 'amount' => '10000000000000.00'], 'lines.0.amount'],
            'below the floor' => [['description' => 'Discount', 'amount' => '-10000000000000.00'], 'lines.0.amount'],
            'a percent of zero' => [['jobOrderItemId' => 'item', 'percent' => '0'], 'lines.0.percent'],
            'a percent over a hundred' => [['jobOrderItemId' => 'item', 'percent' => '100.01'], 'lines.0.percent'],
            'three decimals on a percent' => [['jobOrderItemId' => 'item', 'percent' => '12.345'], 'lines.0.percent'],
            'an amount that is not a number' => [['jobOrderItemId' => 'item', 'amount' => 'abc'], 'lines.0.amount'],
            'a malformed item' => [['jobOrderItemId' => 'abc'], 'lines.0.jobOrderItemId'],
            'an unknown item' => [['jobOrderItemId' => '0199ffff-0000-7000-8000-0000000000e1'], 'lines.0.jobOrderItemId'],
        ];
    }

    /** @param array<string, mixed> $line */
    #[DataProvider('badLines')]
    public function test_a_bad_line_is_a_422_on_the_right_key(array $line, string $key): void
    {
        $item = $this->readyItem($this->jo, '100.00');

        if (($line['jobOrderItemId'] ?? null) === 'item') {
            $line['jobOrderItemId'] = $item->id;
        }

        $this->postDraft($this->jo, [$line])->assertUnprocessable()->assertJsonValidationErrors([$key]);
        $this->assertSame(0, Invoice::count());
    }

    public function test_more_than_one_thousand_lines_are_refused_and_one_thousand_are_not(): void
    {
        $item = ['description' => 'Discount', 'amount' => '-1.00'];

        $this->postDraft($this->jo, array_fill(0, 1001, $item))->assertUnprocessable()->assertJsonValidationErrors(['lines']);
        $this->postDraft($this->jo, array_fill(0, 1000, $item))->assertCreated()->assertJsonCount(1000, 'data.lines');
    }

    public function test_lines_keyed_by_name_are_refused(): void
    {
        // Their keys would become sort_order, which PostgreSQL refuses (22P02).
        $this->postDraft($this->jo, ['first' => ['description' => 'Discount', 'amount' => '-1.00']])
            ->assertUnprocessable()->assertJsonValidationErrors(['lines']);
    }

    public function test_an_item_of_another_job_order_is_refused(): void
    {
        $other = $this->readyItem($this->jobOrderFor(null), '100.00');

        $this->postDraft($this->jo, [$this->billLine($other)])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.jobOrderItemId']);
    }

    public function test_an_item_without_a_billing_amount_is_refused(): void
    {
        $item = $this->itemRow($this->jo);

        $this->postDraft($this->jo, [$this->billLine($item, '10.00')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.jobOrderItemId'])
            ->assertJsonPath('errors', fn (array $errors) => $errors['lines.0.jobOrderItemId'][0] === 'This item has no billing amount yet.');
    }

    public function test_a_cost_plus_item_without_a_cost_is_not_billable_whatever_its_amount_says(): void
    {
        // pricing_status decides what is billable, not billing_amount alone.
        $item = $this->readyItem($this->jo, '100.00', ['service_item_id' => $this->costPlusItem()->id, 'cost' => null]);

        $this->postDraft($this->jo, [$this->billLine($item)])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.jobOrderItemId']);

        $item->update(['cost' => '90.00']);
        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated();
    }

    public function test_the_same_item_twice_is_refused(): void
    {
        $item = $this->readyItem($this->jo, '100.00');

        $this->postDraft($this->jo, [$this->billLine($item, '10.00'), $this->billLine($item, '20.00')])
            ->assertUnprocessable()->assertJsonValidationErrors(['lines.1.jobOrderItemId']);
        $this->assertSame(0, InvoiceLine::count());
    }

    /* ── what a line holds ─────────────────────────────────────────────────── */

    public function test_a_line_copies_the_item(): void
    {
        $category = $this->category('Hotel');
        $item = $this->readyItem($this->jo, '250.00', ['description' => 'Crew hotel', 'qty' => '5.000', 'unit_price' => '50.00', 'category_id' => $category->id]);

        $this->postDraft($this->jo, [$this->billLine($item)])
            ->assertCreated()
            ->assertJsonPath('data.lines.0.job_order_item_id', $item->id)
            ->assertJsonPath('data.lines.0.description', 'Crew hotel')
            ->assertJsonPath('data.lines.0.qty', '5.000')
            ->assertJsonPath('data.lines.0.unit_price', '50.00')
            ->assertJsonPath('data.lines.0.category_id', $category->id)
            ->assertJsonPath('data.lines.0.category.name', 'Hotel')
            ->assertJsonPath('data.lines.0.sort_order', 0);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function numberSpellings(): array
    {
        return [
            'no decimals' => ['5', '5.00'],
            'one decimal' => ['5.5', '5.50'],
            'a bare point at the end' => ['5.', '5.00'],
            'a bare point at the start' => ['.5', '0.50'],
            'a plus sign' => ['+5.00', '5.00'],
            'leading zeros' => ['007.50', '7.50'],
        ];
    }

    #[DataProvider('numberSpellings')]
    public function test_every_spelling_validation_lets_through_reads_as_money(string $typed, string $stored): void
    {
        $item = $this->readyItem($this->jo, '100.00');

        $this->postDraft($this->jo, [$this->billLine($item, $typed)])->assertCreated()->assertJsonPath('data.lines.0.amount', $stored);
    }

    public function test_a_percent_is_stored_as_the_nominal_and_named_in_the_default_description(): void
    {
        $item = $this->readyItem($this->jo, '200.00', ['description' => 'Towage']);

        $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '50']])
            ->assertCreated()
            ->assertJsonPath('data.lines.0.amount', '100.00')
            ->assertJsonPath('data.lines.0.description', 'Towage (50%)')
            ->assertJsonPath('data.total', '100.00');

        $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '12.50']])
            ->assertCreated()
            ->assertJsonPath('data.lines.0.amount', '25.00')
            ->assertJsonPath('data.lines.0.description', 'Towage (12.5%)');
    }

    public function test_a_sent_description_wins(): void
    {
        $item = $this->readyItem($this->jo, '200.00', ['description' => 'Towage']);

        $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '50', 'description' => 'Towage, first term']])
            ->assertCreated()
            ->assertJsonPath('data.lines.0.description', 'Towage, first term');
    }

    public function test_neither_amount_nor_percent_bills_everything_left(): void
    {
        $item = $this->readyItem($this->jo, '100.00');

        $this->postDraft($this->jo, [$this->billLine($item, '30.00')])->assertCreated();

        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated()->assertJsonPath('data.lines.0.amount', '70.00');
    }

    public function test_a_discount_has_no_item_quantity_price_or_category(): void
    {
        $this->postDraft($this->jo, [['description' => 'Goodwill', 'amount' => '-25.5']])
            ->assertCreated()
            ->assertJsonPath('data.lines.0.is_discount', true)
            ->assertJsonPath('data.lines.0.job_order_item_id', null)
            ->assertJsonPath('data.lines.0.qty', null)
            ->assertJsonPath('data.lines.0.unit_price', null)
            ->assertJsonPath('data.lines.0.category_id', null)
            ->assertJsonPath('data.lines.0.amount', '-25.50')
            ->assertJsonPath('data.total', '-25.50');
    }

    /* ── the partial PUT ───────────────────────────────────────────────────── */

    public function test_a_header_put_leaves_the_lines(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $id = $this->postDraft($this->jo, [$this->billLine($item)], ['notes' => 'Keep', 'invoiceDate' => '2026-03-11'])->assertCreated()->json('data.id');
        $line = InvoiceLine::where('invoice_id', $id)->sole();

        $this->putJson("/api/v1/invoices/{$id}", ['type' => 'additional'])
            ->assertOk()
            ->assertJsonPath('data.type', 'additional')
            ->assertJsonPath('data.notes', 'Keep')
            ->assertJsonPath('data.invoice_date', '2026-03-11')
            ->assertJsonPath('data.lines.0.id', $line->id)
            ->assertJsonPath('data.total', '100.00');

        $this->assertSame(auth()->user()->name, Invoice::findOrFail($id)->updated_by);
    }

    public function test_null_clears_and_absent_keeps(): void
    {
        $id = $this->postDraft($this->jo, [], ['notes' => 'Clear me', 'invoiceDate' => '2026-03-11'])->json('data.id');

        $this->putJson("/api/v1/invoices/{$id}", ['notes' => null])->assertOk()->assertJsonPath('data.notes', null)->assertJsonPath('data.invoice_date', '2026-03-11');
        $this->putJson("/api/v1/invoices/{$id}", ['invoiceDate' => ''])->assertOk()->assertJsonPath('data.invoice_date', null);
    }

    public function test_an_empty_list_empties_the_lines_and_frees_the_item(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $id = $this->postDraft($this->jo, [$this->billLine($item)])->json('data.id');

        $this->putJson("/api/v1/invoices/{$id}", ['lines' => []])->assertOk()->assertJsonCount(0, 'data.lines')->assertJsonPath('data.total', '0.00');

        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated()->assertJsonPath('data.lines.0.amount', '100.00');
    }

    public function test_null_lines_are_refused_rather_than_read_as_empty(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $id = $this->postDraft($this->jo, [$this->billLine($item)])->json('data.id');

        $this->putJson("/api/v1/invoices/{$id}", ['lines' => null])->assertUnprocessable()->assertJsonValidationErrors(['lines']);
        $this->assertSame(1, InvoiceLine::count());
    }

    public function test_a_kept_item_keeps_its_line_and_writes_no_activity_when_unchanged(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $other = $this->readyItem($this->jo, '50.00');
        $id = $this->postDraft($this->jo, [$this->billLine($item, '100.00'), ['description' => 'Goodwill', 'amount' => '-5.00']])->json('data.id');
        $lineId = InvoiceLine::where('job_order_item_id', $item->id)->sole()->id;
        $discountId = InvoiceLine::whereNull('job_order_item_id')->sole()->id;
        $before = Activity::where('subject_type', InvoiceLine::class)->count();

        $payload = ['lines' => [$this->billLine($item, '100.00'), ['description' => 'Goodwill', 'amount' => '-5.00']]];
        $this->putJson("/api/v1/invoices/{$id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.lines.0.id', $lineId)
            ->assertJsonPath('data.lines.1.id', $discountId);

        $this->assertSame($before, Activity::where('subject_type', InvoiceLine::class)->count(), 'an unchanged line writes nothing');

        // A line added beside them leaves the old ones alone, and writes one row.
        $payload['lines'][] = $this->billLine($other);
        $this->putJson("/api/v1/invoices/{$id}", $payload)->assertOk()->assertJsonCount(3, 'data.lines')->assertJsonPath('data.lines.0.id', $lineId);
        $this->assertSame($before + 1, Activity::where('subject_type', InvoiceLine::class)->count());
    }

    public function test_a_kept_line_keeps_its_description_unless_one_is_sent(): void
    {
        $item = $this->readyItem($this->jo, '100.00', ['description' => 'From the sheet']);
        $id = $this->postDraft($this->jo, [$this->billLine($item, '40.00')])->json('data.id');

        $this->putJson("/api/v1/invoices/{$id}", ['lines' => [['jobOrderItemId' => $item->id, 'amount' => '40.00', 'description' => 'Typed by Finance']]])
            ->assertOk()->assertJsonPath('data.lines.0.description', 'Typed by Finance');
        $this->putJson("/api/v1/invoices/{$id}", ['lines' => [['jobOrderItemId' => $item->id, 'percent' => '50']]])
            ->assertOk()->assertJsonPath('data.lines.0.description', 'Typed by Finance');
    }

    public function test_a_percent_change_rebuilds_the_percent_in_the_text(): void
    {
        $item = $this->readyItem($this->jo, '1000.00', ['description' => 'Agency fee']);
        $id = $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '50']])
            ->assertCreated()->assertJsonPath('data.lines.0.description', 'Agency fee (50%)')->json('data.id');

        $this->putJson("/api/v1/invoices/{$id}", ['lines' => [['jobOrderItemId' => $item->id, 'percent' => '40']]])
            ->assertOk()
            ->assertJsonPath('data.lines.0.amount', '400.00')
            ->assertJsonPath('data.lines.0.description', 'Agency fee (40%)');
    }

    public function test_a_typed_amount_drops_the_automatic_percent_suffix(): void
    {
        $item = $this->readyItem($this->jo, '1000.00', ['description' => 'Agency fee']);
        $id = $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '50']])->json('data.id');

        $this->putJson("/api/v1/invoices/{$id}", ['lines' => [['jobOrderItemId' => $item->id, 'amount' => '400.00']]])
            ->assertOk()
            ->assertJsonPath('data.lines.0.amount', '400.00')
            ->assertJsonPath('data.lines.0.description', 'Agency fee');
    }

    public function test_an_explicit_description_survives_a_percent_or_amount_change(): void
    {
        $item = $this->readyItem($this->jo, '1000.00', ['description' => 'Agency fee']);
        $id = $this->postDraft($this->jo, [['jobOrderItemId' => $item->id, 'percent' => '50']])->json('data.id');

        $this->putJson("/api/v1/invoices/{$id}", ['lines' => [['jobOrderItemId' => $item->id, 'percent' => '40', 'description' => 'Agency fee (50%) agreed']]])
            ->assertOk()->assertJsonPath('data.lines.0.description', 'Agency fee (50%) agreed');
        $this->putJson("/api/v1/invoices/{$id}", ['lines' => [['jobOrderItemId' => $item->id, 'amount' => '400.00', 'description' => 'Agency fee (50%)']]])
            ->assertOk()->assertJsonPath('data.lines.0.description', 'Agency fee (50%)');
    }

    public function test_a_removed_line_frees_its_portion(): void
    {
        $a = $this->readyItem($this->jo, '100.00');
        $b = $this->readyItem($this->jo, '50.00');
        $id = $this->postDraft($this->jo, [$this->billLine($a), $this->billLine($b)])->json('data.id');

        $this->postDraft($this->jo, [$this->billLine($a)])->assertUnprocessable();

        $this->putJson("/api/v1/invoices/{$id}", ['lines' => [$this->billLine($b)]])->assertOk()->assertJsonCount(1, 'data.lines');

        $this->postDraft($this->jo, [$this->billLine($a)])->assertCreated()->assertJsonPath('data.lines.0.amount', '100.00');
    }

    public function test_the_order_follows_the_payload(): void
    {
        $a = $this->readyItem($this->jo, '10.00', ['description' => 'A']);
        $b = $this->readyItem($this->jo, '20.00', ['description' => 'B']);
        $id = $this->postDraft($this->jo, [$this->billLine($a), $this->billLine($b)])->json('data.id');

        $response = $this->putJson("/api/v1/invoices/{$id}", ['lines' => [$this->billLine($b), $this->billLine($a)]])->assertOk();

        $this->assertSame(['B', 'A'], array_column($response->json('data.lines'), 'description'));
        $this->assertSame([0, 1], array_column($response->json('data.lines'), 'sort_order'));
    }

    public function test_a_put_cannot_touch_what_only_the_lifecycle_sets(): void
    {
        $id = $this->postDraft($this->jo, [])->json('data.id');

        foreach (['jobOrderId' => $this->jo->id, 'currency' => 'SGD', 'invoiceNumber' => '1', 'status' => 'sent', 'revision' => 3] as $key => $value) {
            $this->putJson("/api/v1/invoices/{$id}", [$key => $value])->assertUnprocessable()->assertJsonValidationErrors([$key]);
        }

        $this->assertSame('draft', Invoice::findOrFail($id)->status);
    }

    /** @return array<string, array{0: string}> */
    public static function lockedStatuses(): array
    {
        return ['sent' => ['sent'], 'paid' => ['paid'], 'void' => ['void']];
    }

    #[DataProvider('lockedStatuses')]
    public function test_only_a_draft_can_be_changed(string $status): void
    {
        $invoice = Invoice::create(['job_order_id' => $this->jo->id, 'type' => 'additional', 'status' => $status, 'currency' => 'USD', 'notes' => 'Frozen']);

        $this->putJson("/api/v1/invoices/{$invoice->id}", ['notes' => 'Changed'])->assertUnprocessable()->assertJsonValidationErrors(['invoice']);

        $this->assertSame('Frozen', $invoice->fresh()->notes);
    }

    /* ── the list and the detail ───────────────────────────────────────────── */

    public function test_a_list_row_has_the_total_and_no_lines(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $this->postDraft($this->jo, [$this->billLine($item), ['description' => 'Goodwill', 'amount' => '-10.50']])->assertCreated();
        $this->postDraft($this->jo, [])->assertCreated();

        $rows = $this->getJson('/api/v1/invoices')->assertOk()->json('data');

        // Newest first; a draft with no lines has a total too.
        $this->assertSame('0.00', $rows[0]['total']);
        $this->assertSame('89.50', $rows[1]['total']);
        $this->assertArrayNotHasKey('lines', $rows[0]);
        $this->assertArrayNotHasKey('lines_sum', $rows[0]);
        $this->assertSame($this->jo->jo_number, $rows[0]['job_order']['jo_number']);
        $this->assertSame('Acme Shipping', $rows[0]['billed_to']);
    }

    public function test_the_list_does_not_query_per_row(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $this->postDraft($this->jo, [$this->billLine($item, '1.00')])->assertCreated();
        $this->postDraft($this->jo, [$this->billLine($item, '1.00')])->assertCreated();

        DB::enableQueryLog();
        $this->getJson('/api/v1/invoices')->assertOk();
        $few = count(DB::getQueryLog());
        DB::flushQueryLog();

        for ($i = 0; $i < 6; $i++) {
            $this->postDraft($this->jo, [$this->billLine($item, '1.00')])->assertCreated();
        }

        DB::flushQueryLog();
        $this->getJson('/api/v1/invoices')->assertOk();

        $this->assertSame($few, count(DB::getQueryLog()));
    }

    public function test_the_detail_has_the_lines_the_chain_and_the_issuer(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $id = $this->postDraft($this->jo, [$this->billLine($item)])->json('data.id');

        $data = $this->getJson("/api/v1/invoices/{$id}")->assertOk()->json('data');

        $this->assertCount(1, $data['lines']);
        $this->assertNull($data['issuer']);
        $this->assertNull($data['bank_account']);
        $this->assertSame([[
            'id' => $id, 'display_number' => null, 'revision' => 0, 'status' => 'draft', 'void_reason' => null, 'voided_at' => null, 'issued_at' => null,
        ]], $data['revisions']);
    }

    public function test_an_unknown_or_malformed_invoice_is_a_404(): void
    {
        $this->getJson('/api/v1/invoices/abc')->assertNotFound();
        $this->getJson('/api/v1/invoices/0199ffff-0000-7000-8000-0000000000f1')->assertNotFound();
        $this->putJson('/api/v1/invoices/abc', [])->assertNotFound();
        $this->deleteJson('/api/v1/invoices/abc')->assertNotFound();
        $this->postJson('/api/v1/invoices/abc/issue')->assertNotFound();
    }

    public function test_the_list_filters(): void
    {
        $other = $this->jobOrderFor($this->client('Other Client'), 'SGD');
        $other->update(['vessel_name' => 'MV SEARCHABLE']);
        $make = fn (JobOrder $jo, array $attrs) => Invoice::create(array_merge(['job_order_id' => $jo->id, 'type' => 'pre_departure', 'status' => 'draft', 'currency' => $jo->currency], $attrs));

        $a = $make($this->jo, ['status' => 'sent', 'invoice_number' => '0007/AST.INV/III/2026', 'invoice_date' => '2026-03-10']);
        $b = $make($other, ['type' => 'additional', 'status' => 'paid', 'invoice_number' => '0008/AST.INV/IV/2026', 'invoice_date' => '2026-04-10']);
        $c = $make($this->jo, []);

        $ids = fn (string $query) => $this->getJson("/api/v1/invoices?{$query}")->assertOk()->json('data.*.id');

        $this->assertEqualsCanonicalizing([$a->id], $ids('status=sent'));
        $this->assertEqualsCanonicalizing([$b->id], $ids('type=additional'));
        $this->assertEqualsCanonicalizing([$b->id], $ids('currency=SGD'));
        $this->assertEqualsCanonicalizing([$b->id], $ids("jobOrderId={$other->id}"));
        $this->assertEqualsCanonicalizing([$a->id, $c->id], $ids("clientId={$this->jo->owner_id}"));
        $this->assertEqualsCanonicalizing([$b->id], $ids('from=2026-04-01'));
        $this->assertEqualsCanonicalizing([$a->id], $ids('to=2026-03-31'));
        $this->assertEqualsCanonicalizing([$a->id], $ids('from=2026-03-10&to=2026-03-10'));
        $this->assertEqualsCanonicalizing([$a->id], $ids('search=0007/ast'));
        $this->assertEqualsCanonicalizing([$b->id], $ids('search=searchable'));
        $this->assertEqualsCanonicalizing([$b->id], $ids('search=other%20cli'));
        $this->assertEqualsCanonicalizing([$b->id], $ids('search='.urlencode($other->jo_number)));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function badFilters(): array
    {
        return [
            'status' => ['status=proforma', 'status'],
            'type' => ['type=final', 'type'],
            'currency' => ['currency=EUR', 'currency'],
            'jobOrderId' => ['jobOrderId=abc', 'jobOrderId'],
            'clientId' => ['clientId=abc', 'clientId'],
            'from in year zero' => ['from=0000-01-01', 'from'],
            'to past the window' => ['to=3000-01-01', 'to'],
            'from not a date' => ['from=yesterday', 'from'],
            'search as an array' => ['search[]=x', 'search'],
            'a NUL byte in search' => ['search=a%00b', 'search'],
            'broken UTF-8 in search' => ['search=%FF', 'search'],
        ];
    }

    #[DataProvider('badFilters')]
    public function test_a_bad_filter_is_a_422(string $query, string $key): void
    {
        $this->getJson("/api/v1/invoices?{$query}")->assertUnprocessable()->assertJsonValidationErrors([$key]);
    }

    public function test_search_has_a_ceiling(): void
    {
        $this->getJson('/api/v1/invoices?search='.str_repeat('x', 101))->assertUnprocessable()->assertJsonValidationErrors(['search']);
    }

    public function test_the_page_size_is_capped_and_a_bad_one_takes_the_default(): void
    {
        $this->assertSame(200, $this->getJson('/api/v1/invoices?perPage=1000')->assertOk()->json('per_page'));
        $this->assertSame(5, $this->getJson('/api/v1/invoices?perPage=5')->assertOk()->json('per_page'));
        $this->assertSame(25, $this->getJson('/api/v1/invoices?perPage=abc')->assertOk()->json('per_page'));
    }

    /* ── cost ──────────────────────────────────────────────────────────────── */

    public function test_no_key_named_cost_exists_in_the_list_or_the_detail(): void
    {
        $item = $this->readyItem($this->jo, '100.00', ['cost' => '60.00']);
        $id = $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated()->assertJsonMissingPath('data.lines.0.cost')->json('data.id');

        $list = $this->getJson('/api/v1/invoices')->assertOk()->json('data');
        $detail = $this->getJson("/api/v1/invoices/{$id}")->assertOk()->assertJsonMissingPath('data.lines.0.cost')->json('data');

        foreach ([$list, $detail] as $body) {
            $this->assertStringNotContainsString('cost', Str::lower((string) json_encode($body)));
        }
    }

    public function test_detail_lines_carry_service_date_from_job_sheet_without_exposing_cost(): void
    {
        $item = $this->readyItem($this->jo, '100.00', ['cost' => '60.00', 'service_date' => '2026-03-10']);
        $id = $this->postDraft($this->jo, [$this->billLine($item), ['description' => 'Discount', 'amount' => '-5.00']])->assertCreated()->json('data.id');

        $detail = $this->getJson("/api/v1/invoices/{$id}")->assertOk()
            ->assertJsonPath('data.lines.0.service_date', '2026-03-10')
            ->assertJsonPath('data.lines.1.service_date', null)
            ->assertJsonMissingPath('data.lines.0.item')
            ->json('data');

        $this->assertStringNotContainsString('cost', Str::lower((string) json_encode($detail)));
    }

    public function test_the_removed_routes_answer_404(): void
    {
        $invoice = Invoice::create(['job_order_id' => $this->jo->id, 'type' => 'additional', 'status' => 'draft', 'currency' => 'USD']);

        $this->getJson('/api/v1/invoices/next-number')->assertNotFound();
        $this->postJson("/api/v1/invoices/{$invoice->id}/status", ['status' => 'sent'])->assertNotFound();
        $this->postJson("/api/v1/invoices/{$invoice->id}/convert-to-final")->assertNotFound();
        $this->putJson("/api/v1/invoice-lines/{$invoice->id}", [])->assertNotFound();
        $this->postJson("/api/v1/invoice-lines/{$invoice->id}/attachments")->assertNotFound();
        $this->getJson("/api/v1/invoice-line-attachments/{$invoice->id}/download")->assertNotFound();
        $this->deleteJson("/api/v1/invoice-line-attachments/{$invoice->id}")->assertNotFound();
        $this->getJson("/api/v1/invoice-line-attachments/{$invoice->id}/file")->assertNotFound();
    }
}
