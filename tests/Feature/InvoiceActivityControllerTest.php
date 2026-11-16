<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsReportData;
use Tests\TestCase;

/** GET invoices/{id}/activities: the feed on the invoice screen. This invoice and its current lines, newest first, nothing about the people behind it but a name. */
final class InvoiceActivityControllerTest extends TestCase
{
    use BuildsReportData;
    use RefreshDatabase;

    private User $user;

    private JobOrder $jo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->actAs('Finance');
        $this->billingSetup();
        $this->jo = $this->jobOrderFor($this->client('Acme'));
    }

    /** @return list<array<string, mixed>> */
    private function feed(string $invoiceId): array
    {
        return $this->getJson("/api/v1/invoices/{$invoiceId}/activities")->assertOk()->json('data');
    }

    public function test_it_lists_the_invoice_and_its_lines_newest_first(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item, '60.00')], ['invoiceDate' => '2026-11-05']);

        $feed = $this->feed($sent->id);

        $this->assertSame('invoice.issued', $feed[0]['event']);
        $this->assertSame('Invoice created', end($feed)['description']);
        $this->assertContains('Invoice line created', array_column($feed, 'description'));
        $this->assertContains('Invoice updated', array_column($feed, 'description'));

        $times = array_column($feed, 'created_at');
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times);
    }

    public function test_every_row_has_exactly_these_keys_and_the_causer_only_a_name(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item)]);

        foreach ($this->feed($sent->id) as $row) {
            $this->assertSame(['id', 'event', 'description', 'created_at', 'causer', 'changes'], array_keys($row));
            $this->assertSame(['name'], array_keys($row['causer']));
            $this->assertSame($this->user->name, $row['causer']['name']);
            $this->assertIsArray($row['changes']);
        }
    }

    public function test_the_response_leaks_nothing_of_the_causer_account(): void
    {
        $sent = $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '100.00'))]);

        $body = $this->getJson("/api/v1/invoices/{$sent->id}/activities")->assertOk()->getContent();

        $this->assertStringNotContainsString($this->user->email, $body);
        $this->assertStringNotContainsString('password', $body);
        $this->assertStringNotContainsString('role', $body);
        $this->assertStringNotContainsString('ip_address', $body);
        $this->assertStringNotContainsString('user_agent', $body);
    }

    public function test_changes_show_field_old_and_new(): void
    {
        $sent = $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '100.00'))]);

        $issued = collect($this->feed($sent->id))->first(fn (array $row) => $row['description'] === 'Invoice updated' && $row['changes'] !== []);
        $status = collect($issued['changes'])->firstWhere('field', 'status');

        $this->assertSame(['field' => 'status', 'old' => 'draft', 'new' => 'sent'], $status);
    }

    public function test_an_event_with_properties_instead_of_changes_still_answers_an_empty_list(): void
    {
        $sent = $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '100.00'))]);

        $issued = collect($this->feed($sent->id))->firstWhere('event', 'invoice.issued');

        $this->assertSame('Invoice issued', $issued['description']);
        $this->assertSame([], $issued['changes']);
    }

    public function test_another_invoices_rows_are_absent(): void
    {
        $mine = $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '100.00'))]);
        $other = $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '50.00'))]);

        $ids = array_column($this->feed($mine->id), 'id');
        $theirs = Activity::where('subject_id', $other->id)->orWhereIn('subject_id', $other->lines()->pluck('id'))->pluck('id')->all();

        $this->assertNotEmpty($ids);
        $this->assertSame([], array_intersect($ids, $theirs));
    }

    public function test_a_line_removed_from_a_draft_leaves_the_invoice_feed_but_not_the_trail(): void
    {
        $keep = $this->readyItem($this->jo, '10.00');
        $drop = $this->readyItem($this->jo, '20.00');
        $draft = $this->postDraft($this->jo, [$this->billLine($keep), $this->billLine($drop)])->assertCreated()->json('data');
        $droppedLine = collect($draft['lines'])->firstWhere('job_order_item_id', $drop->id)['id'];

        $this->putJson("/api/v1/invoices/{$draft['id']}", ['lines' => [$this->billLine($keep)]])->assertOk();

        $lineRows = Activity::where('subject_type', InvoiceLine::class)->where('subject_id', $droppedLine)->count();
        $this->assertGreaterThan(0, $lineRows, 'the row of the removed line is still in the trail');
        $feed = array_column($this->feed($draft['id']), 'id');
        $this->assertSame([], array_intersect($feed, Activity::where('subject_id', $droppedLine)->pluck('id')->all()));
    }

    public function test_at_most_200_rows_come_back_the_newest_ones(): void
    {
        $sent = $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '100.00'))]);
        $rows = [];

        for ($i = 1; $i <= 205; $i++) {
            $rows[] = [
                'log_name' => 'data', 'description' => "Row {$i}", 'subject_type' => Invoice::class, 'subject_id' => $sent->id, 'event' => 'updated',
                'created_at' => now()->addMinutes($i), 'updated_at' => now()->addMinutes($i),
            ];
        }

        DB::table('activity_log')->insert($rows);

        $feed = $this->feed($sent->id);

        $this->assertCount(200, $feed);
        $this->assertSame('Row 205', $feed[0]['description']);
        $this->assertSame('Row 6', $feed[199]['description']);
    }

    public function test_a_row_of_a_user_with_a_numeric_subject_id_does_not_get_in_the_way(): void
    {
        $sent = $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '100.00'))]);
        DB::table('activity_log')->insert([
            'log_name' => 'auth', 'description' => 'Signed in', 'subject_type' => User::class, 'subject_id' => '7', 'event' => 'login',
            'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute(),
        ]);

        $this->assertNotContains('login', array_column($this->feed($sent->id), 'event'));
    }

    public function test_an_empty_invoice_answers_its_own_row_only(): void
    {
        $draft = $this->postDraft($this->jo, [])->assertCreated()->json('data.id');

        $this->assertSame(['Invoice created'], array_column($this->feed($draft), 'description'));
    }

    public function test_the_feed_is_read_open_to_every_role(): void
    {
        $sent = $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '100.00'))]);

        foreach (['Admin', 'Ops', 'Finance', 'PR'] as $role) {
            Passport::actingAs(User::factory()->create(['role' => $role]));

            $this->assertNotEmpty($this->feed($sent->id), $role);
        }
    }

    public function test_a_malformed_or_unknown_id_is_a_404(): void
    {
        $this->getJson('/api/v1/invoices/abc/activities')->assertNotFound();
        $this->getJson('/api/v1/invoices/'.Str::uuid7().'/activities')->assertNotFound();
    }
}
