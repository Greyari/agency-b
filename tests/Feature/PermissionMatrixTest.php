<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PermissionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** The editable role × capability matrix (Roles screen): what an administrator may change, and what never changes. */
class PermissionMatrixTest extends TestCase
{
    use RefreshDatabase;

    private function actAs(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true]);
        Passport::actingAs($user);

        return $user;
    }

    /** The current matrix as the API would accept it back. @return array<string, list<string>> */
    private function currentMatrix(): array
    {
        return collect($this->getJson('/api/v1/admin/permissions')->assertOk()->json('capabilities'))
            ->mapWithKeys(fn ($c) => [$c['key'] => $c['roles']])
            ->all();
    }

    public function test_defaults_reproduce_the_two_team_model(): void
    {
        $registry = app(PermissionRegistry::class);

        $this->assertTrue($registry->allows('Ops', 'joborders.manage'));
        $this->assertFalse($registry->allows('Finance', 'joborders.manage'));
        $this->assertTrue($registry->allows('Finance', 'invoices.manage'));
        $this->assertFalse($registry->allows('Ops', 'invoices.manage'));
        $this->assertTrue($registry->allows('PR', 'jobitems.create'));
        $this->assertFalse($registry->allows('PR', 'jobitems.price'));
        $this->assertTrue($registry->allows('Finance', 'jobitems.price'));
        $this->assertFalse($registry->allows('PR', 'clients.manage'));
        $this->assertTrue($registry->allows('Admin', 'audit.view'));
        $this->assertFalse($registry->allows('Finance', 'users.manage'));
    }

    public function test_an_unknown_capability_or_role_is_denied_not_allowed(): void
    {
        $registry = app(PermissionRegistry::class);

        $this->assertFalse($registry->allows('Admin', 'does.not.exist'));
        $this->assertFalse($registry->allows('Intern', 'clients.manage'));
        $this->assertFalse($registry->allows(null, 'clients.manage'));
    }

    public function test_only_roles_manage_can_read_or_change_the_matrix(): void
    {
        $this->actAs('Finance');

        $this->getJson('/api/v1/admin/permissions')->assertForbidden();
        $this->putJson('/api/v1/admin/permissions', ['permissions' => []])->assertForbidden();
    }

    public function test_the_matrix_lists_every_capability_with_its_group_lock_and_holders(): void
    {
        $this->actAs('Admin');

        $body = $this->getJson('/api/v1/admin/permissions')->assertOk()->json();

        $this->assertSame(['Admin', 'Ops', 'Finance', 'PR'], $body['roles']);
        $byKey = collect($body['capabilities'])->keyBy('key');
        $this->assertSame(['Admin', 'Finance'], $byKey['invoices.manage']['roles']);
        $this->assertFalse($byKey['invoices.manage']['locked']);
        $this->assertTrue($byKey['users.manage']['locked']);
        $this->assertSame('Finance', $byKey['invoices.manage']['group']);
    }

    public function test_granting_and_revoking_takes_effect_on_the_next_request_and_is_audited(): void
    {
        $admin = $this->actAs('Admin');
        $matrix = $this->currentMatrix();

        // Ops may now see bank settings; Finance may no longer write invoices.
        $matrix['settings.billing'][] = 'Ops';
        $matrix['invoices.manage'] = array_values(array_diff($matrix['invoices.manage'], ['Finance']));
        $this->putJson('/api/v1/admin/permissions', ['permissions' => $matrix])->assertOk();

        Passport::actingAs(User::factory()->create(['role' => 'Ops']));
        $this->postJson('/api/v1/bank-accounts', [])->assertUnprocessable();
        $this->getJson('/api/v1/auth/me')->assertJsonFragment(['permissions' => app(PermissionRegistry::class)->forRole('Ops')]);
        $this->assertContains('settings.billing', $this->getJson('/api/v1/auth/me')->json('permissions'));

        Passport::actingAs(User::factory()->create(['role' => 'Finance']));
        $this->postJson('/api/v1/invoices', [])->assertForbidden();

        $row = Activity::where('log_name', 'admin')->where('event', 'permissions.updated')->firstOrFail();
        $this->assertSame($admin->id, $row->causer_id);
        $this->assertSame(['Ops'], $row->properties['changes']['settings.billing']['added']);
        $this->assertSame(['Finance'], $row->properties['changes']['invoices.manage']['removed']);
    }

    public function test_an_unchanged_matrix_writes_no_audit_row(): void
    {
        $this->actAs('Admin');

        $this->putJson('/api/v1/admin/permissions', ['permissions' => $this->currentMatrix()])->assertOk();

        $this->assertSame(0, Activity::where('event', 'permissions.updated')->count());
    }

    public function test_admin_can_never_be_removed_from_a_capability(): void
    {
        $this->actAs('Admin');
        $matrix = $this->currentMatrix();
        $matrix['invoices.manage'] = ['Finance']; // tries to drop Admin

        $this->putJson('/api/v1/admin/permissions', ['permissions' => $matrix])->assertOk();

        $this->assertContains('Admin', $this->currentMatrix()['invoices.manage']);
    }

    public function test_administration_capabilities_cannot_be_granted_to_another_role(): void
    {
        $this->actAs('Admin');
        $matrix = $this->currentMatrix();
        $matrix['users.manage'] = ['Admin', 'Finance'];

        $this->putJson('/api/v1/admin/permissions', ['permissions' => $matrix])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('permissions.users.manage');

        $this->assertSame(['Admin'], $this->currentMatrix()['users.manage']);
    }

    public function test_the_matrix_must_be_complete_and_made_of_known_things(): void
    {
        $this->actAs('Admin');
        $matrix = $this->currentMatrix();

        $incomplete = $matrix;
        unset($incomplete['clients.manage']);
        $this->putJson('/api/v1/admin/permissions', ['permissions' => $incomplete])->assertUnprocessable();

        $unknownRole = $matrix;
        $unknownRole['clients.manage'] = ['Admin', 'Intern'];
        $this->putJson('/api/v1/admin/permissions', ['permissions' => $unknownRole])->assertUnprocessable();

        $unknownCapability = $matrix + ['made.up' => ['Admin']];
        $this->putJson('/api/v1/admin/permissions', ['permissions' => $unknownCapability])->assertUnprocessable();

        $this->putJson('/api/v1/admin/permissions', [])->assertUnprocessable();
    }
}
