<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\SignsInThroughPassport;
use Tests\TestCase;

/**
 * Self-service: what a signed-in user may change about themselves, and the guarantee that this never reaches
 * anyone else's account or their own privileges.
 */
class ProfileTest extends TestCase
{
    use RefreshDatabase, SignsInThroughPassport;

    private function actingAsRole(string $role = 'Ops', array $attributes = []): User
    {
        $user = $this->makeUser($role, $attributes);
        Passport::actingAs($user);

        return $user;
    }

    public function test_me_describes_the_account_and_what_it_may_do(): void
    {
        $user = $this->actingAsRole('Finance', ['phone' => '+62 778 123456', 'locale' => 'id']);

        $me = $this->getJson('/api/v1/auth/me')->assertOk()->json();

        $this->assertSame('Finance', $me['role']);
        $this->assertSame('+62 778 123456', $me['phone']);
        $this->assertSame('id', $me['locale']);
        $this->assertFalse($me['mustChangePassword']);
        $this->assertContains('invoices.manage', $me['permissions']);
        $this->assertNotContains('clients.manage', $me['permissions']);
        $this->assertNotContains('users.manage', $me['permissions']);
        $this->assertSame((string) $user->id, $me['userId']);
    }

    public function test_a_user_can_change_their_own_name_phone_and_language(): void
    {
        $user = $this->actingAsRole();

        $this->putJson('/api/v1/auth/profile', ['name' => '  Siti Rahma  ', 'phone' => '0778-555-0100', 'locale' => 'en'])
            ->assertOk()
            ->assertJsonPath('name', 'Siti Rahma')
            ->assertJsonPath('phone', '0778-555-0100')
            ->assertJsonPath('locale', 'en');

        $this->assertSame('Siti Rahma', $user->fresh()->name);

        $row = Activity::where('log_name', 'auth')->where('event', 'profile_updated')->firstOrFail();
        $this->assertSame($user->id, $row->causer_id);
        $this->assertSame('Siti Rahma', $row->properties['changes']['name']['new']);
    }

    public function test_clearing_the_optional_fields_stores_nulls(): void
    {
        $user = $this->actingAsRole('Ops', ['phone' => '12345', 'locale' => 'id']);

        $this->putJson('/api/v1/auth/profile', ['name' => $user->name, 'phone' => '', 'locale' => null])->assertOk();

        $this->assertNull($user->fresh()->phone);
        $this->assertNull($user->fresh()->locale);
    }

    public function test_the_profile_endpoint_cannot_change_role_email_status_or_another_account(): void
    {
        $user = $this->actingAsRole('Ops');
        $victim = $this->makeUser('Finance', ['name' => 'Original Name']);
        $originalEmail = $user->email;

        $this->putJson('/api/v1/auth/profile', [
            'name' => 'Mallory',
            // Everything below must be ignored, not merely "validated away".
            'role' => 'Admin',
            'email' => 'attacker@evil.test',
            'is_active' => false,
            'isActive' => false,
            'id' => $victim->id,
            'userId' => $victim->id,
            'user_id' => $victim->id,
            'must_change_password' => true,
            'password' => 'Overwritten123!',
        ])->assertOk();

        $fresh = $user->fresh();
        $this->assertSame('Mallory', $fresh->name);
        $this->assertSame('Ops', $fresh->role);
        $this->assertSame($originalEmail, $fresh->email);
        $this->assertTrue($fresh->is_active);
        $this->assertFalse($fresh->must_change_password);
        $this->assertTrue(\Hash::check(self::TEST_PASSWORD, $fresh->password), 'password untouched');
        $this->assertSame('Original Name', $victim->fresh()->name, 'another user is not reachable through this endpoint');
    }

