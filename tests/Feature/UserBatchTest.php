<?php

namespace Tests\Feature;

use App\Models\AuthSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\SignsInThroughPassport;
use Tests\TestCase;

/** Batch actions on the users table: activate, deactivate, change role, reset password. */
class UserBatchTest extends TestCase
{
    use RefreshDatabase, SignsInThroughPassport;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('Admin', ['name' => 'Root Admin', 'email' => 'root@agency.local']);
        Passport::actingAs($this->admin);
    }

    /** @param  list<int>  $ids */
    private function batch(string $action, array $ids, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/users/batch', array_merge(['action' => $action, 'ids' => $ids], $extra));
    }

    public function test_deactivating_many_users_reports_each_one_and_ends_their_sessions(): void
    {
        $this->preparePassportClient();
        $a = $this->makeUser('Ops', ['email' => 'a@agency.local']);
        $b = $this->makeUser('Finance', ['email' => 'b@agency.local']);
        $aTokens = $this->tokensFor($a);
        $already = $this->makeUser('PR', ['email' => 'off@agency.local', 'is_active' => false]);

        $result = $this->batch('deactivate', [$a->id, $b->id, $already->id])->assertOk()->json();

        $this->assertSame(['requested' => 3, 'ok' => 2, 'skipped' => 1, 'failed' => 0], $result['summary']);
        $byEmail = collect($result['results'])->keyBy('email');
        $this->assertSame('ok', $byEmail['a@agency.local']['status']);
        $this->assertSame('skipped', $byEmail['off@agency.local']['status']);
        $this->assertSame('already_inactive', $byEmail['off@agency.local']['reason']);
        $this->assertFalse($a->fresh()->is_active);
        $this->assertFalse($b->fresh()->is_active);
        $this->asToken($aTokens['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertSame('deactivated', AuthSession::where('user_id', $a->id)->firstOrFail()->revoked_reason);
    }

    public function test_activating_is_the_mirror_image(): void
    {
        $off = $this->makeUser('Ops', ['is_active' => false]);
        $on = $this->makeUser('Ops');

        $result = $this->batch('activate', [$off->id, $on->id])->assertOk()->json();

        $this->assertSame(['requested' => 2, 'ok' => 1, 'skipped' => 1, 'failed' => 0], $result['summary']);
        $this->assertTrue($off->fresh()->is_active);
        $this->assertSame('already_active', collect($result['results'])->firstWhere('status', 'skipped')['reason']);
    }

    public function test_changing_the_role_of_several_users_at_once(): void
    {
        $a = $this->makeUser('Ops');
        $b = $this->makeUser('Ops');
        $same = $this->makeUser('Finance');

        $result = $this->batch('set_role', [$a->id, $b->id, $same->id], ['role' => 'Finance'])->assertOk()->json();

        $this->assertSame(['requested' => 3, 'ok' => 2, 'skipped' => 1, 'failed' => 0], $result['summary']);
        $this->assertSame('Finance', $a->fresh()->role);
        $this->assertSame('unchanged', collect($result['results'])->firstWhere('id', $same->id)['reason']);
        $event = Activity::where('event', 'user.role_changed')->where('subject_id', $a->id)->firstOrFail();
        $this->assertSame(['old' => 'Ops', 'new' => 'Finance'], $event->properties['changes']['role']);
    }

    public function test_resetting_passwords_issues_temporary_ones_that_must_be_changed_and_never_hits_the_log(): void
    {
        $this->preparePassportClient();
        $a = $this->makeUser('Ops', ['email' => 'a@agency.local']);
        $b = $this->makeUser('Finance', ['email' => 'b@agency.local']);
        $aTokens = $this->tokensFor($a);

        $result = $this->batch('reset_password', [$a->id, $b->id])->assertOk()->json();

        $this->assertSame(2, $result['summary']['ok']);
        foreach ($result['results'] as $row) {
            $user = User::findOrFail($row['id']);
            $this->assertTrue(Hash::check($row['temporaryPassword'], $user->password));
            $this->assertTrue($user->must_change_password);
            foreach (Activity::all() as $activity) {
                $this->assertStringNotContainsString($row['temporaryPassword'], json_encode($activity->getAttributes()));
            }
        }
        $this->assertFalse(Hash::check(self::TEST_PASSWORD, $a->fresh()->password), 'the old password no longer works');
        $this->asToken($aTokens['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertSame('password_reset', AuthSession::where('user_id', $a->id)->firstOrFail()->revoked_reason);
        $this->assertSame(2, Activity::where('event', 'user.password_reset')->count());
    }

    public function test_an_administrator_is_protected_from_their_own_batch(): void
    {
        $other = $this->makeUser('Ops');

        foreach ([['deactivate', []], ['set_role', ['role' => 'Ops']], ['reset_password', []]] as [$action, $extra]) {
            $result = $this->batch($action, [$this->admin->id, $other->id], $extra)->assertOk()->json();

            $self = collect($result['results'])->firstWhere('id', $this->admin->id);
            $this->assertSame('skipped', $self['status'], "$action must skip the acting administrator");
            $this->assertSame('self', $self['reason']);
        }

        $this->assertSame('Admin', $this->admin->fresh()->role);
        $this->assertTrue($this->admin->fresh()->is_active);
    }

    public function test_a_preview_changes_nothing_but_reports_exactly_what_would_happen(): void
    {
        $a = $this->makeUser('Ops');
        $off = $this->makeUser('Ops', ['is_active' => false]);

        $result = $this->batch('deactivate', [$a->id, $off->id, $this->admin->id], ['dry_run' => true])->assertOk()->json();

        $this->assertSame(['requested' => 3, 'ok' => 1, 'skipped' => 2, 'failed' => 0], $result['summary']);
        $this->assertTrue($a->fresh()->is_active, 'nothing was written');
        $this->assertSame(0, Activity::where('event', 'users.batch')->count(), 'and nothing audited');

        $reset = $this->batch('reset_password', [$a->id], ['dry_run' => true])->assertOk()->json();
        $this->assertArrayNotHasKey('temporaryPassword', $reset['results'][0]);
        $this->assertFalse($a->fresh()->must_change_password);
    }

    public function test_the_whole_filtered_list_can_be_selected_at_once(): void
    {
        $this->makeUser('Ops', ['email' => 'o1@agency.local']);
        $this->makeUser('Ops', ['email' => 'o2@agency.local']);
        $this->makeUser('Ops', ['email' => 'o3@agency.local']);
        $fin = $this->makeUser('Finance');

        $result = $this->postJson('/api/v1/users/batch', [
            'action' => 'deactivate',
            'selection' => ['all' => true, 'filters' => ['role' => 'Ops', 'status' => 'active']],
        ])->assertOk()->json();

        $this->assertSame(3, $result['summary']['ok']);
        $this->assertSame(0, User::where('role', 'Ops')->where('is_active', true)->count());
        $this->assertTrue($fin->fresh()->is_active, 'outside the filter: untouched');
    }

    public function test_every_batch_is_audited_with_a_summary_and_a_row_per_user(): void
    {
        $a = $this->makeUser('Ops');
        $b = $this->makeUser('Ops');

        $this->batch('deactivate', [$a->id, $b->id])->assertOk();

        $summary = Activity::where('event', 'users.batch')->firstOrFail();
        $this->assertSame('admin', $summary->log_name);
        $this->assertSame($this->admin->id, $summary->causer_id);
        $this->assertSame('deactivate', $summary->properties['action']);
        $this->assertSame(2, $summary->properties['ok']);
        $this->assertSame(2, Activity::where('event', 'user.deactivated')->count());
    }

    public function test_bad_requests_are_refused_before_anything_changes(): void
    {
        $a = $this->makeUser('Ops');

        $this->postJson('/api/v1/users/batch', ['action' => 'delete', 'ids' => [$a->id]])->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->postJson('/api/v1/users/batch', ['action' => 'deactivate'])->assertUnprocessable();
        $this->postJson('/api/v1/users/batch', ['action' => 'deactivate', 'ids' => []])->assertUnprocessable();
        $this->postJson('/api/v1/users/batch', ['action' => 'set_role', 'ids' => [$a->id]])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->postJson('/api/v1/users/batch', ['action' => 'set_role', 'ids' => [$a->id], 'role' => 'Wizard'])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->postJson('/api/v1/users/batch', ['action' => 'deactivate', 'ids' => range(1, 501)])->assertUnprocessable();
        $this->postJson('/api/v1/users/batch', ['action' => 'deactivate', 'ids' => ['x; drop table users']])->assertUnprocessable();

        $this->assertTrue($a->fresh()->is_active);
    }

    public function test_unknown_ids_are_reported_not_silently_dropped(): void
    {
        $a = $this->makeUser('Ops');

        $result = $this->batch('deactivate', [$a->id, 999999])->assertOk()->json();

        $this->assertSame(['requested' => 2, 'ok' => 1, 'skipped' => 0, 'failed' => 1], $result['summary']);
        $this->assertSame('not_found', collect($result['results'])->firstWhere('id', 999999)['reason']);
    }

    public function test_only_administrators_run_batches(): void
    {
        $victim = $this->makeUser('Ops');
        Passport::actingAs($this->makeUser('Finance'));

        $this->batch('deactivate', [$victim->id])->assertForbidden();

        $this->assertTrue($victim->fresh()->is_active);
    }
}
