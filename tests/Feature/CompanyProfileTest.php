<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\User;
use App\Services\CompanyProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsReportData;
use Tests\TestCase;

/** The company printed at the top of every invoice (app_settings `company_profile`): read by everyone, written by settings.billing. */
final class CompanyProfileTest extends TestCase
{
    use BuildsReportData;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->actAs('Admin');
    }

    private function putProfile(array $body)
    {
        return $this->putJson('/api/v1/settings/company-profile', $body);
    }

    /** @return array<string, string|null> */
    private function stored(): array
    {
        return app(CompanyProfile::class)->get();
    }

    public function test_an_empty_profile_has_all_keys_set_to_null(): void
    {
        $this->getJson('/api/v1/settings/company-profile')->assertOk()->assertExactJson([
            'data' => [
                'name' => null, 'address' => null, 'npwp' => null, 'phone' => null,
                'email' => null, 'tagline' => null, 'fax' => null, 'website' => null,
            ],
        ]);
    }

    public function test_a_put_answers_the_new_profile_and_a_get_reads_it_back(): void
    {
        $full = [
            'name' => 'PT. AST', 'address' => 'Jl. Raya 1, Batam', 'npwp' => '01.234.567.8-901.000',
            'phone' => '+62 778 123', 'email' => 'finance@ast.test',
            'tagline' => 'Marine Transport, Vessel Charter', 'fax' => '+62 778 456', 'website' => 'www.awak.co.id',
        ];

        $this->putProfile($full)->assertOk()->assertExactJson(['data' => $full]);
        $this->getJson('/api/v1/settings/company-profile')->assertOk()->assertExactJson(['data' => $full]);
    }

    public function test_a_partial_put_keeps_the_other_fields(): void
    {
        $this->putProfile(['name' => 'PT. AST', 'phone' => '123', 'tagline' => 'Agency'])->assertOk();

        $this->putProfile(['address' => 'Batam'])->assertOk()->assertExactJson(['data' => [
            'name' => 'PT. AST', 'address' => 'Batam', 'npwp' => null, 'phone' => '123',
            'email' => null, 'tagline' => 'Agency', 'fax' => null, 'website' => null,
        ]]);
    }

    public function test_an_empty_string_and_a_null_clear_a_field(): void
    {
        $this->putProfile(['name' => 'PT. AST', 'phone' => '123', 'email' => 'a@b.test'])->assertOk();

        $this->putProfile(['phone' => '', 'email' => null])->assertOk()->assertJsonPath('data.phone', null)->assertJsonPath('data.email', null)->assertJsonPath('data.name', 'PT. AST');
        $this->assertNull($this->stored()['phone']);
    }

    public function test_unknown_keys_are_ignored(): void
    {
        $this->putProfile(['name' => 'PT. AST', 'logo' => 'x', 'isAdmin' => true])->assertOk();

        $this->assertSame(['name', 'address', 'npwp', 'phone', 'email', 'tagline', 'fax', 'website'], array_keys($this->stored()));
        $this->assertSame('PT. AST', $this->stored()['name']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badBodies(): array
    {
        return [
            'an invalid email' => [['email' => 'not-an-email'], 'email'],
            'an email too long' => [['email' => str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 63).'.com'], 'email'],
            'a name too long' => [['name' => str_repeat('x', 256)], 'name'],
            'a tagline too long' => [['tagline' => str_repeat('x', 256)], 'tagline'],
            'an address too long' => [['address' => str_repeat('x', 1001)], 'address'],
            'an npwp too long' => [['npwp' => str_repeat('1', 33)], 'npwp'],
            'a phone too long' => [['phone' => str_repeat('1', 65)], 'phone'],
            'a fax too long' => [['fax' => str_repeat('1', 65)], 'fax'],
            'a website too long' => [['website' => str_repeat('x', 256)], 'website'],
            'a list as a name' => [['name' => ['x']], 'name'],
            'a number as an address' => [['address' => 12], 'address'],
            'a NUL byte' => [['name' => "a\u{0}b"], 'name'],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('badBodies')]
    public function test_a_bad_value_is_a_422_and_changes_nothing(array $body, string $key): void
    {
        $this->putProfile(['name' => 'PT. AST'])->assertOk();

        $this->putProfile($body)->assertUnprocessable()->assertJsonValidationErrors([$key]);

        $this->assertSame('PT. AST', $this->stored()['name']);
    }

    public function test_the_widest_allowed_values_fit(): void
    {
        $this->putProfile([
            'name' => str_repeat('n', 255), 'address' => str_repeat('a', 1000), 'npwp' => str_repeat('1', 32),
            'phone' => str_repeat('2', 64), 'email' => str_repeat('e', 64).'@example.com',
            'tagline' => str_repeat('t', 255), 'fax' => str_repeat('3', 64), 'website' => 'www.awak.co.id',
        ])->assertOk();
    }

    /* ── the trail ─────────────────────────────────────────────────────────── */

    public function test_an_unchanged_put_writes_no_audit_row(): void
    {
        $this->putProfile(['name' => 'PT. AST', 'phone' => '123'])->assertOk();
        $before = Activity::where('event', 'settings.company_profile_changed')->count();

        $this->putProfile(['name' => 'PT. AST'])->assertOk();
        $this->putProfile(['phone' => '123', 'email' => null, 'address' => ''])->assertOk();
        $this->putProfile([])->assertOk();

        $this->assertSame($before, Activity::where('event', 'settings.company_profile_changed')->count());
    }

    public function test_a_change_is_on_the_admin_trail_with_old_and_new(): void
    {
        $this->putProfile(['name' => 'PT. AST'])->assertOk();
        $this->putProfile(['name' => 'PT. AST Renamed', 'phone' => '123', 'email' => 'x@y.test'])->assertOk();

        $row = Activity::where('event', 'settings.company_profile_changed')->latest('id')->firstOrFail();

        $this->assertSame('admin', $row->log_name);
        $this->assertSame($this->admin->id, $row->causer_id);
        $this->assertNull($row->subject_id);
        $this->assertNotNull($row->ip_address);
        $this->assertSame([
            'name' => ['old' => 'PT. AST', 'new' => 'PT. AST Renamed'],
            'phone' => ['old' => null, 'new' => '123'],
            'email' => ['old' => null, 'new' => 'x@y.test'],
        ], $row->properties['changes']);
    }

    public function test_the_admin_screen_renders_the_change_as_field_old_new(): void
    {
        $this->putProfile(['name' => 'PT. AST'])->assertOk();
        $this->putProfile(['name' => 'PT. AST Renamed'])->assertOk();

        $row = collect($this->getJson('/api/v1/audit/logs?scope=admin&event=settings.company_profile_changed')->assertOk()->json('data'))->first();

        $this->assertSame([['field' => 'name', 'old' => 'PT. AST', 'new' => 'PT. AST Renamed']], $row['changes']);
    }

    public function test_a_put_records_who_saved_the_setting(): void
    {
        $this->putProfile(['name' => 'PT. AST'])->assertOk();

        $this->assertSame($this->admin->email, DB::table('app_settings')->where('key', CompanyProfile::SETTING)->value('updated_by'));
    }

    /* ── what reads it ─────────────────────────────────────────────────────── */

    public function test_an_issue_prints_the_profile_as_it_is_when_the_invoice_goes_out(): void
    {
        BankAccount::create(['currency' => 'USD', 'bank_name' => 'Bank', 'account_name' => 'A', 'account_number' => '1', 'is_default' => true]);
        $jobOrder = $this->jobOrderFor(null);
        $this->putProfile(['name' => 'PT. AST Today', 'npwp' => '99.999'])->assertOk();

        $sent = $this->sentInvoice($jobOrder, [$this->billLine($this->readyItem($jobOrder, '10.00'))]);
        $this->putProfile(['name' => 'PT. AST Tomorrow'])->assertOk();

        $this->assertSame('PT. AST Today', $sent->fresh()->issue_snapshot['company']['name']);
        $this->assertSame('99.999', $sent->fresh()->issue_snapshot['company']['npwp']);
    }

    public function test_an_issue_without_a_company_name_is_refused(): void
    {
        BankAccount::create(['currency' => 'USD', 'bank_name' => 'Bank', 'account_name' => 'A', 'account_number' => '1', 'is_default' => true]);
        $jobOrder = $this->jobOrderFor(null);
        $draft = $this->postDraft($jobOrder, [$this->billLine($this->readyItem($jobOrder, '10.00'))])->assertCreated()->json('data.id');
        $this->putProfile(['name' => 'PT. AST'])->assertOk();
        $this->putProfile(['name' => ''])->assertOk();

        $this->postJson("/api/v1/invoices/{$draft}/issue")->assertUnprocessable()->assertJsonValidationErrors(['company_profile']);
    }

    /* ── access ────────────────────────────────────────────────────────────── */

    public function test_every_signed_in_role_reads_it_and_only_settings_billing_writes_it(): void
    {
        $this->putProfile(['name' => 'PT. AST'])->assertOk();

        foreach (['Finance', 'Ops', 'PR'] as $role) {
            Passport::actingAs(User::factory()->create(['role' => $role]));

            $this->getJson('/api/v1/settings/company-profile')->assertOk()->assertJsonPath('data.name', 'PT. AST');
            $this->putProfile(['name' => 'Hijacked'])->assertForbidden();
        }

        $this->assertSame('PT. AST', $this->stored()['name']);
    }

    public function test_a_regrant_of_settings_billing_lets_finance_write(): void
    {
        $this->grant('Finance', 'settings.billing');
        Passport::actingAs(User::factory()->create(['role' => 'Finance']));

        $this->putProfile(['name' => 'PT. AST'])->assertOk();

        $this->assertSame('PT. AST', $this->stored()['name']);
    }

    public function test_the_service_reports_only_real_changes(): void
    {
        $profile = app(CompanyProfile::class);

        $this->assertSame(['name' => ['old' => null, 'new' => 'A']], $profile->put(['name' => 'A', 'phone' => null], 'tester'));
        $this->assertSame([], $profile->put(['name' => 'A'], 'tester'));
        $this->assertSame(['name' => ['old' => 'A', 'new' => null]], $profile->put(['name' => null], 'tester'));
        $this->assertSame([], $profile->put(['bogus' => 'x'], 'tester'));
        $this->assertSame('tester', DB::table('app_settings')->where('key', CompanyProfile::SETTING)->value('updated_by'));
    }
}