    public function test_a_non_admin_cannot_edit_another_user_through_the_admin_endpoint(): void
    {
        $this->actingAsRole('Ops');
        $victim = $this->makeUser('Finance', ['name' => 'Original Name']);

        $this->putJson('/api/v1/users/'.$victim->id, ['name' => 'Hacked', 'email' => $victim->email, 'role' => 'Admin'])->assertForbidden();

        $this->assertSame('Original Name', $victim->fresh()->name);
        $this->assertSame('Finance', $victim->fresh()->role);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badProfiles(): array
    {
        return [
            'name missing' => [['phone' => '12345'], 'name'],
            'name blank' => [['name' => ''], 'name'],
            'name too long' => [['name' => str_repeat('x', 256)], 'name'],
            'phone with letters' => [['name' => 'A', 'phone' => 'call me'], 'phone'],
            'phone too short' => [['name' => 'A', 'phone' => '12'], 'phone'],
            'unknown language' => [['name' => 'A', 'locale' => 'fr'], 'locale'],
        ];
    }

    #[DataProvider('badProfiles')]
    public function test_invalid_profile_input_is_rejected_per_field(array $payload, string $field): void
    {
        $this->actingAsRole();

        $this->putJson('/api/v1/auth/profile', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    /* ── password ─────────────────────────────────────────────────────────────── */

    public function test_a_wrong_current_password_is_a_field_error_not_a_generic_failure(): void
    {
        $this->actingAsRole();

        $this->postJson('/api/v1/auth/change-password', ['currentPassword' => 'not-my-password', 'newPassword' => 'An0therStr0ngOne!'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('currentPassword');
    }

    /** @return array<string, array{0: string}> */
    public static function weakPasswords(): array
    {
        return [
            'too short' => ['Ab1defg'],
            'no uppercase' => ['alllowercase123'],
            'no lowercase' => ['ALLUPPERCASE123'],
            'no digit' => ['NoDigitsInHereAtAll'],
        ];
    }

    #[DataProvider('weakPasswords')]
    public function test_a_weak_new_password_is_refused(string $weak): void
    {
        $user = $this->actingAsRole();

        $this->postJson('/api/v1/auth/change-password', ['currentPassword' => self::TEST_PASSWORD, 'newPassword' => $weak])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('newPassword');

        $this->assertTrue(\Hash::check(self::TEST_PASSWORD, $user->fresh()->password));
    }

    public function test_the_new_password_must_differ_from_the_current_one(): void
    {
        $this->actingAsRole();

        $this->postJson('/api/v1/auth/change-password', ['currentPassword' => self::TEST_PASSWORD, 'newPassword' => self::TEST_PASSWORD])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('newPassword');
    }

    public function test_repeated_wrong_current_passwords_are_throttled(): void
    {
        $this->actingAsRole();

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/auth/change-password', ['currentPassword' => 'wrong-'.$attempt, 'newPassword' => 'An0therStr0ngOne!'])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/change-password', ['currentPassword' => 'wrong-6', 'newPassword' => 'An0therStr0ngOne!'])->assertStatus(429);
    }

    public function test_changing_the_password_records_when_and_never_what(): void
    {
        $user = $this->makeUser();
        $this->preparePassportClient();
        $tokens = $this->tokensFor($user);

        $this->asToken($tokens['accessToken'])->postJson('/api/v1/auth/change-password', ['currentPassword' => self::TEST_PASSWORD, 'newPassword' => 'FreshSecret99Pw'])->assertNoContent();

        $fresh = $user->fresh();
        $this->assertTrue(\Hash::check('FreshSecret99Pw', $fresh->password));
        $this->assertNotNull($fresh->password_changed_at);
        foreach (Activity::all() as $row) {
            $dump = json_encode($row->getAttributes());
            $this->assertStringNotContainsString('FreshSecret99Pw', $dump);
            $this->assertStringNotContainsString(self::TEST_PASSWORD, $dump);
        }
        $this->assertTrue(Activity::where('event', 'password_changed')->where('causer_id', $user->id)->exists());
    }

    /* ── temporary password ───────────────────────────────────────────────────── */

    public function test_a_temporary_password_only_opens_the_change_password_flow(): void
    {
        $user = $this->actingAsRole('Ops', ['must_change_password' => true]);

        // Everything that is not part of choosing a new password is refused, with a code the SPA can act on.
        foreach (['/api/v1/clients', '/api/v1/port-calls', '/api/v1/invoices', '/api/v1/dashboard', '/api/v1/vessels'] as $path) {
            $this->getJson($path)->assertForbidden()->assertJsonPath('code', 'password_change_required');
        }

        // The way out stays open.
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('mustChangePassword', true);
        $this->getJson('/api/v1/auth/sessions')->assertOk();
        $this->putJson('/api/v1/auth/profile', ['name' => 'Still Me'])->assertOk();

        $this->postJson('/api/v1/auth/change-password', ['currentPassword' => self::TEST_PASSWORD, 'newPassword' => 'MyOwnNewPassw0rd'])->assertNoContent();

        $this->assertFalse($user->fresh()->must_change_password);
        $this->getJson('/api/v1/clients')->assertOk();
    }

    public function test_an_admin_with_a_pending_temporary_password_is_gated_too(): void
    {
        $this->actingAsRole('Admin', ['must_change_password' => true]);

        $this->getJson('/api/v1/users')->assertForbidden()->assertJsonPath('code', 'password_change_required');
    }
}
