<?php

namespace Tests\Integration;

use App\Models\AgencyVessel;
use App\Models\JobOrder;
use App\Services\DocumentNumbers;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The production path: the number is born from WRITING a job order, and it is held until that write commits. */
final class JobOrderNumberLockTest extends PostgresTestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    private const OTHER = 'agency_other_instance';

    private string $primary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->primary = (string) config('database.default');
        config(['database.connections.'.self::OTHER => config('database.connections.'.$this->primary)]);
        DB::table('document_counters')->where('year', 2099)->delete();
    }

    protected function tearDown(): void
    {
        if (isset($this->primary)) {
            DB::setDefaultConnection($this->primary);

            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            DB::purge(self::OTHER);
            DB::table('document_counters')->where('year', 2099)->delete();
        }

        parent::tearDown();
    }

    public function test_creating_a_job_order_holds_its_number_until_the_transaction_ends(): void
    {
        $this->travelTo(Carbon::parse('2099-06-01 03:00:00', 'UTC'));

        DB::beginTransaction();
        $vessel = AgencyVessel::create(['name' => 'MV LOCK TEST']);
        $jobOrder = JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name]);
        $this->assertSame('0001/AST.JO/2099', $jobOrder->jo_number);

        DB::setDefaultConnection(self::OTHER);

        try {
            DB::statement("SET lock_timeout = '750ms'");
            app(DocumentNumbers::class)->next(DocumentNumbers::JOB_ORDER, 2099);
            $this->fail('A second instance issued a number while the job order was still uncommitted.');
        } catch (QueryException $e) {
            $this->assertSame('55P03', (string) $e->getCode());
        } finally {
            DB::setDefaultConnection($this->primary);
        }

        DB::rollBack();

        $this->assertSame(0, JobOrder::withTrashed()->where('vessel_name', 'MV LOCK TEST')->count());
    }
}
