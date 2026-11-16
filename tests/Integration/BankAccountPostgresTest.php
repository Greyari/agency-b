<?php

namespace Tests\Integration;

use App\Models\BankAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsInvoices;

/**
 * What only PostgreSQL can show about bank accounts: the partial unique index refuses a second default, the write waits on the
 * accounts of its currency, and a default that appears between the check and the insert is a 422, not a 500.
 *
 * `lockForUpdate()` is a no-op on SQLite. A second connection stands in for another app instance; nothing is wrapped in a
 * transaction (both connections must see committed rows), so the rows made here are removed explicitly.
 */
final class BankAccountPostgresTest extends PostgresTestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    private const OTHER = 'agency_other_instance';

    private const LOCK_NOT_AVAILABLE = '55P03';

    private string $primary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->primary = (string) config('database.default');
        config(['database.connections.'.self::OTHER => config('database.connections.'.$this->primary)]);
        $this->clean();

        $this->actAs('Admin');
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
        DB::table('bank_accounts')->delete();
    }

    /** @return array<string, mixed> */
    private function payload(array $over = []): array
    {
        return array_merge(['currency' => 'USD', 'bankName' => 'Bank', 'accountName' => 'PT AST', 'accountNumber' => (string) Str::random(8)], $over);
    }

    private function row(string $currency, bool $default, string $name = 'Bank'): array
    {
        return [
            'id' => (string) Str::uuid7(), 'currency' => $currency, 'bank_name' => $name, 'account_name' => 'PT AST', 'account_number' => '1',
            'is_default' => $default, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    public function test_a_second_default_inserted_directly_is_refused_by_the_index(): void
    {
        DB::table('bank_accounts')->insert($this->row('USD', true));
        DB::table('bank_accounts')->insert($this->row('USD', false));
        DB::table('bank_accounts')->insert($this->row('SGD', true));

        try {
            DB::table('bank_accounts')->insert($this->row('USD', true));
            $this->fail('A second default of one currency was accepted.');
        } catch (QueryException $e) {
            $this->assertSame('23505', (string) $e->getCode());
        }

        $this->assertSame(1, BankAccount::where('currency', 'USD')->where('is_default', true)->count());
    }

    public function test_a_store_with_a_new_default_waits_for_the_accounts_of_that_currency(): void
    {
        $row = $this->row('USD', true);
        DB::table('bank_accounts')->insert($row);
        $id = $row['id'];
        $other = DB::connection(self::OTHER);
        $other->beginTransaction();
        $other->select('SELECT id FROM bank_accounts WHERE id = ? FOR NO KEY UPDATE', [$id]);
        $this->withoutExceptionHandling();

        try {
            DB::statement("SET lock_timeout = '750ms'");
            $this->postJson('/api/v1/bank-accounts', $this->payload(['isDefault' => true]));
            $this->fail('The store went through while another instance held an account of that currency: it takes no lock.');
        } catch (QueryException $e) {
            $this->assertSame(self::LOCK_NOT_AVAILABLE, (string) $e->getCode(), 'It failed for another reason than waiting: '.$e->getMessage());
        } finally {
            DB::statement('RESET lock_timeout');
            $other->rollBack();
        }

        $this->assertSame(1, BankAccount::count());
        $this->assertTrue((bool) BankAccount::findOrFail($id)->is_default);
    }

    public function test_an_update_that_moves_the_default_waits_too(): void
    {
        DB::table('bank_accounts')->insert($this->row('USD', true, 'Old'));
        $new = $this->row('USD', false, 'New');
        DB::table('bank_accounts')->insert($new);
        $old = DB::table('bank_accounts')->where('bank_name', 'Old')->value('id');
        $other = DB::connection(self::OTHER);
        $other->beginTransaction();
        $other->select('SELECT id FROM bank_accounts WHERE id = ? FOR NO KEY UPDATE', [$old]);
        $this->withoutExceptionHandling();

        try {
            DB::statement("SET lock_timeout = '750ms'");
            $this->putJson('/api/v1/bank-accounts/'.$new['id'], ['isDefault' => true]);
            $this->fail('The update went through while another instance held the old default: it takes no lock.');
        } catch (QueryException $e) {
            $this->assertSame(self::LOCK_NOT_AVAILABLE, (string) $e->getCode(), $e->getMessage());
        } finally {
            DB::statement('RESET lock_timeout');
            $other->rollBack();
        }

        $this->assertTrue((bool) BankAccount::findOrFail($old)->is_default);
        $this->assertFalse((bool) BankAccount::findOrFail($new['id'])->is_default);
    }

    public function test_a_default_that_another_instance_commits_between_the_check_and_the_insert_is_a_422(): void
    {
        // The first account of a currency has no row to lock, so the unique index is its only guard. The other instance's
        // default is committed (autocommit, its own connection) after our check found nothing and before our insert.
        BankAccount::creating(function () {
            DB::connection(self::OTHER)->table('bank_accounts')->insert($this->row('USD', true, 'Rival'));
        });

        $this->postJson('/api/v1/bank-accounts', $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['isDefault']);

        $this->assertSame(['Rival'], BankAccount::pluck('bank_name')->all(), 'only the rival remains; ours was rolled back, and the connection still works (no 25P02)');
    }

    public function test_the_same_race_through_an_update_is_a_422_too(): void
    {
        DB::table('bank_accounts')->insert($this->row('USD', false, 'Waiting'));
        $waiting = DB::table('bank_accounts')->value('id');
        // After the old default was unset and before ours is saved, the rival's default lands.
        BankAccount::updating(function (BankAccount $account) {
            if ($account->is_default && $account->isDirty('is_default')) {
                DB::connection(self::OTHER)->table('bank_accounts')->insert($this->row('USD', true, 'Rival'));
            }
        });

        $this->putJson("/api/v1/bank-accounts/{$waiting}", ['isDefault' => true])->assertUnprocessable()->assertJsonValidationErrors(['isDefault']);

        $this->assertFalse((bool) BankAccount::findOrFail($waiting)->is_default);
    }

    public function test_the_ordinary_default_move_commits_on_postgres(): void
    {
        $first = $this->postJson('/api/v1/bank-accounts', $this->payload())->assertCreated()->json('data.id');
        $second = $this->postJson('/api/v1/bank-accounts', $this->payload(['isDefault' => true]))->assertCreated()->json('data.id');

        $this->assertFalse((bool) BankAccount::findOrFail($first)->is_default);
        $this->assertTrue((bool) BankAccount::findOrFail($second)->is_default);
    }
}
