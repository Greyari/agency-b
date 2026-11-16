<?php

namespace Tests\Integration;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\User;
use App\Services\CompanyProfile;
use App\Services\DocumentNumbers;
use App\Services\InvoiceDrafts;
use App\Services\InvoiceLifecycle;
use App\Support\Money;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\BuildsInvoices;

/**
 * What SQLite cannot show: `lockForUpdate()` is a no-op there. Two drafts on one item, an item edit against a bill, a
 * status move against a status move. A second connection stands in for another app instance holding a row.
 *
 * Which lock it holds matters, and PostgreSQL decides what each one proves:
 *  - FOR NO KEY UPDATE conflicts with the FOR UPDATE of the code but not with the FOR KEY SHARE a foreign key check takes on
 *    a parent, so it proves the lock on a row the request only reads (an item a line points at, the job order of a new
 *    invoice). Held under FOR UPDATE, the insert would wait on its own foreign key check and the test could not tell.
 *  - FOR KEY SHARE conflicts only with FOR UPDATE, not with the FOR NO KEY UPDATE of a plain UPDATE, so it proves the lock
 *    on a row the request itself writes (the invoice it moves, the job order whose currency changes). Under anything
 *    stronger the UPDATE would wait by itself at the very end, and the test could not tell either.
 * A writer that both reads and writes a row runs under both: the first is what the brief asks of every writer, the second is what would catch the lock going missing.
 *
 * Nothing is wrapped in a transaction (both connections must see committed rows), so the rows made here are removed explicitly.
 */
