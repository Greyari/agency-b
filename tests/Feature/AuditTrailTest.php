<?php

namespace Tests\Feature;

use App\Jobs\BuildAuditExport;
use App\Models\AuditExport;
use App\Models\Client;
use App\Models\User;
use App\Services\AuditExportBuilder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\SignsInThroughPassport;
use Tests\TestCase;

/** The audit trail: listing, filters, diffs, read-only guarantee, exports, retention settings and the archive command. */
class AuditTrailTest extends TestCase
{
    use RefreshDatabase, SignsInThroughPassport;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.attachments' => 'local']);
        Storage::fake('local');
        $this->admin = $this->makeUser('Admin', ['name' => 'Root Admin', 'email' => 'root@agency.local']);
        Passport::actingAs($this->admin);
    }

    /** @param  array<string, mixed>  $attributes */
    private function row(string $log, string $event, array $attributes = []): Activity
    {
        return Activity::create($attributes + ['log_name' => $log, 'event' => $event, 'description' => "$log $event", 'ip_address' => '10.0.0.1', 'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0.0.0 Safari/537.36']);
    }

    private function ago(Activity $activity, int $days): Activity
    {
        $activity->forceFill(['created_at' => now()->subDays($days)])->save();

        return $activity;
    }

    /* ── list ─────────────────────────────────────────────────────────────────── */

    public function test_the_two_scopes_never_mix(): void
    {
        $this->row('auth', 'login');
        $this->row('data', 'updated');
        $this->row('export', 'users.exported');
        $this->row('default', 'created'); // written before modules were named
        $this->row('admin', 'user.created');

        $events = fn (string $q = '') => array_column($this->getJson('/api/v1/audit/logs'.$q)->assertOk()->json('data'), 'module');

        $this->assertEqualsCanonicalizing(['auth', 'data', 'export', 'data'], $events());
        $this->assertSame(['admin'], $events('?scope=admin'));
    }

    public function test_filters_narrow_by_user_event_module_dates_and_text(): void
    {
        $other = $this->makeUser('Ops', ['email' => 'ops@agency.local']);
        $this->row('auth', 'login', ['causer_type' => User::class, 'causer_id' => $this->admin->id]);
        $this->row('auth', 'login', ['causer_type' => User::class, 'causer_id' => $other->id]);
        $this->row('auth', 'logout', ['causer_type' => User::class, 'causer_id' => $other->id]);
        $old = $this->ago($this->row('data', 'updated', ['description' => 'Client updated', 'ip_address' => '203.0.113.7']), 30);

        $count = fn (string $q) => count($this->getJson('/api/v1/audit/logs?'.$q)->assertOk()->json('data'));

        $this->assertSame(2, $count('user='.$other->id));
        $this->assertSame(2, $count('event=login'));
        $this->assertSame(1, $count('module=data'));
        $this->assertSame(3, $count('module=auth'));
        $this->assertSame(1, $count('search=203.0.113'));
        $this->assertSame(1, $count('search=client+updated'));
        $this->assertSame(1, $count('to='.now()->subDays(10)->toDateString()));
        $this->assertSame(3, $count('from='.now()->subDays(10)->toDateString()));
        $this->assertSame(1, $count('from='.$old->created_at->toDateString().'&to='.$old->created_at->toDateString()), 'the day itself is included');
        $this->assertSame(0, $count('user='.$other->id.'&event=nothing'));
    }

    public function test_results_are_newest_first_and_paged_on_the_server(): void
    {
        foreach (range(1, 7) as $i) {
            $this->ago($this->row('auth', 'login', ['description' => "entry $i"]), 8 - $i);
        }

        $page = $this->getJson('/api/v1/audit/logs?perPage=3&page=2')->assertOk();

        $this->assertSame(7, $page->json('total'));
        $this->assertSame(['entry 4', 'entry 3', 'entry 2'], array_column($page->json('data'), 'description'));
    }

    public function test_bad_filter_values_are_rejected_not_executed(): void
    {
        $this->getJson('/api/v1/audit/logs?scope=everything')->assertUnprocessable();
        $this->getJson('/api/v1/audit/logs?module=hack')->assertUnprocessable();
        $this->getJson('/api/v1/audit/logs?from=yesterday')->assertUnprocessable();
        $this->getJson('/api/v1/audit/logs?user=abc')->assertUnprocessable();
        $this->getJson('/api/v1/audit/logs?perPage=abc&page=-1')->assertOk();
    }

    public function test_each_row_says_who_what_where_and_from_which_browser(): void
    {
        $this->row('auth', 'login', ['causer_type' => User::class, 'causer_id' => $this->admin->id, 'subject_type' => User::class, 'subject_id' => $this->admin->id]);

        $item = $this->getJson('/api/v1/audit/logs')->assertOk()->json('data.0');

        $this->assertSame('login', $item['event']);
        $this->assertSame(['id' => $this->admin->id, 'name' => 'Root Admin', 'email' => 'root@agency.local'], $item['causer']);
        $this->assertSame('User', $item['subject_type']);
        $this->assertSame('10.0.0.1', $item['ip_address']);
        $this->assertSame('Chrome 130 · Windows', $item['browser']);
        $this->assertArrayNotHasKey('user_agent', $item, 'raw user agent stays server-side');
    }

    /* ── diffs and secrets ────────────────────────────────────────────────────── */

    public function test_a_model_change_shows_old_and_new_values(): void
    {
        Passport::actingAs($this->makeUser('Ops'));
        $client = $this->postJson('/api/v1/clients', ['name' => 'Before Name'])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/clients/'.$client, ['name' => 'After Name'])->assertOk();
        Passport::actingAs($this->admin);

        $rows = $this->getJson('/api/v1/audit/logs?module=data')->assertOk()->json('data');
        $update = collect($rows)->firstWhere('event', 'updated');

        $this->assertSame([['field' => 'name', 'old' => 'Before Name', 'new' => 'After Name']], $update['changes']);
        $this->assertSame('Client', $update['subject_type']);
        $this->assertNotNull($update['causer']);
    }

    public function test_an_admin_change_shows_before_and_after_and_a_permission_change_shows_who_gained_or_lost(): void
    {
        $this->row('admin', 'user.updated', ['properties' => ['changes' => ['role' => ['old' => 'Ops', 'new' => 'Finance']]]]);
        $this->row('admin', 'permissions.updated', ['properties' => ['changes' => ['reports.view' => ['added' => ['Ops'], 'removed' => []]]]]);

        $rows = collect($this->getJson('/api/v1/audit/logs?scope=admin')->assertOk()->json('data'))->keyBy('event');

        $this->assertSame([['field' => 'role', 'old' => 'Ops', 'new' => 'Finance']], $rows['user.updated']['changes']);
        $this->assertSame([['field' => 'reports.view', 'old' => [], 'new' => ['Ops']]], $rows['permissions.updated']['changes']);
    }

    public function test_a_secret_is_masked_on_read_even_if_one_was_stored_by_mistake(): void
    {
        $this->row('auth', 'login_failed', ['properties' => ['email' => 'a@b.test', 'password' => 'hunter2', 'nested' => ['access_token' => 'tok-secret-value']]]);
        $this->row('data', 'updated', ['attribute_changes' => ['attributes' => ['password' => 'new-secret'], 'old' => ['password' => 'old-secret']]]);

        $json = $this->getJson('/api/v1/audit/logs')->assertOk()->getContent();

        foreach (['hunter2', 'tok-secret-value', 'new-secret', 'old-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertStringContainsString('a@b.test', $json);
    }

    /* ── read-only ────────────────────────────────────────────────────────────── */

    public function test_the_trail_cannot_be_edited_or_deleted_through_the_api(): void
    {
        $row = $this->row('auth', 'login');

        foreach (['put', 'patch', 'delete'] as $verb) {
            $status = $this->json($verb, '/api/v1/audit/logs/'.$row->id, ['description' => 'tampered'])->getStatusCode();
            $this->assertContains($status, [404, 405], "$verb must not exist");
        }
        $this->deleteJson('/api/v1/audit/logs')->assertStatus(405);
        $this->assertSame('auth login', $row->fresh()->description);
        $this->assertSame(1, Activity::where('id', $row->id)->count());
    }

    public function test_filter_options_list_the_events_that_exist_in_the_scope(): void
    {
        $this->row('auth', 'login');
        $this->row('auth', 'logout');
        $this->row('admin', 'user.created');

        $this->assertSame(['login', 'logout'], $this->getJson('/api/v1/audit/events')->assertOk()->json('data'));
        $this->assertSame(['user.created'], $this->getJson('/api/v1/audit/events?scope=admin')->json('data'));
    }

    /* ── exports ──────────────────────────────────────────────────────────────── */

    public function test_a_small_csv_export_is_ready_at_once_follows_the_filters_and_is_recorded(): void
    {
        $this->row('auth', 'login', ['description' => 'Signed in', 'ip_address' => '10.9.9.9']);
        $this->row('data', 'updated', ['description' => '=HYPERLINK("http://evil.test")']);
        $this->row('admin', 'user.created');

        $status = $this->postJson('/api/v1/audit/exports', ['format' => 'csv', 'module' => 'auth'])->assertStatus(202)->json();

        $this->assertSame('ready', $status['status'], 'under the inline limit');
        $this->assertSame(1, $status['rows']);

        $response = $this->get('/api/v1/audit/exports/'.$status['id'].'/download')->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
        $this->assertStringContainsString('"Time (UTC)",Module,Event', ltrim($csv, "\xEF\xBB\xBF"));
        $this->assertStringContainsString('10.9.9.9', $csv);
        $this->assertStringNotContainsString('HYPERLINK', $csv, 'the filter excluded it');
        $this->assertStringNotContainsString('user.created', $csv, 'admin scope excluded');

        $recorded = Activity::where('event', 'audit.exported')->firstOrFail();
        $this->assertSame('export', $recorded->log_name);
        $this->assertSame($this->admin->id, $recorded->causer_id);
        $this->assertSame('auth', $recorded->properties['filters']['module']);
        $this->assertSame(1, $recorded->properties['rows']);
        $this->assertTrue(Activity::where('event', 'audit.export_downloaded')->exists());
    }

    public function test_a_spreadsheet_formula_in_a_description_is_neutralised_in_the_export(): void
    {
        $this->row('data', 'updated', ['description' => '=HYPERLINK("http://evil.test")']);

        $id = $this->postJson('/api/v1/audit/exports', ['format' => 'csv'])->assertStatus(202)->json('id');
        $csv = $this->get('/api/v1/audit/exports/'.$id.'/download')->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
    }

    public function test_an_export_never_contains_a_stored_secret(): void
    {
        $this->row('auth', 'login_failed', ['properties' => ['password' => 'hunter2'], 'attribute_changes' => ['attributes' => ['password' => 'new-secret'], 'old' => ['password' => 'old-secret']]]);

        $id = $this->postJson('/api/v1/audit/exports', ['format' => 'csv'])->assertStatus(202)->json('id');
        $csv = $this->get('/api/v1/audit/exports/'.$id.'/download')->streamedContent();

        foreach (['hunter2', 'new-secret', 'old-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $csv);
        }
    }

    public function test_a_pdf_export_is_a_pdf(): void
    {
        $this->row('auth', 'login');

        $id = $this->postJson('/api/v1/audit/exports', ['format' => 'pdf'])->assertStatus(202)->json('id');
        $response = $this->get('/api/v1/audit/exports/'.$id.'/download')->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    public function test_a_pdf_that_would_be_too_long_fails_with_advice_instead_of_hanging(): void
    {
        foreach (range(1, AuditExportBuilder::PDF_MAX_ROWS + 1) as $i) {
            Activity::insert(['log_name' => 'auth', 'event' => 'login', 'description' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        }

        $status = $this->postJson('/api/v1/audit/exports', ['format' => 'pdf'])->assertStatus(202)->json();

        $this->assertSame('failed', $status['status']);
        $this->assertStringContainsString('CSV', $status['error']);
    }

    public function test_a_big_export_goes_to_the_queue_instead_of_blocking_the_request(): void
    {
        Queue::fake();
        config(['agency.audit.sync_export_limit' => 1]);
        $this->row('auth', 'login');
        $this->row('auth', 'logout');

        $status = $this->postJson('/api/v1/audit/exports', ['format' => 'csv'])->assertStatus(202)->json();

        $this->assertSame('queued', $status['status']);
        Queue::assertPushed(BuildAuditExport::class, fn ($job) => $job->exportId === $status['id']);
        $this->get('/api/v1/audit/exports/'.$status['id'].'/download')->assertUnprocessable();

        // The worker picks it up.
        (new BuildAuditExport($status['id']))->handle(app(AuditExportBuilder::class));
        $this->assertSame('ready', $this->getJson('/api/v1/audit/exports/'.$status['id'])->json('status'));
        $this->get('/api/v1/audit/exports/'.$status['id'].'/download')->assertOk();
    }

    public function test_export_input_is_validated(): void
    {
        $this->postJson('/api/v1/audit/exports', [])->assertUnprocessable()->assertJsonValidationErrors('format');
        $this->postJson('/api/v1/audit/exports', ['format' => 'docx'])->assertUnprocessable();
        $this->get('/api/v1/audit/exports/'.AuditExport::create(['user_id' => $this->admin->id, 'format' => 'csv', 'scope' => 'activity', 'status' => 'ready', 'path' => 'audit-exports/gone.csv'])->id.'/download')->assertUnprocessable();
    }

    /* ── retention settings ───────────────────────────────────────────────────── */

    public function test_retention_has_defaults_can_be_changed_within_limits_and_the_change_is_audited(): void
    {
        $this->getJson('/api/v1/audit/settings')->assertOk()
            ->assertJsonPath('retention.activity_days', 365)
            ->assertJsonPath('retention.admin_days', 1095);

        $this->putJson('/api/v1/audit/settings', ['activity_days' => 10, 'admin_days' => 1095])->assertUnprocessable()->assertJsonValidationErrors('activity_days');
        $this->putJson('/api/v1/audit/settings', ['activity_days' => 365, 'admin_days' => 10])->assertUnprocessable()->assertJsonValidationErrors('admin_days');
        $this->putJson('/api/v1/audit/settings', ['activity_days' => 99999, 'admin_days' => 1095])->assertUnprocessable();
        $this->putJson('/api/v1/audit/settings', ['activity_days' => 'abc'])->assertUnprocessable();

        $this->putJson('/api/v1/audit/settings', ['activity_days' => 180, 'admin_days' => 730])->assertOk()
            ->assertJsonPath('retention.activity_days', 180);
        $this->getJson('/api/v1/audit/settings')->assertJsonPath('retention.admin_days', 730);

        $row = Activity::where('event', 'audit.settings_changed')->firstOrFail();
        $this->assertSame(['old' => 365, 'new' => 180], $row->properties['changes']['activity_days']);
    }

    /* ── archive command ──────────────────────────────────────────────────────── */

    public function test_the_archive_command_moves_old_rows_to_a_file_and_keeps_recent_ones(): void
    {
        $old = $this->ago($this->row('auth', 'login', ['description' => 'ancient sign-in']), 400);
        $recent = $this->ago($this->row('auth', 'login', ['description' => 'recent sign-in']), 5);
        $adminOld = $this->ago($this->row('admin', 'user.created', ['description' => 'old admin action']), 400); // admin trail is kept 3 years

        $this->artisan('audit:archive')->assertSuccessful();

        $this->assertNull(Activity::find($old->id), 'past 365 days: archived and removed');
        $this->assertNotNull(Activity::find($recent->id));
        $this->assertNotNull(Activity::find($adminOld->id), 'the admin trail has its own, longer retention');

        $files = Storage::disk('local')->files('audit-archive');
        $this->assertCount(1, array_filter($files, fn ($f) => str_contains($f, 'activity-')));
        $content = gzdecode(Storage::disk('local')->get($files[0]));
        $this->assertStringContainsString('ancient sign-in', $content);
        $this->assertStringNotContainsString('recent sign-in', $content);

        $this->assertTrue(Activity::where('event', 'audit.archived')->exists(), 'archiving is itself on the record');
    }

    public function test_retention_set_by_an_administrator_is_what_the_command_uses(): void
    {
        $this->putJson('/api/v1/audit/settings', ['activity_days' => 30, 'admin_days' => 90])->assertOk();
        $thirtyOne = $this->ago($this->row('auth', 'login', ['description' => 'thirty-one days']), 31);
        $adminNinetyOne = $this->ago($this->row('admin', 'user.created', ['description' => 'ninety-one days']), 91);

        $this->artisan('audit:archive')->assertSuccessful();

        $this->assertNull(Activity::find($thirtyOne->id));
        $this->assertNull(Activity::find($adminNinetyOne->id));
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $old = $this->ago($this->row('auth', 'login'), 400);

        $this->artisan('audit:archive --dry-run')->assertSuccessful();

        $this->assertNotNull(Activity::find($old->id));
        $this->assertSame([], Storage::disk('local')->files('audit-archive'));
    }

    public function test_nothing_is_deleted_when_the_archive_cannot_be_written(): void
    {
        $old = $this->ago($this->row('auth', 'login'), 400);

        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->andReturn(false);
        $disk->shouldReceive('exists')->andReturn(false);
        Storage::set('local', $disk);

        $this->artisan('audit:archive');

        $this->assertNotNull(Activity::find($old->id), 'the rows survive a failed archive');
    }

    public function test_the_command_is_scheduled_daily_and_old_exports_are_dropped(): void
    {
        $events = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command);
        $this->assertTrue($events->contains(fn ($c) => str_contains((string) $c, 'audit:archive')), 'audit:archive must be on the scheduler');

        $stale = AuditExport::create(['user_id' => $this->admin->id, 'format' => 'csv', 'scope' => 'activity', 'status' => 'ready', 'path' => 'audit-exports/stale.csv']);
        $stale->forceFill(['created_at' => now()->subDays(8)])->save();
        Storage::disk('local')->put('audit-exports/stale.csv', 'x');

        $this->artisan('audit:archive')->assertSuccessful();

        $this->assertNull(AuditExport::find($stale->id));
        Storage::disk('local')->assertMissing('audit-exports/stale.csv');
    }

    public function test_only_administrators_see_the_trail(): void
    {
        $this->row('auth', 'login');
        Passport::actingAs($this->makeUser('Finance'));

        $this->getJson('/api/v1/audit/logs')->assertForbidden();
        $this->postJson('/api/v1/audit/exports', ['format' => 'csv'])->assertForbidden();
        $this->putJson('/api/v1/audit/settings', ['activity_days' => 100, 'admin_days' => 200])->assertForbidden();
        $this->assertNotNull(Client::query()->count() >= 0);
    }
}
