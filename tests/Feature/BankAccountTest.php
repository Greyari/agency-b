<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Invoice;
use App\Models\User;
use App\Services\AppSettings;
use App\Services\CompanyProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsReportData;
use Tests\TestCase;

/** The accounts an invoice is paid into (spec §4.4): one default per currency, and the default is what an issue takes. */
final class BankAccountTest extends TestCase
{
    use BuildsReportData;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->actAs('Admin');
    }

    /** @param  array<string, mixed>  $over */
    private function payload(array $over = []): array
    {
        return array_merge([
            'currency' => 'USD', 'bankName' => 'Bank Mandiri', 'accountName' => 'PT AST', 'accountNumber' => '123-456-789',
            'swiftCode' => 'BMRIIDJA', 'branch' => 'Batam',
        ], $over);
    }

    /** @param  array<string, mixed>  $over */
    private function create(array $over = []): TestResponse
    {
        return $this->postJson('/api/v1/bank-accounts', $this->payload($over));
    }

    private function id(array $over = []): string
    {
        return $this->create($over)->assertCreated()->json('data.id');
    }

    private function isDefault(string $id): bool
    {
        return (bool) BankAccount::findOrFail($id)->is_default;
    }

    /* ── create ────────────────────────────────────────────────────────────── */

    public function test_an_account_is_created_with_the_answer_a_list_row_has(): void
    {
        $response = $this->create()->assertCreated();

        $data = $response->json('data');
        $this->assertSame('USD', $data['currency']);
        $this->assertSame('Bank Mandiri', $data['bank_name']);
        $this->assertSame('PT AST', $data['account_name']);
        $this->assertSame('123-456-789', $data['account_number']);
        $this->assertSame('BMRIIDJA', $data['swift_code']);
        $this->assertSame('Batam', $data['branch']);
        $this->assertTrue($data['is_active']);
        $this->assertTrue($data['is_default']);
        $this->assertSame(0, $data['invoices_count']);
        $this->assertTrue(Str::isUuid($data['id']));
    }

    public function test_the_first_active_account_of_a_currency_becomes_its_default_whatever_was_asked(): void
    {
        $first = $this->id(['isDefault' => false]);
        $second = $this->id(['accountNumber' => '2']);

        $this->assertTrue($this->isDefault($first));
        $this->assertFalse($this->isDefault($second));
    }

    public function test_an_inactive_first_account_is_no_default_and_the_next_active_one_is(): void
    {
        $inactive = $this->id(['isActive' => false]);
        $active = $this->id(['accountNumber' => '2']);

        $this->assertFalse($this->isDefault($inactive));
        $this->assertTrue($this->isDefault($active), 'the first ACTIVE account of the currency');
    }

    public function test_a_new_default_replaces_the_old_one_in_the_same_request(): void
    {
        $old = $this->id();
        $new = $this->id(['accountNumber' => '2', 'isDefault' => true]);

        $this->assertFalse($this->isDefault($old));
        $this->assertTrue($this->isDefault($new));
        $this->assertSame(1, BankAccount::where('currency', 'USD')->where('is_default', true)->count());
    }

    public function test_every_currency_keeps_its_own_default(): void
    {
        $usd = $this->id();
        $sgd = $this->id(['currency' => 'SGD']);
        $idr = $this->id(['currency' => 'IDR']);
        $newUsd = $this->id(['accountNumber' => '2', 'isDefault' => true]);

        $this->assertFalse($this->isDefault($usd));
        $this->assertTrue($this->isDefault($newUsd));
        $this->assertTrue($this->isDefault($sgd));
        $this->assertTrue($this->isDefault($idr));
    }

    public function test_the_default_move_is_on_the_trail_for_both_accounts(): void
    {
        $old = $this->id();
        $new = $this->id(['accountNumber' => '2', 'isDefault' => true]);

        $unset = Activity::where('subject_type', BankAccount::class)->where('subject_id', $old)->where('event', 'updated')->firstOrFail();

        $this->assertSame($this->admin->id, $unset->causer_id);
        $this->assertFalse($unset->attribute_changes['attributes']['is_default']);
        $this->assertSame(1, Activity::where('subject_type', BankAccount::class)->where('subject_id', $new)->where('event', 'created')->count());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badPayloads(): array
    {
        return [
            'no currency' => [['currency' => null], 'currency'],
            'unknown currency' => [['currency' => 'EUR'], 'currency'],
            'currency in lower case' => [['currency' => 'usd'], 'currency'],
            'no bank name' => [['bankName' => ''], 'bankName'],
            'bank name too long' => [['bankName' => str_repeat('x', 256)], 'bankName'],
            'no account name' => [['accountName' => null], 'accountName'],
            'account name too long' => [['accountName' => str_repeat('x', 256)], 'accountName'],
            'no account number' => [['accountNumber' => ''], 'accountNumber'],
            'account number too long' => [['accountNumber' => str_repeat('1', 65)], 'accountNumber'],
            'swift too long' => [['swiftCode' => str_repeat('X', 35)], 'swiftCode'],
            'branch too long' => [['branch' => str_repeat('x', 256)], 'branch'],
            'default is not a boolean' => [['isDefault' => 'maybe'], 'isDefault'],
            'active is not a boolean' => [['isActive' => 'maybe'], 'isActive'],
            'a list as a name' => [['bankName' => ['a']], 'bankName'],
            'a NUL in the bank name' => [['bankName' => 'Bank'.chr(0).'X'], 'bankName'],
            'a NUL in the account name' => [['accountName' => 'PT'.chr(0).'AST'], 'accountName'],
            'a NUL in the account number' => [['accountNumber' => '1'.chr(0).'2'], 'accountNumber'],
            'a NUL in the swift code' => [['swiftCode' => 'BM'.chr(0).'RI'], 'swiftCode'],
            'a NUL in the branch' => [['branch' => 'Ba'.chr(0).'tam'], 'branch'],
        ];
    }

    /** @param  array<string, mixed>  $over */
    #[DataProvider('badPayloads')]
    public function test_a_bad_payload_is_a_422_on_the_camel_case_key(array $over, string $key): void
    {
        $this->create($over)->assertUnprocessable()->assertJsonValidationErrors([$key]);

        $this->assertSame(0, BankAccount::count());
    }

    /** @param  array<string, mixed>  $over */
    #[DataProvider('badPayloads')]
    public function test_the_same_bad_values_are_a_422_on_a_put(array $over, string $key): void
    {
        if ($key === 'currency') {
            $this->markTestSkipped('The currency is not editable.');
        }

        $id = $this->id();

        $this->putJson("/api/v1/bank-accounts/{$id}", $over)->assertUnprocessable();
    }

    public function test_the_widest_allowed_values_fit(): void
    {
        $this->create([
            'bankName' => str_repeat('b', 255), 'accountName' => str_repeat('a', 255), 'accountNumber' => str_repeat('1', 64),
            'swiftCode' => str_repeat('S', 34), 'branch' => str_repeat('r', 255),
        ])->assertCreated();
    }

    public function test_swift_code_and_branch_are_optional(): void
    {
        $this->create(['swiftCode' => null, 'branch' => ''])->assertCreated()->assertJsonPath('data.swift_code', null)->assertJsonPath('data.branch', null);
        $this->postJson('/api/v1/bank-accounts', ['currency' => 'SGD', 'bankName' => 'B', 'accountName' => 'A', 'accountNumber' => '1'])->assertCreated();
    }

    public function test_default_and_active_together_with_inactive_is_refused_before_anything_is_written(): void
    {
        $this->create(['isDefault' => true, 'isActive' => false])->assertUnprocessable()->assertJsonValidationErrors(['isDefault']);

        $this->assertSame(0, BankAccount::count());
    }

    public function test_an_unknown_key_is_ignored_and_an_is_default_in_snake_case_is_not_read(): void
    {
        $first = $this->id();
        $second = $this->id(['accountNumber' => '2', 'is_default' => true]);

        $this->assertTrue($this->isDefault($first));
        $this->assertFalse($this->isDefault($second));
    }

    /* ── update ────────────────────────────────────────────────────────────── */

    public function test_a_put_is_partial(): void
    {
        $id = $this->id();

        $this->putJson("/api/v1/bank-accounts/{$id}", ['bankName' => 'Bank BNI'])->assertOk()
            ->assertJsonPath('data.bank_name', 'Bank BNI')
            ->assertJsonPath('data.account_name', 'PT AST')
            ->assertJsonPath('data.account_number', '123-456-789')
            ->assertJsonPath('data.swift_code', 'BMRIIDJA')
            ->assertJsonPath('data.branch', 'Batam')
            ->assertJsonPath('data.is_default', true)
            ->assertJsonPath('data.is_active', true);
    }

    public function test_an_explicit_null_clears_the_swift_code_and_the_branch_only(): void
    {
        $id = $this->id();

        $this->putJson("/api/v1/bank-accounts/{$id}", ['swiftCode' => null, 'branch' => ''])->assertOk()
            ->assertJsonPath('data.swift_code', null)
            ->assertJsonPath('data.branch', null)
            ->assertJsonPath('data.bank_name', 'Bank Mandiri');
    }

    /** @return array<string, array{0: string}> */
    public static function requiredKeys(): array
    {
        return ['bankName' => ['bankName'], 'accountName' => ['accountName'], 'accountNumber' => ['accountNumber'], 'isDefault' => ['isDefault'], 'isActive' => ['isActive']];
    }

    #[DataProvider('requiredKeys')]
    public function test_a_null_on_a_required_field_is_a_422_and_changes_nothing(string $key): void
    {
        $id = $this->id();

        $this->putJson("/api/v1/bank-accounts/{$id}", [$key => null])->assertUnprocessable()->assertJsonValidationErrors([$key]);

        $this->assertSame('Bank Mandiri', BankAccount::findOrFail($id)->bank_name);
    }

    public function test_the_currency_cannot_change(): void
    {
        $id = $this->id();

        $this->putJson("/api/v1/bank-accounts/{$id}", ['currency' => 'SGD'])->assertUnprocessable()->assertJsonValidationErrors(['currency']);
        $this->putJson("/api/v1/bank-accounts/{$id}", ['currency' => 'USD'])->assertUnprocessable()->assertJsonValidationErrors(['currency']);

        $this->assertSame('USD', BankAccount::findOrFail($id)->currency);
    }

    public function test_an_unchanged_put_writes_no_audit_row(): void
    {
        $id = $this->id();
        $before = Activity::where('subject_id', $id)->count();

        $this->putJson("/api/v1/bank-accounts/{$id}", ['bankName' => 'Bank Mandiri'])->assertOk();

        $this->assertSame($before, Activity::where('subject_id', $id)->count());
    }

    public function test_making_an_account_the_default_by_put_moves_the_default(): void
    {
        $old = $this->id();
        $new = $this->id(['accountNumber' => '2']);

        $this->putJson("/api/v1/bank-accounts/{$new}", ['isDefault' => true])->assertOk()->assertJsonPath('data.is_default', true);

        $this->assertFalse($this->isDefault($old));
        $this->assertTrue($this->isDefault($new));
    }

    public function test_unsetting_the_default_leaves_the_currency_without_one(): void
    {
        $id = $this->id();

        $this->putJson("/api/v1/bank-accounts/{$id}", ['isDefault' => false])->assertOk()->assertJsonPath('data.is_default', false);

        $this->assertSame(0, BankAccount::where('is_default', true)->count());
    }

    public function test_deactivating_the_default_clears_the_flag(): void
    {
        $id = $this->id();

        $this->putJson("/api/v1/bank-accounts/{$id}", ['isActive' => false])->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.is_default', false);
    }

    public function test_deactivating_with_default_true_in_the_same_request_is_refused(): void
    {
        $id = $this->id();

        $this->putJson("/api/v1/bank-accounts/{$id}", ['isActive' => false, 'isDefault' => true])->assertUnprocessable()->assertJsonValidationErrors(['isDefault']);

        $this->assertTrue($this->isDefault($id));
        $this->assertTrue(BankAccount::findOrFail($id)->is_active);
    }

    public function test_an_inactive_account_cannot_be_made_the_default(): void
    {
        $this->id();
        $inactive = $this->id(['accountNumber' => '2', 'isActive' => false]);

        $this->putJson("/api/v1/bank-accounts/{$inactive}", ['isDefault' => true])->assertUnprocessable()->assertJsonValidationErrors(['isDefault']);
    }

    public function test_reactivating_an_account_does_not_make_it_the_default_again(): void
    {
        $id = $this->id();
        $this->putJson("/api/v1/bank-accounts/{$id}", ['isActive' => false])->assertOk();

        $this->putJson("/api/v1/bank-accounts/{$id}", ['isActive' => true])->assertOk()->assertJsonPath('data.is_default', false);
    }

    public function test_without_an_active_default_an_issue_is_refused_on_the_bank_account(): void
    {
        app(AppSettings::class)->put(CompanyProfile::SETTING, ['name' => 'PT. Agency Test']);
        $account = $this->id();
        $jobOrder = $this->jobOrderFor(null);
        $draft = $this->postDraft($jobOrder, [$this->billLine($this->readyItem($jobOrder, '100.00'))])->assertCreated()->json('data.id');

        $this->putJson("/api/v1/bank-accounts/{$account}", ['isActive' => false])->assertOk();

        $this->postJson("/api/v1/invoices/{$draft}/issue")->assertUnprocessable()->assertJsonValidationErrors(['bank_account']);
        $this->assertSame('draft', Invoice::findOrFail($draft)->status);
    }

    /* ── delete ────────────────────────────────────────────────────────────── */

    public function test_an_account_that_is_on_an_invoice_cannot_be_deleted(): void
    {
        $this->billingSetup();
        $jobOrder = $this->jobOrderFor(null);
        $sent = $this->sentInvoice($jobOrder, [$this->billLine($this->readyItem($jobOrder, '100.00'))]);

        $this->deleteJson("/api/v1/bank-accounts/{$sent->bank_account_id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['bankAccount'])
            ->assertJsonPath('errors.bankAccount.0', 'This account is on an invoice; deactivate it instead.');

        $this->assertNotNull(BankAccount::find($sent->bank_account_id));
    }

    public function test_an_unused_account_is_deleted_and_the_deletion_is_on_the_trail(): void
    {
        $id = $this->id();

        $this->deleteJson("/api/v1/bank-accounts/{$id}")->assertNoContent();

        $this->assertNull(BankAccount::find($id));
        $row = Activity::where('subject_id', $id)->where('event', 'deleted')->firstOrFail();
        $this->assertSame($this->admin->id, $row->causer_id);
    }

    /* ── list ──────────────────────────────────────────────────────────────── */

    public function test_the_list_counts_invoices_and_is_ordered(): void
    {
        $this->billingSetup();
        $this->id(['currency' => 'USD', 'bankName' => 'Zeta Bank', 'accountNumber' => '9']);
        $this->id(['currency' => 'SGD', 'bankName' => 'Alpha Bank', 'accountNumber' => '8']);
        $jobOrder = $this->jobOrderFor(null);
        $this->sentInvoice($jobOrder, [$this->billLine($this->readyItem($jobOrder, '100.00'))]);

        $rows = $this->getJson('/api/v1/bank-accounts')->assertOk()->json('data');

        $this->assertSame(
            ['IDR Bank IDR', 'SGD Bank SGD', 'SGD Alpha Bank', 'USD Bank USD', 'USD Zeta Bank'],
            array_map(fn (array $row) => $row['currency'].' '.$row['bank_name'], $rows),
            'currency, then the default first, then the bank name',
        );
        $this->assertSame([0, 0, 0, 1, 0], array_column($rows, 'invoices_count'));
    }

    public function test_the_list_filters_by_currency_and_by_active_only(): void
    {
        $this->id(['currency' => 'USD']);
        $this->id(['currency' => 'USD', 'accountNumber' => '2', 'isActive' => false]);
        $this->id(['currency' => 'SGD']);

        $this->assertCount(3, $this->getJson('/api/v1/bank-accounts')->assertOk()->json('data'));
        $this->assertCount(2, $this->getJson('/api/v1/bank-accounts?currency=USD')->assertOk()->json('data'));
        $this->assertCount(2, $this->getJson('/api/v1/bank-accounts?activeOnly=1')->assertOk()->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/bank-accounts?currency=USD&activeOnly=true')->assertOk()->json('data'));
        $this->assertCount(3, $this->getJson('/api/v1/bank-accounts?activeOnly=0')->assertOk()->json('data'));
        $this->getJson('/api/v1/bank-accounts?currency=EUR')->assertUnprocessable()->assertJsonValidationErrors(['currency']);
        $this->getJson('/api/v1/bank-accounts?activeOnly=maybe')->assertUnprocessable()->assertJsonValidationErrors(['activeOnly']);
    }

    public function test_an_empty_list_is_an_empty_data_array(): void
    {
        $this->getJson('/api/v1/bank-accounts')->assertOk()->assertExactJson(['data' => []]);
    }

    /* ── the trail ─────────────────────────────────────────────────────────── */

    public function test_create_update_and_delete_each_leave_a_row_with_the_causer(): void
    {
        $id = $this->id();
        $this->putJson("/api/v1/bank-accounts/{$id}", ['branch' => 'Jakarta'])->assertOk();
        $this->deleteJson("/api/v1/bank-accounts/{$id}")->assertNoContent();

        $events = Activity::where('subject_type', BankAccount::class)->where('subject_id', $id)->orderBy('id')->get();

        $this->assertSame(['created', 'updated', 'deleted'], $events->pluck('event')->all());
        $this->assertSame([$this->admin->id], $events->pluck('causer_id')->unique()->values()->all());
        $this->assertSame('Jakarta', $events[1]->attribute_changes['attributes']['branch']);
    }

    /* ── access ────────────────────────────────────────────────────────────── */

    public function test_a_malformed_id_is_a_404(): void
    {
        $this->putJson('/api/v1/bank-accounts/abc', ['bankName' => 'x'])->assertNotFound();
        $this->deleteJson('/api/v1/bank-accounts/abc')->assertNotFound();
        $this->putJson('/api/v1/bank-accounts/'.Str::uuid7(), ['bankName' => 'x'])->assertNotFound();
    }

    public function test_finance_and_ops_read_but_do_not_write(): void
    {
        $id = $this->id();

        foreach (['Finance', 'Ops', 'PR'] as $role) {
            Passport::actingAs(User::factory()->create(['role' => $role]));

            $this->getJson('/api/v1/bank-accounts')->assertOk()->assertJsonCount(1, 'data');
            $this->postJson('/api/v1/bank-accounts', $this->payload())->assertForbidden();
            $this->putJson("/api/v1/bank-accounts/{$id}", ['bankName' => 'x'])->assertForbidden();
            $this->deleteJson("/api/v1/bank-accounts/{$id}")->assertForbidden();
        }

        $this->assertSame('Bank Mandiri', BankAccount::findOrFail($id)->bank_name);
    }

    public function test_a_regrant_of_settings_billing_lets_finance_write(): void
    {
        $this->grant('Finance', 'settings.billing');
        Passport::actingAs(User::factory()->create(['role' => 'Finance']));

        $this->create()->assertCreated();
    }

    /* ── the one race SQLite can stage ─────────────────────────────────────── */

    public function test_a_default_that_appears_between_the_check_and_the_insert_is_a_422_not_a_500(): void
    {
        // The first account of a currency has no row to lock, so the unique index is its only guard. A rival default lands
        // after the check and before the insert, which is what this listener stages.
        BankAccount::creating(function () {
            DB::table('bank_accounts')->insert([
                'id' => (string) Str::uuid7(), 'currency' => 'USD', 'bank_name' => 'Rival', 'account_name' => 'Rival', 'account_number' => '0',
                'is_default' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->create()->assertUnprocessable()->assertJsonValidationErrors(['isDefault']);

        $this->assertSame(0, BankAccount::count(), 'the rival and the new account were both rolled back');
    }
}
