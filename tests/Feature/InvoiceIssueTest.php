<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Models\User;
use App\Services\AppSettings;
use App\Services\CompanyProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/** Spec §5.3: issuing takes a number and freezes what was printed; marking paid moves one way. */
final class InvoiceIssueTest extends TestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

    private User $user;

    private JobOrder $jo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->actAs('Admin');
        $this->jo = $this->jobOrderFor($this->client('Acme Shipping'));
    }

    /** A draft holding one line for the whole of a new item. */
    private function draft(array $over = [], string $amount = '100.00'): string
    {
        return $this->postDraft($this->jo, [$this->billLine($this->readyItem($this->jo, $amount))], $over)->assertCreated()->json('data.id');
    }

    private function issue(string $id): TestResponse
    {
        return $this->postJson("/api/v1/invoices/{$id}/issue");
    }

    /* ── the number ────────────────────────────────────────────────────────── */

    /** @return array<string, array{0: string, 1: string}> */
    public static function months(): array
    {
        $cases = [];

        foreach (['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'] as $i => $roman) {
            $cases[$roman] = [sprintf('2026-%02d-15', $i + 1), "0001/AST.INV/{$roman}/2026"];
        }

        return $cases;
    }

    #[DataProvider('months')]
    public function test_the_number_carries_the_roman_month_and_the_year_of_the_invoice_date(string $date, string $number): void
    {
        $this->billingSetup();

        $this->issue($this->draft(['invoiceDate' => $date]))
            ->assertOk()
            ->assertJsonPath('data.status', 'sent')
            ->assertJsonPath('data.invoice_number', $number)
            ->assertJsonPath('data.display_number', $number)
            ->assertJsonPath('data.invoice_date', $date);
    }

    public function test_one_sequence_runs_across_both_types(): void
    {
        $this->billingSetup();

        $this->issue($this->draft(['invoiceDate' => '2026-03-01', 'type' => 'pre_departure']))->assertJsonPath('data.invoice_number', '0001/AST.INV/III/2026');
        $this->issue($this->draft(['invoiceDate' => '2026-03-01', 'type' => 'additional']))->assertJsonPath('data.invoice_number', '0002/AST.INV/III/2026');
    }

    public function test_a_back_dated_invoice_takes_the_counter_of_its_own_year(): void
    {
        $this->billingSetup();
        $this->issue($this->draft(['invoiceDate' => '2026-01-05']))->assertJsonPath('data.invoice_number', '0001/AST.INV/I/2026');

        $this->issue($this->draft(['invoiceDate' => '2025-12-31']))->assertJsonPath('data.invoice_number', '0001/AST.INV/XII/2025');

        $this->assertSame(1, $this->invoiceCounter(2025));
        $this->assertSame(1, $this->invoiceCounter(2026));
    }

    public function test_the_format_widens_past_9999(): void
    {
        $this->billingSetup();
        DB::table('document_counters')->insert(['scope' => 'invoice', 'year' => 2026, 'last' => 9999, 'created_at' => now(), 'updated_at' => now()]);

        $this->issue($this->draft(['invoiceDate' => '2026-02-01']))->assertJsonPath('data.invoice_number', '10000/AST.INV/II/2026');
    }

    public function test_an_empty_date_becomes_today_in_jakarta(): void
    {
        $this->billingSetup();
        $id = $this->draft();

        // 01:00 WIB on New Year's Day is still the old year in UTC.
        $this->travelTo(Carbon::parse('2026-12-31T18:00:00Z'));

        $this->issue($id)
            ->assertOk()
            ->assertJsonPath('data.invoice_date', '2027-01-01')
            ->assertJsonPath('data.invoice_number', '0001/AST.INV/I/2027');
        $this->assertSame(1, $this->invoiceCounter(2027));
    }

    /* ── the due date and the bank ─────────────────────────────────────────── */

    public function test_the_due_date_follows_the_terms_of_the_client(): void
    {
        $this->billingSetup();
        $this->jo->client->update(['payment_terms_days' => 30]);
        $this->issue($this->draft(['invoiceDate' => '2026-03-15']))->assertJsonPath('data.due_date', '2026-04-14');

        $this->jo->client->update(['payment_terms_days' => 0]);
        $this->issue($this->draft(['invoiceDate' => '2026-03-15']))->assertJsonPath('data.due_date', '2026-03-15');

        $this->jo->client->update(['payment_terms_days' => null]);
        $this->issue($this->draft(['invoiceDate' => '2026-03-15']))->assertJsonPath('data.due_date', null);

        $noClient = $this->jobOrderFor(null);
        $id = $this->postDraft($noClient, [$this->billLine($this->readyItem($noClient, '10.00'))], ['invoiceDate' => '2026-03-15'])->json('data.id');
        $this->issue($id)->assertOk()->assertJsonPath('data.due_date', null);
    }

    public function test_a_deleted_client_still_sets_the_terms_and_the_name(): void
    {
        $this->billingSetup();
        $this->jo->client->update(['payment_terms_days' => 7, 'legal_name' => 'Acme Shipping Pte Ltd']);
        $id = $this->draft(['invoiceDate' => '2026-03-15']);
        Client::whereKey($this->jo->owner_id)->firstOrFail()->delete();

        $this->issue($id)->assertOk()->assertJsonPath('data.due_date', '2026-03-22')->assertJsonPath('data.billed_to', 'Acme Shipping Pte Ltd');
    }

    public function test_the_bank_is_the_active_default_of_the_currency(): void
    {
        $this->billingSetup();
        $sgd = $this->jobOrderFor(null, 'SGD');
        $id = $this->postDraft($sgd, [$this->billLine($this->readyItem($sgd, '10.00'))])->json('data.id');

        $bank = BankAccount::where('currency', 'SGD')->where('is_default', true)->sole();

        $this->issue($id)->assertOk()->assertJsonPath('data.bank_account_id', $bank->id);
    }

    public function test_an_inactive_default_is_no_default(): void
    {
        $this->billingSetup();
        BankAccount::where('currency', 'USD')->update(['is_active' => false]);
        $id = $this->draft();

        $this->issue($id)->assertUnprocessable()->assertJsonValidationErrors(['bank_account']);
        $this->assertNull($this->invoiceCounter(2026));
    }

    /* ── the snapshot ──────────────────────────────────────────────────────── */

    public function test_the_snapshot_freezes_what_the_client_received(): void
    {
        $this->billingSetup();
        $vessel = AgencyVessel::create(['name' => 'MV SNAPSHOT', 'flag' => 'Panama', 'grt' => '1234']);
        $client = Client::create([
            'name' => 'Acme', 'legal_name' => 'Acme Shipping Pte Ltd', 'billing_address' => '1 Old Road', 'contact_name' => 'Tan', 'contact_email' => 'tan@example.test', 'contact_phone' => '+65 6000 1111',
        ]);
        $jo = JobOrder::create([
            'agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name, 'owner_id' => $client->id, 'owner_name' => $client->name,
            'status' => 'ongoing', 'currency' => 'USD', 'location' => 'Batu Ampar', 'eta' => '2026-03-01', 'etd' => '2026-03-05',
        ]);
        $id = $this->postDraft($jo, [$this->billLine($this->readyItem($jo, '10.00'))])->json('data.id');

        $response = $this->issue($id)->assertOk()->assertJsonMissingPath('data.issue_snapshot');

        $snapshot = Invoice::findOrFail($id)->issue_snapshot;
        $this->assertSame(['company', 'client', 'job_order', 'bank'], array_keys($snapshot));
        $this->assertSame(['name', 'address', 'npwp', 'phone', 'email', 'tagline', 'fax', 'website'], array_keys($snapshot['company']));
        $this->assertSame('PT. Agency Test', $snapshot['company']['name']);
        $this->assertSame(['name' => 'Acme Shipping Pte Ltd', 'address' => '1 Old Road', 'contact_name' => 'Tan', 'contact_email' => 'tan@example.test', 'contact_phone' => '+65 6000 1111'], $snapshot['client']);
        $this->assertSame([
            'jo_number' => $jo->jo_number, 'vessel_name' => 'MV SNAPSHOT',
            'secondary_vessel_name' => null, 'call_type' => null, 'subject' => 'MV SNAPSHOT',
            'flag' => 'Panama', 'grt' => '1234',
            'location' => 'Batu Ampar', 'eta' => '2026-03-01', 'etd' => '2026-03-05',
        ], $snapshot['job_order']);
        $this->assertSame([
            'currency' => 'USD', 'bank_name' => 'Bank USD', 'account_name' => 'PT. Agency Test', 'account_number' => '111-USD', 'swift_code' => 'TESTIDJA', 'branch' => 'Batam', 'location' => 'Indonesia',
        ], $snapshot['bank']);

        // A year later: a new address, a new bank number, another company name.
        $client->update(['billing_address' => '2 New Road', 'legal_name' => 'Renamed Ltd']);
        BankAccount::where('currency', 'USD')->update(['account_number' => '999-NEW']);
        app(AppSettings::class)->put(CompanyProfile::SETTING, ['name' => 'Renamed Company']);

        $fresh = Invoice::findOrFail($id);
        $this->assertSame('1 Old Road', $fresh->issue_snapshot['client']['address']);
        $this->assertSame('111-USD', $fresh->issue_snapshot['bank']['account_number']);
        $this->assertSame('PT. Agency Test', $fresh->issue_snapshot['company']['name']);

        $this->getJson("/api/v1/invoices/{$id}")
            ->assertOk()
            ->assertJsonPath('data.bank_account.account_number', '111-USD')
            ->assertJsonPath('data.billed_to', 'Acme Shipping Pte Ltd')
            ->assertJsonPath('data.issuer.id', $this->user->id)
            ->assertJsonPath('data.issuer.name', $this->user->name)
            ->assertJsonPath('data.issued_by', $this->user->id)
            ->assertJsonMissingPath('data.issue_snapshot');
        $this->assertNotNull($response->json('data.issued_at'));
    }

    public function test_the_snapshot_is_never_written_to_the_audit_trail(): void
    {
        $this->billingSetup();
        $this->issue($this->draft())->assertOk();

        foreach (Activity::where('subject_type', Invoice::class)->get() as $row) {
            $this->assertStringNotContainsString('issue_snapshot', (string) json_encode($row->attribute_changes));
            $this->assertStringNotContainsString('issue_snapshot', (string) json_encode($row->properties));
        }
    }

    /* ── after issue ───────────────────────────────────────────────────────── */

    public function test_an_issued_invoice_is_locked(): void
    {
        $this->billingSetup();
        $id = $this->draft(['invoiceDate' => '2026-03-01', 'notes' => 'Frozen']);
        $this->issue($id)->assertOk();

        $this->putJson("/api/v1/invoices/{$id}", ['notes' => 'Changed'])->assertUnprocessable()->assertJsonValidationErrors(['invoice']);
        $this->deleteJson("/api/v1/invoices/{$id}")->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->issue($id)->assertUnprocessable()->assertJsonValidationErrors(['status']);

        $invoice = Invoice::findOrFail($id);
        $this->assertSame('Frozen', $invoice->notes);
        $this->assertSame('0001/AST.INV/III/2026', $invoice->invoice_number);
        $this->assertSame(1, $this->invoiceCounter(2026));
    }

    /* ── refusals burn nothing ─────────────────────────────────────────────── */

    /**
     * A refusal is rolled back, so a number taken before it would come back anyway and the counter alone cannot tell. The rule
     * is stricter (D19, D20): refuse before the number is even asked for, so the counter row is not locked for nothing.
     */
    private function assertRefusedBeforeTheNumber(string $id, string $key): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->issue($id)->assertUnprocessable()->assertJsonValidationErrors([$key]);

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => str_contains($sql, 'document_counters'))), 'The number was taken before the refusal.');
    }

    public function test_every_refusal_is_a_422_and_burns_no_number(): void
    {
        // Nothing set up yet: no company, no bank.
        $good = $this->draft(['invoiceDate' => '2026-03-01']);

        // No item line: an empty draft, and one holding only a discount.
        $empty = $this->postDraft($this->jo, [], ['invoiceDate' => '2026-03-01'])->json('data.id');
        $discountOnly = $this->postDraft($this->jo, [['description' => 'Goodwill', 'amount' => '-1.00']], ['invoiceDate' => '2026-03-01'])->json('data.id');
        $this->assertRefusedBeforeTheNumber($empty, 'lines');
        $this->assertRefusedBeforeTheNumber($discountOnly, 'lines');
        $this->assertNull($this->invoiceCounter(2026));

        // A total that is not above zero.
        $item = $this->readyItem($this->jo, '10.00');
        $zero = $this->postDraft($this->jo, [$this->billLine($item), ['description' => 'All of it', 'amount' => '-10.00']], ['invoiceDate' => '2026-03-01'])->json('data.id');
        $this->assertRefusedBeforeTheNumber($zero, 'lines');
        $this->assertNull($this->invoiceCounter(2026));

        // No company name.
        $this->assertRefusedBeforeTheNumber($good, 'company_profile');
        app(AppSettings::class)->put(CompanyProfile::SETTING, ['name' => '   ', 'address' => 'Batam']);
        $this->assertRefusedBeforeTheNumber($good, 'company_profile');
        $this->assertNull($this->invoiceCounter(2026));

        // No bank account for the currency: a default of another currency does not help.
        app(AppSettings::class)->put(CompanyProfile::SETTING, ['name' => 'PT. Agency Test']);
        BankAccount::create(['currency' => 'SGD', 'bank_name' => 'B', 'account_name' => 'A', 'account_number' => '1', 'is_default' => true, 'is_active' => true]);
        $this->assertRefusedBeforeTheNumber($good, 'bank_account');
        $this->assertNull($this->invoiceCounter(2026));

        // An account, but not the default.
        BankAccount::create(['currency' => 'USD', 'bank_name' => 'B', 'account_name' => 'A', 'account_number' => '2', 'is_default' => false, 'is_active' => true]);
        $this->assertRefusedBeforeTheNumber($good, 'bank_account');
        BankAccount::create(['currency' => 'USD', 'bank_name' => 'B', 'account_name' => 'A', 'account_number' => '3', 'is_default' => true, 'is_active' => true]);

        // An item over-billed behind the draft's back.
        $line = InvoiceLine::where('invoice_id', $good)->sole();
        $line->update(['amount' => '100.01']);
        $this->assertRefusedBeforeTheNumber($good, 'lines');
        $this->assertNull($this->invoiceCounter(2026));
        $line->update(['amount' => '100.00']);

        // Everything in order: the very first number.
        $this->issue($good)->assertOk()->assertJsonPath('data.invoice_number', '0001/AST.INV/III/2026');
        $this->assertSame(1, $this->invoiceCounter(2026));

        // Not a draft any more: refused, and the counter stays.
        $this->assertRefusedBeforeTheNumber($good, 'status');
        $this->assertSame(1, $this->invoiceCounter(2026));
    }

    public function test_the_refusals_come_in_their_order(): void
    {
        // No item line comes before the missing company and bank.
        $empty = $this->postDraft($this->jo, [])->json('data.id');
        $this->issue($empty)->assertUnprocessable()->assertJsonValidationErrors(['lines'])->assertJsonMissingValidationErrors(['company_profile']);

        // The missing company comes before the missing bank.
        $good = $this->draft();
        $this->issue($good)->assertUnprocessable()->assertJsonValidationErrors(['company_profile'])->assertJsonMissingValidationErrors(['bank_account']);

        // The missing bank comes before the over-billed item.
        app(AppSettings::class)->put(CompanyProfile::SETTING, ['name' => 'PT. Agency Test']);
        InvoiceLine::where('invoice_id', $good)->update(['amount' => '999.00']);
        $this->issue($good)->assertUnprocessable()->assertJsonValidationErrors(['bank_account'])->assertJsonMissingValidationErrors(['lines']);
    }

    public function test_a_failure_after_the_number_was_taken_gives_it_back(): void
    {
        $this->billingSetup();
        $id = $this->draft(['invoiceDate' => '2026-03-01']);
        $this->withoutExceptionHandling();

        Event::listen('eloquent.updating: '.Invoice::class, fn () => throw new RuntimeException('boom'));

        try {
            $this->issue($id);
            $this->fail('The listener should have stopped the save.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        Event::forget('eloquent.updating: '.Invoice::class);

        $this->assertNull(Invoice::findOrFail($id)->invoice_number);
        $this->assertSame('draft', Invoice::findOrFail($id)->status);

        $this->issue($id)->assertOk()->assertJsonPath('data.invoice_number', '0001/AST.INV/III/2026');
        $this->assertSame(1, $this->invoiceCounter(2026));
    }

    /* ── what is copied when ───────────────────────────────────────────────── */

    public function test_quantity_and_price_are_refreshed_at_issue_and_the_amount_is_not(): void
    {
        $this->billingSetup();
        $item = $this->readyItem($this->jo, '100.00', ['qty' => '2.000', 'unit_price' => '50.00']);
        $id = $this->postDraft($this->jo, [$this->billLine($item)])->json('data.id');

        $item->update(['qty' => '3.000', 'unit_price' => '40.00', 'billing_amount' => '120.00']);

        $this->issue($id)
            ->assertOk()
            ->assertJsonPath('data.lines.0.qty', '3.000')
            ->assertJsonPath('data.lines.0.unit_price', '40.00')
            ->assertJsonPath('data.lines.0.amount', '100.00');

        // After issue the line is a copy: the sheet moves on without it.
        $item->update(['qty' => '9.000']);
        $this->assertSame('3.000', InvoiceLine::where('invoice_id', $id)->sole()->qty);
    }

    public function test_the_description_is_frozen_at_issue(): void
    {
        $this->billingSetup();
        $item = $this->readyItem($this->jo, '100.00', ['description' => 'As it was']);
        $id = $this->postDraft($this->jo, [$this->billLine($item)])->json('data.id');
        $this->issue($id)->assertOk();

        $this->putItem($item->id, ['description' => 'Reworded'])->assertOk();

        $this->getJson("/api/v1/invoices/{$id}")->assertJsonPath('data.lines.0.description', 'As it was');
    }

    public function test_an_item_over_billed_by_a_row_written_directly_is_refused(): void
    {
        $this->billingSetup();
        $item = $this->readyItem($this->jo, '100.00', ['description' => 'Towage']);
        $id = $this->postDraft($this->jo, [$this->billLine($item)])->json('data.id');
        $other = Invoice::create(['job_order_id' => $this->jo->id, 'type' => 'additional', 'status' => 'draft', 'currency' => 'USD']);
        InvoiceLine::create(['invoice_id' => $other->id, 'job_order_item_id' => $item->id, 'description' => 'Row', 'amount' => '0.01']);

        $this->issue($id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines'])
            ->assertJsonPath('errors', fn (array $errors) => str_contains($errors['lines'][0], 'Towage'));
    }

    /* ── the trail ─────────────────────────────────────────────────────────── */

    public function test_issuing_is_on_the_trail_with_who_did_it(): void
    {
        $this->billingSetup();
        $id = $this->draft(['invoiceDate' => '2026-03-01']);

        $this->issue($id)->assertOk();

        $row = Activity::where('event', 'invoice.issued')->sole();
        $this->assertSame('data', $row->log_name);
        $this->assertSame((string) $this->user->id, (string) $row->causer_id);
        $this->assertSame($id, $row->subject_id);
        $this->assertSame('0001/AST.INV/III/2026', $row->properties['display_number']);
        $this->assertSame($this->user->name, Invoice::findOrFail($id)->updated_by);
    }

    public function test_only_who_holds_the_capability_issues_and_marks_paid(): void
    {
        $this->billingSetup();
        $id = $this->draft();
        $this->actAs('Ops');

        $this->issue($id)->assertForbidden();
        $this->postJson("/api/v1/invoices/{$id}/mark-paid")->assertForbidden();
        $this->postJson("/api/v1/invoices/{$id}/revise", ['reason' => 'x'])->assertForbidden();

        $this->actAs('Finance');
        $this->issue($id)->assertOk();
    }

    /* ── mark paid ─────────────────────────────────────────────────────────── */

    private function sent(string $invoiceDate = '2026-03-01'): string
    {
        $this->billingSetup();
        $id = $this->draft(['invoiceDate' => $invoiceDate]);
        $this->issue($id)->assertOk();

        return $id;
    }

    public function test_mark_paid_without_a_date_takes_now(): void
    {
        $id = $this->sent();
        $this->travelTo(Carbon::parse('2026-03-20T04:15:00Z'));

        $this->postJson("/api/v1/invoices/{$id}/mark-paid")->assertOk()->assertJsonPath('data.status', 'paid');

        $this->assertSame('2026-03-20 04:15:00', Invoice::findOrFail($id)->paid_at->utc()->format('Y-m-d H:i:s'));
        $row = Activity::where('event', 'invoice.paid')->sole();
        $this->assertSame('data', $row->log_name);
        $this->assertSame($id, $row->subject_id);
        $this->assertSame((string) $this->user->id, (string) $row->causer_id);
    }

    public function test_a_paid_date_is_noon_in_jakarta(): void
    {
        $id = $this->sent();
        $this->travelTo(Carbon::parse('2026-03-20T04:15:00Z'));

        $this->postJson("/api/v1/invoices/{$id}/mark-paid", ['paidAt' => '2026-03-10'])->assertOk();

        $this->assertSame('2026-03-10 05:00:00', DB::table('invoices')->where('id', $id)->value('paid_at'));
    }

    public function test_a_paid_date_may_be_the_invoice_date_or_today_but_nothing_beyond(): void
    {
        $id = $this->sent('2026-03-01');
        // 01:00 WIB on 21 March: today is the 21st in Jakarta, the 20th in UTC.
        $this->travelTo(Carbon::parse('2026-03-20T18:00:00Z'));

        $this->postJson("/api/v1/invoices/{$id}/mark-paid", ['paidAt' => '2026-02-28'])->assertUnprocessable()->assertJsonValidationErrors(['paidAt']);
        $this->postJson("/api/v1/invoices/{$id}/mark-paid", ['paidAt' => '2026-03-22'])->assertUnprocessable()->assertJsonValidationErrors(['paidAt']);
        $this->postJson("/api/v1/invoices/{$id}/mark-paid", ['paidAt' => 'soon'])->assertUnprocessable()->assertJsonValidationErrors(['paidAt']);
        $this->postJson("/api/v1/invoices/{$id}/mark-paid", ['paidAt' => '0000-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['paidAt']);
        $this->assertSame('sent', Invoice::findOrFail($id)->status);

        $this->postJson("/api/v1/invoices/{$id}/mark-paid", ['paidAt' => '2026-03-21'])->assertOk();
    }

    public function test_the_first_day_counts_as_well(): void
    {
        $id = $this->sent('2026-03-01');
        $this->travelTo(Carbon::parse('2026-03-20T04:15:00Z'));

        $this->postJson("/api/v1/invoices/{$id}/mark-paid", ['paidAt' => '2026-03-01'])->assertOk();
    }

    public function test_only_a_sent_invoice_can_be_marked_paid(): void
    {
        $this->billingSetup();
        $draft = $this->draft();
        $this->postJson("/api/v1/invoices/{$draft}/mark-paid")->assertUnprocessable()->assertJsonValidationErrors(['status']);

        $this->issue($draft)->assertOk();
        $this->postJson("/api/v1/invoices/{$draft}/mark-paid")->assertOk();
        $paidAt = Invoice::findOrFail($draft)->paid_at;

        // Paid is the end of the road: once, and there is no way back.
        $this->postJson("/api/v1/invoices/{$draft}/mark-paid")->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->assertEquals($paidAt, Invoice::findOrFail($draft)->paid_at);

        $other = $this->draft();
        $this->issue($other)->assertOk();
        $this->postJson("/api/v1/invoices/{$other}/revise", ['reason' => 'Wrong'])->assertCreated();
        $this->postJson("/api/v1/invoices/{$other}/mark-paid")->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }
}
