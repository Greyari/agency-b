<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\SignsInThroughPassport;
use Tests\TestCase;

/** Bulk user handling: export of the filtered list, and import with template, preview, per-row reasons. */
class UserExportImportTest extends TestCase
{
    use RefreshDatabase, SignsInThroughPassport;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('Admin', ['name' => 'Root Admin', 'email' => 'root@agency.local']);
        Passport::actingAs($this->admin);
    }

    private function csv(string $body, string $name = 'users.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $body);
    }

    /** @param  array<int, array<int, string>>  $rows */
    private function xlsx(array $rows): UploadedFile
    {
        $raw = Excel::raw(new class($rows) implements FromArray
        {
            public function __construct(private array $rows) {}

            public function array(): array
            {
                return $this->rows;
            }
        }, ExcelWriter::XLSX);

        return UploadedFile::fake()->createWithContent('users.xlsx', $raw);
    }

    private function importUsers(UploadedFile $file, bool $dryRun): TestResponse
    {
        return $this->post('/api/v1/users/import', ['file' => $file, 'dry_run' => $dryRun ? '1' : '0'], ['Accept' => 'application/json']);
    }

    /* ── export ───────────────────────────────────────────────────────────────── */

    public function test_the_export_follows_the_active_filters_and_never_contains_passwords(): void
    {
        $this->makeUser('Ops', ['name' => 'Alice Ops', 'email' => 'alice@agency.local', 'phone' => '0778123']);
        $this->makeUser('Ops', ['name' => 'Bob Ops', 'email' => 'bob@agency.local', 'is_active' => false]);
        $this->makeUser('Finance', ['name' => 'Carol Fin', 'email' => 'carol@agency.local']);

        $response = $this->get('/api/v1/users/export?format=csv&role=Ops&status=active')->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
        $this->assertStringContainsString('users.csv', $response->headers->get('content-disposition'));
        $this->assertStringContainsString('alice@agency.local', $csv);
        $this->assertStringNotContainsString('bob@agency.local', $csv, 'inactive filtered out');
        $this->assertStringNotContainsString('carol@agency.local', $csv, 'other role filtered out');
        $this->assertStringNotContainsString('root@agency.local', $csv);
        $this->assertStringNotContainsStringIgnoringCase('password', explode("\n", $csv)[0], 'no password-ish column in the header');
        $this->assertStringNotContainsString('$2y$', $csv, 'no password hash');
        $this->assertStringContainsString('Name,Email,Role,Status,Phone', ltrim($csv, "\xEF\xBB\xBF"));
    }

    public function test_a_spreadsheet_cannot_be_turned_into_a_formula_through_a_user_name(): void
    {
        $this->makeUser('Ops', ['name' => '=HYPERLINK("http://evil.test","click")', 'email' => 'f1@agency.local']);
        $this->makeUser('Ops', ['name' => '@SUM(A1)', 'email' => 'f2@agency.local']);
        $this->makeUser('Ops', ['name' => '+1+1', 'email' => 'f3@agency.local']);

        $csv = $this->get('/api/v1/users/export?format=csv&role=Ops')->assertOk()->streamedContent();

        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertStringNotContainsString(',@SUM', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'@SUM", $csv);
        $this->assertStringContainsString("'+1+1", $csv);
    }

    public function test_the_export_can_be_an_excel_workbook_and_is_audited(): void
    {
        $this->makeUser('Ops', ['email' => 'alice@agency.local']);

        $response = $this->get('/api/v1/users/export?format=xlsx')->assertOk();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('content-type'));

        $row = Activity::where('log_name', 'export')->where('event', 'users.exported')->firstOrFail();
        $this->assertSame($this->admin->id, $row->causer_id);
        $this->assertSame('xlsx', $row->properties['format']);
        $this->assertSame(2, $row->properties['rows']);
    }

    public function test_the_export_records_which_filters_were_used(): void
    {
        $this->get('/api/v1/users/export?format=csv&role=Finance&search=ca&status=active')->assertOk()->streamedContent();

        $row = Activity::where('event', 'users.exported')->firstOrFail();
        $this->assertSame('Finance', $row->properties['filters']['role']);
        $this->assertSame('ca', $row->properties['filters']['search']);
        $this->assertSame('active', $row->properties['filters']['status']);
    }

    public function test_only_administrators_export_or_import(): void
    {
        Passport::actingAs($this->makeUser('Finance'));

        $this->get('/api/v1/users/export')->assertForbidden();
        $this->get('/api/v1/users/import/template')->assertForbidden();
        $this->importUsers($this->csv("name,email,role\nA,a@x.test,Ops\n"), false)->assertForbidden();
        $this->assertSame(0, User::where('email', 'a@x.test')->count());
    }

    /* ── import: template ─────────────────────────────────────────────────────── */

    public function test_the_template_lists_the_columns_and_the_valid_roles(): void
    {
        $response = $this->get('/api/v1/users/import/template')->assertOk();
        $body = $response->streamedContent();

        $this->assertStringContainsString('template', $response->headers->get('content-disposition'));
        $this->assertStringContainsString('name,email,role,phone', ltrim($body, "\xEF\xBB\xBF"));
        foreach (User::ROLES as $role) {
            $this->assertStringContainsString($role, $body);
        }
    }

    /* ── import: preview and commit ───────────────────────────────────────────── */

    public function test_a_preview_validates_every_row_and_writes_nothing(): void
    {
        $body = "name,email,role,phone\n"
            ."Good One,good1@agency.local,Ops,0778111222\n"
            ."Good Two,good2@agency.local,finance,\n"
            .",nameless@agency.local,Ops,\n"
            ."Bad Mail,not-an-email,Ops,\n"
            ."Bad Role,badrole@agency.local,Wizard,\n"
            ."Dup Of Db,root@agency.local,Ops,\n"
            ."Dup In File,good1@agency.local,Ops,\n";

        $result = $this->importUsers($this->csv($body), true)->assertOk()->json();

        $this->assertSame(['total' => 7, 'created' => 0, 'valid' => 2, 'failed' => 5], $result['summary']);
        $this->assertSame(0, User::where('email', 'like', '%@agency.local')->count() - 1, 'only the pre-existing admin exists');

        $byRow = collect($result['rows'])->keyBy('row');
        $this->assertSame('valid', $byRow[2]['status']);
        $this->assertSame('valid', $byRow[3]['status']);
        $this->assertSame('Finance', $byRow[3]['role'], 'role matched case-insensitively and normalised');
        $this->assertSame('failed', $byRow[4]['status']);
        $this->assertArrayHasKey('name', $byRow[4]['errors']);
        $this->assertArrayHasKey('email', $byRow[5]['errors']);
        $this->assertArrayHasKey('role', $byRow[6]['errors']);
        $this->assertArrayHasKey('email', $byRow[7]['errors'], 'already in the system');
        $this->assertArrayHasKey('email', $byRow[8]['errors'], 'repeated inside the file');
        $this->assertArrayNotHasKey('temporaryPassword', $byRow[2], 'no password is created in a preview');
    }

    public function test_commit_creates_the_valid_rows_with_temporary_passwords_and_reports_the_rest(): void
    {
        $body = "name,email,role,phone\nGood One,good1@agency.local,Ops,0778111222\nBad Mail,nope,Ops,\nGood Two,GOOD2@Agency.local,PR,\n";

        $result = $this->importUsers($this->csv($body), false)->assertOk()->json();

        $this->assertSame(['total' => 3, 'created' => 2, 'valid' => 0, 'failed' => 1], $result['summary']);

        $one = User::where('email', 'good1@agency.local')->firstOrFail();
        $this->assertSame('Ops', $one->role);
        $this->assertSame('0778111222', $one->phone);
        $this->assertTrue($one->is_active);
        $this->assertTrue($one->must_change_password);

        $created = collect($result['rows'])->where('status', 'created');
        $this->assertCount(2, $created);
        foreach ($created as $row) {
            $user = User::where('email', mb_strtolower($row['email']))->firstOrFail();
            $this->assertTrue(Hash::check($row['temporaryPassword'], $user->password));
        }
        $this->assertSame('good2@agency.local', User::where('role', 'PR')->firstOrFail()->email, 'e-mail stored lower-case');
        $this->assertNull(collect($result['rows'])->firstWhere('status', 'failed')['temporaryPassword'] ?? null);
    }

    public function test_an_import_is_audited_without_any_password(): void
    {
        $result = $this->importUsers($this->csv("name,email,role\nA One,a1@agency.local,Ops\nB Two,b2@agency.local,Finance\nBad,bad,Ops\n"), false)->assertOk()->json();

        $summary = Activity::where('event', 'users.imported')->firstOrFail();
        $this->assertSame('admin', $summary->log_name);
        $this->assertSame(2, $summary->properties['created']);
        $this->assertSame(1, $summary->properties['failed']);
        $this->assertSame(2, Activity::where('event', 'user.created')->count());

        foreach ($result['rows'] as $row) {
            if (isset($row['temporaryPassword'])) {
                foreach (Activity::all() as $activity) {
                    $this->assertStringNotContainsString($row['temporaryPassword'], json_encode($activity->getAttributes()));
                }
            }
        }
    }

    public function test_an_imported_user_cannot_use_the_api_until_they_choose_a_password(): void
    {
        $this->preparePassportClient();
        $result = $this->importUsers($this->csv("name,email,role\nNew Hire,hire@agency.local,Ops\n"), false)->assertOk()->json();
        $temporary = $result['rows'][0]['temporaryPassword'];

        $tokens = $this->signIn('hire@agency.local', password: $temporary)->assertOk()->assertJsonPath('mustChangePassword', true)->json();

        $this->asToken($tokens['accessToken'])->getJson('/api/v1/clients')->assertForbidden()->assertJsonPath('code', 'password_change_required');
    }

    public function test_commit_is_all_or_nothing_for_the_rows_it_accepts(): void
    {
        // A database failure halfway must not leave the first rows behind. Force one by making a later row's
        // insert collide through a unique e-mail that validation cannot see (created concurrently, simulated).
        Event::listen('eloquent.creating: '.User::class, function (User $user) {
            if ($user->email === 'boom@agency.local') {
                throw new RuntimeException('simulated database failure');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->importUsers($this->csv("name,email,role\nA,a@agency.local,Ops\nB,boom@agency.local,Ops\nC,c@agency.local,Ops\n"), false);
            $this->fail('the simulated failure should have surfaced');
        } catch (RuntimeException $e) {
            $this->assertSame('simulated database failure', $e->getMessage());
        }

        $this->assertSame(0, User::whereIn('email', ['a@agency.local', 'c@agency.local'])->count(), 'rolled back');
    }

    /* ── import: file handling ────────────────────────────────────────────────── */

    public function test_a_semicolon_separated_file_with_a_byte_order_mark_is_understood(): void
    {
        $body = "\xEF\xBB\xBFName;E-mail;Role;Phone\nSemi Colon;semi@agency.local;Ops;07781\n";

        $result = $this->importUsers($this->csv($body), true)->assertOk()->json();

        $this->assertSame(1, $result['summary']['valid']);
        $this->assertSame('semi@agency.local', $result['rows'][0]['email']);
    }

    public function test_an_excel_workbook_is_accepted_too(): void
    {
        $file = $this->xlsx([['name', 'email', 'role', 'phone'], ['Sheet Person', 'sheet@agency.local', 'Finance', '0778999']]);

        $result = $this->importUsers($file, false)->assertOk()->json();

        $this->assertSame(1, $result['summary']['created']);
        $this->assertSame('Finance', User::where('email', 'sheet@agency.local')->firstOrFail()->role);
    }

    public function test_missing_columns_empty_files_and_wrong_types_are_refused_clearly(): void
    {
        $this->importUsers($this->csv("name,role\nNo Email,Ops\n"), true)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->importUsers($this->csv(''), true)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->importUsers($this->csv("name,email,role\n"), true)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->importUsers(UploadedFile::fake()->create('users.exe', 4), true)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post('/api/v1/users/import', [], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_a_file_over_the_row_limit_is_refused_with_advice(): void
    {
        $rows = collect(range(1, 501))->map(fn ($i) => "User $i,user$i@bulk.test,Ops")->implode("\n");

        $this->importUsers($this->csv("name,email,role\n".$rows), true)
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame(0, User::where('email', 'like', '%@bulk.test')->count());
    }

    public function test_formula_looking_cells_are_imported_as_text_never_executed(): void
    {
        $this->importUsers($this->csv("name,email,role\n=2+2,f@agency.local,Ops\n"), false)->assertOk();

        $this->assertSame('=2+2', User::where('email', 'f@agency.local')->firstOrFail()->name);
    }
}