final class InvoiceConcurrencyPostgresTest extends PostgresTestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    private const OTHER = 'agency_other_instance';

    private const LOCK_NOT_AVAILABLE = '55P03';

    /** The second app instance of the real races: its own process, its own connection, and it refuses any other database. */
    private const RIVAL = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== $argv[1]) { fwrite(STDERR, 'Refusing to run: not the test database.'); exit(1); }
        try {
            $app->make(App\Services\InvoiceDrafts::class)->create(
                App\Models\JobOrder::findOrFail($argv[2]), ['type' => 'additional'], [['jobOrderItemId' => $argv[3], 'amount' => '60.00']], null,
            );
            echo 'created';
        } catch (Illuminate\Validation\ValidationException) {
            echo 'refused';
        }
        PHP;

    private string $primary;

    private JobOrder $jo;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->primary = (string) config('database.default');
        config(['database.connections.'.self::OTHER => config('database.connections.'.$this->primary)]);
        $this->clean();

        $this->user = $this->actAs('Admin');
        $this->jo = $this->jobOrderFor(null);
    }

    protected function tearDown(): void
    {
        if (isset($this->primary)) {
            DB::setDefaultConnection($this->primary);

            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            while (DB::connection(self::OTHER)->transactionLevel() > 0) {
                DB::connection(self::OTHER)->rollBack();
            }

            DB::purge(self::OTHER);
            $this->clean();
        }

        parent::tearDown();
    }

    private function clean(): void
    {
        DB::table('invoice_lines')->delete();
        DB::table('invoices')->update(['revises_invoice_id' => null]);
        DB::table('invoices')->delete();
        DB::table('bank_accounts')->delete();
        DB::table('job_order_items')->delete();
        DB::table('job_orders')->where('vessel_name', 'MV CATALOG')->delete();
        DB::table('document_counters')->where('scope', DocumentNumbers::INVOICE)->delete();
        DB::table('app_settings')->where('key', CompanyProfile::SETTING)->delete();
    }

    /**
     * Another instance holds the row: the request must fail waiting for it, because it waited.
     */
    private function assertWaitsForTheRow(string $table, string $id, string $mode, Closure $request): void
    {
        $other = DB::connection(self::OTHER);
        $other->beginTransaction();
        $other->select("SELECT id FROM {$table} WHERE id = ? {$mode}", [$id]);
        $this->withoutExceptionHandling();

        try {
            DB::statement("SET lock_timeout = '750ms'");
            $request();
            $this->fail("The request went through while another instance held the {$table} row ({$mode}): it takes no lock on it.");
        } catch (QueryException $e) {
            $this->assertSame(self::LOCK_NOT_AVAILABLE, (string) $e->getCode(), 'It failed for another reason than waiting: '.$e->getMessage());
        } finally {
            DB::statement('RESET lock_timeout');
            $other->rollBack();
        }
    }

    /** @return array<string, array{0: string}> */
    public static function heldModes(): array
    {
        return ['FOR NO KEY UPDATE' => ['FOR NO KEY UPDATE'], 'FOR KEY SHARE' => ['FOR KEY SHARE']];
    }

    /** A committed draft holding a line of `$amount` of a new ready item, with what issuing needs in place. */
    private function committedDraft(string $amount = '100.00'): Invoice
    {
        $this->billingSetup();
        $item = $this->readyItem($this->jo, $amount);
        $id = $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated()->json('data.id');

        return Invoice::findOrFail($id);
    }

    private function committedSent(): Invoice
    {
        $draft = $this->committedDraft();
        $this->postJson("/api/v1/invoices/{$draft->id}/issue")->assertOk();

        return $draft->fresh();
    }

    /* ── one item, two bills ───────────────────────────────────────────────── */

    public function test_a_draft_cannot_bill_an_item_another_instance_holds(): void
    {
        $item = $this->readyItem($this->jo, '100.00');

        // The only lock that can stop this POST: the foreign key check of the line takes FOR KEY SHARE, which does not conflict.
        $this->assertWaitsForTheRow('job_order_items', $item->id, 'FOR NO KEY UPDATE', fn () => $this->postDraft($this->jo, [$this->billLine($item)]));

        $this->assertSame(0, Invoice::count());
        $this->postDraft($this->jo, [$this->billLine($item)])->assertCreated();
    }

    public function test_a_draft_update_cannot_bill_an_item_another_instance_holds(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $draft = Invoice::create(['job_order_id' => $this->jo->id, 'type' => 'additional', 'status' => 'draft', 'currency' => 'USD']);

        $this->assertWaitsForTheRow('job_order_items', $item->id, 'FOR NO KEY UPDATE', fn () => $this->putJson("/api/v1/invoices/{$draft->id}", ['lines' => [$this->billLine($item)]]));

        $this->assertSame(0, InvoiceLine::count());
    }

    /**
     * The real race: a second process waits for as long as it takes, then must read what the first one committed.
     *
     * The first writer goes through update(), not create(): two create() calls on one job order already meet on the job
     * order's row (D32), so only an update, which holds the invoice and the item but not the job order, leaves the item lock
     * as the one thing between them. The rival takes the job order row freely and stops at the item.
     */
    public function test_two_concurrent_drafts_cannot_overbill_one_item(): void
    {
        $item = $this->readyItem($this->jo, '100.00');
        $first = Invoice::create(['job_order_id' => $this->jo->id, 'type' => 'pre_departure', 'status' => 'draft', 'currency' => 'USD']);

        DB::beginTransaction();
        app(InvoiceDrafts::class)->update($first, [], [['jobOrderItemId' => $item->id, 'amount' => '60.00']], null);

        $rival = $this->startRival($item);

        try {
            $this->waitUntilItWaitsOnALock($rival, 'job_order_items');
        } finally {
            DB::commit();
        }

        $rival->wait();

        $this->assertRivalWasRefused($rival, $item);
    }

    /** The same race through create() on both sides: here the job order's row is where they meet. */
    public function test_two_concurrent_new_drafts_meet_on_the_job_order_row(): void
    {
        $item = $this->readyItem($this->jo, '100.00');

        DB::beginTransaction();
        app(InvoiceDrafts::class)->create($this->jo, ['type' => 'pre_departure'], [['jobOrderItemId' => $item->id, 'amount' => '60.00']], null);

        $rival = $this->startRival($item);

        try {
            $this->waitUntilItWaitsOnALock($rival, 'job_orders');
        } finally {
            DB::commit();
        }

        $rival->wait();

        $this->assertRivalWasRefused($rival, $item);
    }

    private function startRival(JobOrderItem $item): Process
    {
        $rival = new Process([PHP_BINARY, '-r', self::RIVAL, DB::connection()->getDatabaseName(), $this->jo->id, $item->id], base_path(), timeout: 120);
        $rival->start();

        return $rival;
    }

    private function assertRivalWasRefused(Process $rival, JobOrderItem $item): void
    {
        $this->assertTrue($rival->isSuccessful(), 'The rival failed: '.trim($rival->getErrorOutput().' '.$rival->getOutput()));
        $this->assertSame('refused', trim($rival->getOutput()), 'The rival billed what the first draft had already taken.');
        $this->assertSame('60.00', Money::format(Money::of(InvoiceLine::where('job_order_item_id', $item->id)->sum('amount'))));
    }

    /** Polls from the other connection (autocommit, so pg_stat_activity is read fresh each time). */
    private function waitUntilItWaitsOnALock(Process $rival, string $table): void
    {
        $deadline = microtime(true) + 60;

        while (microtime(true) < $deadline) {
            $waiting = (int) DB::connection(self::OTHER)->scalar(
                'select count(*) from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid() '
                ."and wait_event_type = 'Lock' and query ilike ?",
                ["%{$table}%"],
            );

            if ($waiting > 0) {
                return;
            }

            if (! $rival->isRunning()) {
                $this->fail('The rival finished without waiting for the open draft. Output: '.trim($rival->getOutput().' '.$rival->getErrorOutput()));
            }

            usleep(50_000);
        }

        $this->fail("The rival was not waiting on {$table} after 60 s. Error output: ".$rival->getErrorOutput());
    }

    /* ── who holds what ────────────────────────────────────────────────────── */

    #[DataProvider('heldModes')]
    public function test_an_item_put_waits_for_the_item(string $mode): void
    {
        $item = $this->readyItem($this->jo, '100.00');

        $this->assertWaitsForTheRow('job_order_items', $item->id, $mode, fn () => $this->putItem($item->id, ['billingAmount' => '50.00']));

        $this->assertSame('100.00', $item->fresh()->billing_amount);
    }

    public function test_an_item_delete_waits_for_the_item(): void
    {
        $item = $this->readyItem($this->jo, '100.00');

        $this->assertWaitsForTheRow('job_order_items', $item->id, 'FOR NO KEY UPDATE', fn () => $this->deleteJson("/api/v1/job-order-items/{$item->id}"));

        $this->assertModelExists($item);
    }

    #[DataProvider('heldModes')]
    public function test_issuing_waits_for_the_invoice(string $mode): void
    {
        $draft = $this->committedDraft();

        $this->assertWaitsForTheRow('invoices', $draft->id, $mode, fn () => $this->postJson("/api/v1/invoices/{$draft->id}/issue"));

        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertNull($draft->fresh()->invoice_number);
        $this->assertSame(0, (int) DB::table('document_counters')->where('scope', DocumentNumbers::INVOICE)->count());
    }

    /**
     * A first issue writes `invoice_number`, a key column for PostgreSQL (a unique index a foreign key could use), so that UPDATE
     * takes FOR UPDATE by itself and waits even without the lock. A re-issue leaves the number alone: only the lock can stop it.
     */
    public function test_reissuing_waits_for_the_invoice_too(): void
    {
        $sent = $this->committedSent();
        $draftId = $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Again'])->assertCreated()->json('data.id');

        $this->assertWaitsForTheRow('invoices', $draftId, 'FOR KEY SHARE', fn () => $this->postJson("/api/v1/invoices/{$draftId}/issue"));

        $this->assertSame('draft', Invoice::findOrFail($draftId)->status);
    }

    #[DataProvider('heldModes')]
    public function test_revising_waits_for_the_invoice(string $mode): void
    {
        $sent = $this->committedSent();

        $this->assertWaitsForTheRow('invoices', $sent->id, $mode, fn () => $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Locked out']));

        $this->assertSame('sent', $sent->fresh()->status);
        $this->assertSame(1, Invoice::count());
    }

    #[DataProvider('heldModes')]
    public function test_marking_paid_waits_for_the_invoice(string $mode): void
    {
        $sent = $this->committedSent();

        $this->assertWaitsForTheRow('invoices', $sent->id, $mode, fn () => $this->postJson("/api/v1/invoices/{$sent->id}/mark-paid"));

        $this->assertSame('sent', $sent->fresh()->status);
    }

    #[DataProvider('heldModes')]
    public function test_a_draft_put_waits_for_the_invoice(string $mode): void
    {
        $draft = $this->committedDraft();

        $this->assertWaitsForTheRow('invoices', $draft->id, $mode, fn () => $this->putJson("/api/v1/invoices/{$draft->id}", ['notes' => 'Locked out']));

        $this->assertNull($draft->fresh()->notes);
    }

    public function test_deleting_a_draft_waits_for_the_invoice(): void
    {
        $draft = $this->committedDraft();

        $this->assertWaitsForTheRow('invoices', $draft->id, 'FOR NO KEY UPDATE', fn () => $this->deleteJson("/api/v1/invoices/{$draft->id}"));

        $this->assertModelExists($draft);
    }

    public function test_discarding_a_revision_waits_for_the_previous_version_too(): void
    {
        $sent = $this->committedSent();
        $draftId = $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Open'])->assertCreated()->json('data.id');

        // The parent is written last, so without its lock the request would change the draft first.
        $this->assertWaitsForTheRow('invoices', $sent->id, 'FOR KEY SHARE', fn () => $this->deleteJson("/api/v1/invoices/{$draftId}"));

        $this->assertSame('void', $sent->fresh()->status);
        $this->assertNotNull(Invoice::find($draftId));
    }

    public function test_a_new_invoice_waits_for_the_job_order(): void
    {
        // Same lock as a currency change: without it a currency change could slip past the first invoice (D32).
        $this->assertWaitsForTheRow('job_orders', $this->jo->id, 'FOR NO KEY UPDATE', fn () => $this->postDraft($this->jo, []));

        $this->assertSame(0, Invoice::count());
    }

    #[DataProvider('heldModes')]
    public function test_a_currency_change_waits_for_the_job_order(string $mode): void
    {
        $this->assertWaitsForTheRow('job_orders', $this->jo->id, $mode, fn () => $this->putJson("/api/v1/job-orders/{$this->jo->id}", ['currency' => 'SGD']));

        $this->assertSame('USD', $this->jo->fresh()->currency);
    }

    /* ── the number ────────────────────────────────────────────────────────── */

    public function test_issuing_holds_its_number_until_the_transaction_ends(): void
    {
        $this->travelTo(Carbon::parse('2099-06-01 03:00:00', 'UTC'));
        $draft = $this->committedDraft();

        DB::beginTransaction();
        $issued = app(InvoiceLifecycle::class)->issue($draft, $this->user);
        $this->assertSame('0001/AST.INV/VI/2099', $issued->invoice_number);

        DB::setDefaultConnection(self::OTHER);

        try {
            DB::statement("SET lock_timeout = '750ms'");
            app(DocumentNumbers::class)->next(DocumentNumbers::INVOICE, 2099);
            $this->fail('A second instance issued a number while the invoice was still uncommitted.');
        } catch (QueryException $e) {
            $this->assertSame(self::LOCK_NOT_AVAILABLE, (string) $e->getCode());
        } finally {
            DB::setDefaultConnection($this->primary);
        }

        DB::rollBack();

        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertSame(1, app(DocumentNumbers::class)->next(DocumentNumbers::INVOICE, 2099), 'the number is free again');
    }
}
