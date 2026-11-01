<?php

namespace Tests\Integration;

use App\Services\DocumentNumbers;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * A number is never issued twice, even when two app instances ask at the same moment. SQLite cannot prove it (no
 * row locks). Tests 1–5 need no second process: the first transaction takes a number and does not commit; a second
 * connection ("another instance" to the service) asks with a short lock_timeout. A correct issuer makes it WAIT, so
 * it fails with 55P03 (lock_not_available) precisely because it waited.
 *
 * Waiting is not enough. A read-then-write issuer (read last + 1, then UPDATE the counter row) waits on the same
 * row lock, so it passes tests 1, 3 and 5, and then writes the number it read before it waited: a duplicate. Test 6
 * lets a real second PHP process wait without a timeout and requires it to issue 2 once the first commits. Without
 * a counter row such an issuer does not wait at all, which tests 2 and 4 catch as well.
 * Adapted from SRP's ReportNumberConcurrencyTest.
 *
 * No wrapping transaction (both connections must see committed rows): it uses 2098/2099 and cleans its own rows.
 */
final class DocumentNumbersConcurrencyTest extends PostgresTestCase
{
    use RefreshDatabase;

    /** No wrapping transaction: see the class note. */
    protected $connectionsToTransact = [];

    private const OTHER = 'agency_other_instance';

    private const LOCK_NOT_AVAILABLE = '55P03';

    /**
     * Test 6's second app instance: boots the application in its own process (same environment, so the same
     * database), refuses to touch any other database than the one it is given, and prints the number it gets.
     */
    private const WAITER = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== $argv[1]) {
            fwrite(STDERR, 'Refusing to run: not the test database.');
            exit(1);
        }
        echo $app->make(App\Services\DocumentNumbers::class)->next(App\Services\DocumentNumbers::JOB_ORDER, 2099);
        PHP;

    private string $primary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->primary = (string) config('database.default');
        config(['database.connections.'.self::OTHER => config('database.connections.'.$this->primary)]);
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        if (isset($this->primary)) {
            DB::setDefaultConnection($this->primary);

            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            DB::purge(self::OTHER);
            $this->cleanUp();
        }

        parent::tearDown();
    }

    private function cleanUp(): void
    {
        DB::table('document_counters')->whereIn('year', [2098, 2099])->delete();
    }

    private function onOtherInstance(callable $work): mixed
    {
        DB::setDefaultConnection(self::OTHER);

        try {
            DB::statement("SET lock_timeout = '750ms'");

            return $work();
        } finally {
            DB::setDefaultConnection($this->primary);
        }
    }

    private function next(int $year, string $scope = DocumentNumbers::JOB_ORDER): int
    {
        return app(DocumentNumbers::class)->next($scope, $year);
    }

    private function assertBlocksOnTheOtherTransaction(int $year): void
    {
        try {
            $this->onOtherInstance(fn () => $this->next($year));
        } catch (QueryException $e) {
            $this->assertSame(self::LOCK_NOT_AVAILABLE, (string) $e->getCode(), 'The second instance failed for another reason than waiting: '.$e->getCode());

            return;
        }

        $this->fail('The second instance did NOT wait: it issued a number while the first had not committed. That is a duplicate.');
    }

    /** Polls from the other connection (autocommit, so pg_stat_activity is read fresh each time) until the waiter waits on a lock. */
    private function waitUntilItWaitsOnALock(Process $waiter): void
    {
        $deadline = microtime(true) + 60;

        while (microtime(true) < $deadline) {
            $waiting = (int) $this->onOtherInstance(fn () => DB::scalar(
                'select count(*) from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid() '
                ."and wait_event_type = 'Lock' and query ilike '%document_counters%'"
            ));

            if ($waiting > 0) {
                return;
            }

            if (! $waiter->isRunning()) {
                $this->fail('The second instance finished without waiting for the open number. Output: '.trim($waiter->getOutput().' '.$waiter->getErrorOutput()));
            }

            usleep(50_000);
        }

        $this->fail('The second instance was not waiting on the counter row after 60 s. Error output: '.$waiter->getErrorOutput());
    }

    public function test_a_second_instance_waits_for_an_uncommitted_number_instead_of_repeating_it(): void
    {
        DB::table('document_counters')->insert(['scope' => DocumentNumbers::JOB_ORDER, 'year' => 2099, 'last' => 0, 'created_at' => now(), 'updated_at' => now()]);

        DB::beginTransaction();
        $this->assertSame(1, $this->next(2099));
        $this->assertBlocksOnTheOtherTransaction(2099);
        DB::commit();

        $this->assertSame(2, $this->onOtherInstance(fn () => $this->next(2099)));
    }

    /** The FIRST number of a year races too: neither writer has seen the row yet. */
    public function test_the_first_number_of_a_year_is_race_safe_too(): void
    {
        DB::beginTransaction();
        $this->assertSame(1, $this->next(2098));
        $this->assertBlocksOnTheOtherTransaction(2098);
        DB::commit();

        $this->assertSame(2, $this->onOtherInstance(fn () => $this->next(2098)));
    }

    public function test_a_rolled_back_writer_gives_its_number_back(): void
    {
        DB::beginTransaction();
        $this->assertSame(1, $this->next(2099));
        DB::rollBack();

        $this->assertSame(1, $this->onOtherInstance(fn () => $this->next(2099)));
    }

    public function test_two_instances_taking_turns_never_share_a_number(): void
    {
        $numbers = [];

        for ($i = 0; $i < 20; $i++) {
            $numbers[] = $i % 2 === 0 ? $this->next(2099) : $this->onOtherInstance(fn () => $this->next(2099));
        }

        $this->assertSame(range(1, 20), $numbers);
    }

    public function test_an_open_job_order_number_does_not_block_another_scope(): void
    {
        DB::beginTransaction();
        $this->assertSame(1, $this->next(2099));

        $this->assertSame(1, $this->onOtherInstance(fn () => $this->next(2099, 'invoice')));

        DB::commit();
    }

    /** The real race: the second instance waits for as long as it takes, and must then issue the NEXT number. */
    public function test_a_waiting_instance_issues_the_next_number_once_the_first_commits(): void
    {
        DB::table('document_counters')->insert(['scope' => DocumentNumbers::JOB_ORDER, 'year' => 2099, 'last' => 0, 'created_at' => now(), 'updated_at' => now()]);

        DB::beginTransaction();
        $this->assertSame(1, $this->next(2099));

        $waiter = new Process([PHP_BINARY, '-r', self::WAITER, DB::connection()->getDatabaseName()], base_path(), timeout: 120);
        $waiter->start();

        try {
            $this->waitUntilItWaitsOnALock($waiter);
        } finally {
            DB::commit();
        }

        $waiter->wait();

        $this->assertTrue($waiter->isSuccessful(), 'The second instance failed: '.trim($waiter->getErrorOutput().' '.$waiter->getOutput()));
        $this->assertSame('2', trim($waiter->getOutput()), 'The second instance repeated a number instead of issuing the next one.');
    }
}
