<?php

namespace Tests\Feature;

use App\Models\AuthSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\SignsInThroughPassport;
use Tests\TestCase;

/**
 * Where am I signed in: one row per login, listed with address / browser / place, killable one by one or all at
 * once, and a killed session must be refused on its very next request. Real Passport tokens throughout.
 */
class AuthSessionTest extends TestCase
{
    use RefreshDatabase, SignsInThroughPassport;

    private const CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

    private const SAFARI_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Mobile/15E148 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparePassportClient();
    }

    public function test_signing_in_records_a_session_with_address_browser_and_place(): void
    {
        $user = $this->makeUser();

        $this->signIn($user, ['User-Agent' => self::CHROME_WINDOWS], ['REMOTE_ADDR' => '10.20.30.40'])->assertOk();

        $session = AuthSession::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('10.20.30.40', $session->ip_address);
        $this->assertSame('Chrome 130', $session->browser);
        $this->assertSame('Windows', $session->platform);
        $this->assertSame('internal', $session->location);
        $this->assertNotNull($session->access_token_id);
        $this->assertNull($session->revoked_at);
        $this->assertNotNull($session->last_active_at);
    }

    public function test_a_public_address_without_a_geoip_database_has_no_place(): void
    {
        $user = $this->makeUser();

        $this->signIn($user, [], ['REMOTE_ADDR' => '8.8.8.8'])->assertOk();

        $this->assertNull(AuthSession::where('user_id', $user->id)->firstOrFail()->location);
    }

    public function test_the_list_shows_my_sessions_current_first_and_flags_this_one(): void
    {
        $user = $this->makeUser();
        $laptop = $this->tokensFor($user, ['User-Agent' => self::CHROME_WINDOWS]);
        $this->tokensFor($user, ['User-Agent' => self::SAFARI_IPHONE]);
        $this->tokensFor($this->makeUser('Finance')); // someone else's: never listed

        $rows = $this->asToken($laptop['accessToken'])->getJson('/api/v1/auth/sessions')->assertOk()->json('data');

        $this->assertCount(2, $rows);
        $this->assertTrue($rows[0]['current']);
        $this->assertSame('Chrome 130', $rows[0]['browser']);
        $this->assertFalse($rows[1]['current']);
        $this->assertSame('Safari 17', $rows[1]['browser']);
        $this->assertSame('iOS', $rows[1]['platform']);
        $this->assertArrayNotHasKey('access_token_id', $rows[0]);
        $this->assertArrayNotHasKey('accessTokenId', $rows[0]);
    }

    public function test_killing_a_session_makes_its_next_request_fail_and_its_refresh_token_useless(): void
    {
        $user = $this->makeUser();
        $mine = $this->tokensFor($user);
        $phone = $this->tokensFor($user, ['User-Agent' => self::SAFARI_IPHONE]);

        // The phone works...
        $this->asToken($phone['accessToken'])->getJson('/api/v1/auth/me')->assertOk();

        // ...until the laptop kills it.
        $phoneSession = AuthSession::where('user_id', $user->id)->where('browser', 'Safari 17')->firstOrFail();
        $this->asToken($mine['accessToken'])->deleteJson('/api/v1/auth/sessions/'.$phoneSession->id)->assertNoContent();

        $this->asToken($phone['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/refresh', ['refreshToken' => $phone['refreshToken']])->assertUnauthorized();
        $this->assertNotNull($phoneSession->fresh()->revoked_at);
        $this->assertSame('user', $phoneSession->fresh()->revoked_reason);

        // The laptop is untouched.
        $this->asToken($mine['accessToken'])->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_i_cannot_kill_or_even_see_someone_elses_session(): void
    {
        $mine = $this->tokensFor($this->makeUser());
        $other = $this->makeUser('Finance');
        $this->tokensFor($other);
        $theirs = AuthSession::where('user_id', $other->id)->firstOrFail();

        $this->asToken($mine['accessToken'])->deleteJson('/api/v1/auth/sessions/'.$theirs->id)->assertNotFound();
        $this->assertNull($theirs->fresh()->revoked_at);
    }

    public function test_sign_out_everywhere_else_keeps_only_this_session(): void
    {
        $user = $this->makeUser();
        $keep = $this->tokensFor($user);
        $a = $this->tokensFor($user);
        $b = $this->tokensFor($user);

        $this->asToken($keep['accessToken'])->postJson('/api/v1/auth/sessions/revoke-others')->assertOk()->assertJsonPath('revoked', 2);

        $this->asToken($keep['accessToken'])->getJson('/api/v1/auth/me')->assertOk();
        $this->asToken($a['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->asToken($b['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertSame(1, AuthSession::where('user_id', $user->id)->whereNull('revoked_at')->count());
    }

    public function test_logging_out_revokes_the_session(): void
    {
        $user = $this->makeUser();
        $tokens = $this->tokensFor($user);

        $this->asToken($tokens['accessToken'])->postJson('/api/v1/auth/logout')->assertNoContent();

        $session = AuthSession::where('user_id', $user->id)->firstOrFail();
        $this->assertNotNull($session->revoked_at);
        $this->assertSame('logout', $session->revoked_reason);
        $this->asToken($tokens['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_refreshing_keeps_one_session_and_moves_it_to_the_new_token(): void
    {
        $user = $this->makeUser();
        $tokens = $this->tokensFor($user);
        $before = AuthSession::where('user_id', $user->id)->firstOrFail();

        $refreshed = $this->postJson('/api/v1/auth/refresh', ['refreshToken' => $tokens['refreshToken']])->assertOk()->json();

        $this->assertSame(1, AuthSession::where('user_id', $user->id)->count(), 'a refresh is not a new sign-in');
        $after = $before->fresh();
        $this->assertNotSame($before->access_token_id, $after->access_token_id);
        $this->assertNull($after->revoked_at);
        $this->asToken($refreshed['accessToken'])->getJson('/api/v1/auth/sessions')->assertOk()
            ->assertJsonPath('data.0.current', true);
    }

    public function test_activity_is_stamped_at_most_once_a_minute(): void
    {
        Carbon::setTestNow('2026-10-26 09:00:00');
        $user = $this->makeUser();
        $tokens = $this->tokensFor($user);
        $session = AuthSession::where('user_id', $user->id)->firstOrFail();

        Carbon::setTestNow('2026-10-26 09:00:30');
        $this->asToken($tokens['accessToken'])->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame('2026-10-26 09:00:00', $session->fresh()->last_active_at->toDateTimeString(), 'inside the minute: no write');

        Carbon::setTestNow('2026-10-26 09:05:00');
        $this->asToken($tokens['accessToken'])->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame('2026-10-26 09:05:00', $session->fresh()->last_active_at->toDateTimeString());

        Carbon::setTestNow();
    }

    public function test_changing_my_password_ends_my_other_sessions_but_not_this_one(): void
    {
        $user = $this->makeUser();
        $here = $this->tokensFor($user);
        $elsewhere = $this->tokensFor($user);

        $this->asToken($here['accessToken'])->postJson('/api/v1/auth/change-password', [
            'currentPassword' => self::TEST_PASSWORD,
            'newPassword' => 'An0therStr0ngOne!',
        ])->assertNoContent();

        $this->asToken($here['accessToken'])->getJson('/api/v1/auth/me')->assertOk();
        $this->asToken($elsewhere['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertSame('password_changed', AuthSession::where('user_id', $user->id)->whereNotNull('revoked_at')->firstOrFail()->revoked_reason);
    }

    public function test_deactivating_a_user_ends_all_their_sessions(): void
    {
        $admin = $this->makeUser('Admin');
        $target = $this->makeUser('Ops');
        $targetTokens = $this->tokensFor($target);
        $adminTokens = $this->tokensFor($admin);

        $this->asToken($adminTokens['accessToken'])->putJson('/api/v1/users/'.$target->id, [
            'name' => $target->name, 'email' => $target->email, 'role' => 'Ops', 'isActive' => false,
        ])->assertOk();

        $this->asToken($targetTokens['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertSame('deactivated', AuthSession::where('user_id', $target->id)->firstOrFail()->revoked_reason);
    }

    public function test_an_admin_can_list_and_kill_another_users_sessions_and_it_is_audited(): void
    {
        $admin = $this->makeUser('Admin');
        $target = $this->makeUser('Finance');
        $targetTokens = $this->tokensFor($target);
        $a = $this->tokensFor($target);
        $adminTokens = $this->tokensFor($admin);

        $rows = $this->asToken($adminTokens['accessToken'])->getJson('/api/v1/users/'.$target->id.'/sessions')->assertOk()->json('data');
        $this->assertCount(2, $rows);
        $this->assertFalse($rows[0]['current'], 'an administrator is not looking at their own session here');

        $this->asToken($adminTokens['accessToken'])->deleteJson('/api/v1/users/'.$target->id.'/sessions/'.$rows[0]['id'])->assertNoContent();
        $this->asToken($adminTokens['accessToken'])->deleteJson('/api/v1/users/'.$target->id.'/sessions')->assertOk();

        $this->asToken($targetTokens['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->asToken($a['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertSame(0, AuthSession::where('user_id', $target->id)->whereNull('revoked_at')->count());
        $this->assertSame('admin', AuthSession::where('user_id', $target->id)->firstOrFail()->revoked_reason);

        $events = Activity::where('log_name', 'admin')->where('causer_id', $admin->id)->pluck('event')->all();
        $this->assertContains('session.revoked', $events);
        $this->assertContains('sessions.revoked_all', $events);
    }

    public function test_only_an_administrator_may_touch_other_users_sessions(): void
    {
        $ops = $this->makeUser('Ops');
        $target = $this->makeUser('Finance');
        $this->tokensFor($target);
        $opsTokens = $this->tokensFor($ops);

        $this->asToken($opsTokens['accessToken'])->getJson('/api/v1/users/'.$target->id.'/sessions')->assertForbidden();
        $this->asToken($opsTokens['accessToken'])->deleteJson('/api/v1/users/'.$target->id.'/sessions')->assertForbidden();
        $this->assertSame(1, AuthSession::where('user_id', $target->id)->whereNull('revoked_at')->count());
    }

    public function test_sign_ins_and_failures_are_audited_without_the_password(): void
    {
        $user = $this->makeUser();

        $this->signIn($user)->assertOk();
        $this->signIn($user, [], [], 'wrong-password-123')->assertUnauthorized();
        $this->signIn('nobody@agency.local')->assertUnauthorized();

        $login = Activity::where('log_name', 'auth')->where('event', 'login')->firstOrFail();
        $this->assertSame($user->id, $login->causer_id);

        $failures = Activity::where('log_name', 'auth')->where('event', 'login_failed')->get();
        $this->assertCount(2, $failures);
        $this->assertEqualsCanonicalizing(['bad_password', 'unknown_user'], $failures->map(fn ($a) => $a->properties['reason'])->all());
        foreach (Activity::where('log_name', 'auth')->get() as $row) {
            $this->assertStringNotContainsString('wrong-password-123', json_encode($row->getAttributes()));
            $this->assertStringNotContainsString(self::TEST_PASSWORD, json_encode($row->getAttributes()));
        }
    }

    public function test_a_deactivated_account_cannot_sign_in_and_that_is_audited(): void
    {
        $user = $this->makeUser('Ops', ['is_active' => false]);

        $this->signIn($user)->assertUnauthorized();

        $this->assertSame('inactive', Activity::where('event', 'login_failed')->firstOrFail()->properties['reason']);
        $this->assertSame(0, AuthSession::count());
    }

    public function test_the_user_model_is_not_leaked_with_a_session_payload_secret(): void
    {
        $user = $this->makeUser();
        $tokens = $this->tokensFor($user);

        $json = $this->asToken($tokens['accessToken'])->getJson('/api/v1/auth/sessions')->assertOk()->getContent();

        $this->assertStringNotContainsString($tokens['accessToken'], $json);
        $this->assertStringNotContainsString('user_agent"', str_replace(' ', '', $json), 'raw user agent stays server-side; the parsed browser is enough');
    }
}
