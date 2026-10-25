<?php

namespace Tests\Feature;

use App\Models\AuthSession;
use App\Models\User;
use App\Services\UserAdmin;
use App\Support\TemporaryPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\SignsInThroughPassport;
use Tests\TestCase;

/** Administrator-side account management: list filters, create/update with audit, and the guard rails. */
class UserAdminTest extends TestCase
{
    use RefreshDatabase, SignsInThroughPassport;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('Admin', ['name' => 'Root Admin', 'email' => 'root@agency.local']);
        Passport::actingAs($this->admin);
    }

    /* ── temporary passwords ──────────────────────────────────────────────────── */

    public function test_a_temporary_password_always_satisfies_the_password_policy(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $password = TemporaryPassword::make();

            $this->assertGreaterThanOrEqual(14, strlen($password));
            $this->assertTrue(
                validator(['p' => $password], ['p' => Password::defaults()])->passes(),
                "generated password '$password' fails the policy"
            );
        }
        $this->assertNotSame(TemporaryPassword::make(), TemporaryPassword::make());
    }

    /* ── list ─────────────────────────────────────────────────────────────────── */

    public function test_the_list_filters_by_search_role_and_status_and_pages(): void
    {
        $this->makeUser('Ops', ['name' => 'Alice Ops', 'email' => 'alice@agency.local']);
        $this->makeUser('Ops', ['name' => 'Bob Ops', 'email' => 'bob@agency.local', 'is_active' => false]);
        $this->makeUser('Finance', ['name' => 'Carol Fin', 'email' => 'carol@agency.local']);

        $names = fn (string $query) => array_column($this->getJson('/api/v1/users?'.$query)->assertOk()->json('data'), 'name');

        $this->assertEqualsCanonicalizing(['Alice Ops', 'Bob Ops'], $names('role=Ops'));
        $this->assertSame(['Carol Fin'], $names('role=Finance'));
        $this->assertSame(['Bob Ops'], $names('status=inactive'));
        $this->assertEqualsCanonicalizing(['Root Admin', 'Alice Ops', 'Carol Fin'], $names('status=active'));
        $this->assertSame(['Carol Fin'], $names('search=CAROL'));
        $this->assertSame(['Alice Ops'], $names('search=alice@'));
        $this->assertSame([], $names('search=nobody-here'));

        $paged = $this->getJson('/api/v1/users?perPage=2&page=2&sort=name&dir=asc')->assertOk();
        $this->assertSame(4, $paged->json('total'));
        $this->assertSame(['Carol Fin', 'Root Admin'], array_column($paged->json('data'), 'name'));
    }

    public function test_sorting_is_whitelisted_and_never_a_500(): void
    {
        $this->makeUser('Ops', ['name' => 'Zed Ops', 'email' => 'zed@agency.local']);

        $desc = array_column($this->getJson('/api/v1/users?sort=name&dir=desc')->assertOk()->json('data'), 'name');
        $this->assertSame('Zed Ops', $desc[0]);

        // A column that is not on the list (password!) or an injection attempt falls back to the default order.
        $this->getJson('/api/v1/users?sort=password&dir=asc')->assertOk();
        $this->getJson('/api/v1/users?sort=name;drop table users&dir=sideways')->assertOk();
        $this->getJson('/api/v1/users?perPage=abc&page=-4')->assertOk();
        $this->assertSame(1, User::where('email', 'zed@agency.local')->count());
    }

    public function test_the_list_never_exposes_secrets(): void
    {
        $row = $this->getJson('/api/v1/users')->assertOk()->json('data.0');

        $this->assertArrayNotHasKey('password', $row);
        $this->assertArrayNotHasKey('remember_token', $row);
        $this->assertArrayHasKey('must_change_password', $row);
    }

    public function test_the_list_filters_validate_their_values(): void
    {
        $this->getJson('/api/v1/users?role=Wizard')->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->getJson('/api/v1/users?status=maybe')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    /* ── create / update ──────────────────────────────────────────────────────── */

    public function test_creating_a_user_forces_a_password_change_and_is_audited_without_the_password(): void
    {
        $response = $this->postJson('/api/v1/users', ['name' => 'New Person', 'email' => 'new@agency.local', 'role' => 'PR'])->assertCreated();

        $created = User::where('email', 'new@agency.local')->firstOrFail();
        $this->assertTrue($created->must_change_password);
        $this->assertTrue(Hash::check($response->json('generatedPassword'), $created->password));

        $row = Activity::where('event', 'user.created')->firstOrFail();
        $this->assertSame('admin', $row->log_name);
        $this->assertSame($this->admin->id, $row->causer_id);
        $this->assertSame('PR', $row->properties['role']);
        $this->assertStringNotContainsString($response->json('generatedPassword'), json_encode($row->getAttributes()));
    }

    public function test_an_admin_chosen_password_must_meet_the_policy_and_is_still_temporary(): void
    {
        $this->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@agency.local', 'role' => 'Ops', 'password' => 'weak'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@agency.local', 'role' => 'Ops', 'password' => 'GoodEnough123'])->assertCreated()
            ->assertJsonPath('generatedPassword', null);

        $this->assertTrue(User::where('email', 'x@agency.local')->firstOrFail()->must_change_password);
    }

    public function test_a_duplicate_email_is_a_field_error_regardless_of_case(): void
    {
        $this->makeUser('Ops', ['email' => 'taken@agency.local']);

        $this->postJson('/api/v1/users', ['name' => 'Dup', 'email' => 'TAKEN@agency.local', 'role' => 'Ops'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_updating_a_user_records_what_changed_and_a_role_change_has_its_own_event(): void
    {
        $user = $this->makeUser('Ops', ['name' => 'Before', 'email' => 'u@agency.local']);

        $this->putJson('/api/v1/users/'.$user->id, ['name' => 'After', 'email' => 'u@agency.local', 'role' => 'Finance'])->assertOk();

        $updated = Activity::where('event', 'user.updated')->firstOrFail();
        $this->assertSame(['old' => 'Before', 'new' => 'After'], $updated->properties['changes']['name']);
        $role = Activity::where('event', 'user.role_changed')->firstOrFail();
        $this->assertSame(['old' => 'Ops', 'new' => 'Finance'], $role->properties['changes']['role']);
    }

    public function test_setting_a_password_by_hand_ends_that_users_sessions_and_makes_it_temporary(): void
    {
        $this->preparePassportClient();
        $user = $this->makeUser('Ops');
        $tokens = $this->tokensFor($user);

        $this->putJson('/api/v1/users/'.$user->id, ['name' => $user->name, 'email' => $user->email, 'role' => 'Ops', 'password' => 'HandSetPassw0rd'])->assertOk();

        $this->assertTrue($user->fresh()->must_change_password);
        $this->assertTrue(Hash::check('HandSetPassw0rd', $user->fresh()->password));
        $this->assertSame('admin', AuthSession::where('user_id', $user->id)->firstOrFail()->revoked_reason);
        $this->asToken($tokens['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        foreach (Activity::all() as $row) {
            $this->assertStringNotContainsString('HandSetPassw0rd', json_encode($row->getAttributes()));
        }
    }

    public function test_an_administrator_cannot_demote_or_deactivate_themselves(): void
    {
        $this->putJson('/api/v1/users/'.$this->admin->id, ['name' => 'x', 'email' => 'root@agency.local', 'role' => 'Ops'])->assertUnprocessable();
        $this->putJson('/api/v1/users/'.$this->admin->id, ['name' => 'x', 'email' => 'root@agency.local', 'role' => 'Admin', 'isActive' => false])->assertUnprocessable();

        $this->assertSame('Admin', $this->admin->fresh()->role);
        $this->assertTrue($this->admin->fresh()->is_active);
    }

    public function test_the_service_refuses_any_change_that_would_leave_no_active_administrator(): void
    {
        $guard = app(UserAdmin::class);

        // One active administrator: demoting or deactivating them leaves none.
        $this->assertTrue($guard->leavesNoActiveAdmin($this->admin, ['role' => 'Ops']));
        $this->assertTrue($guard->leavesNoActiveAdmin($this->admin, ['is_active' => false]));
        $this->assertFalse($guard->leavesNoActiveAdmin($this->admin, ['role' => 'Admin', 'is_active' => true]), 'a change that keeps them an active administrator is fine');

        // Changing someone who is not an active administrator never matters.
        $this->assertFalse($guard->leavesNoActiveAdmin($this->makeUser('Ops'), ['is_active' => false]));

        // An inactive administrator is no spare; an active one is.
        $this->makeUser('Admin', ['is_active' => false]);
        $this->assertTrue($guard->leavesNoActiveAdmin($this->admin, ['role' => 'Ops']));
        $this->makeUser('Admin');
        $this->assertFalse($guard->leavesNoActiveAdmin($this->admin, ['role' => 'Ops']));
    }
}
