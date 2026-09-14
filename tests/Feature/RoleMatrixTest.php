<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * The two-team boundary: Ops writes port calls, Finance writes invoices,
 * neither crosses over, everyone can read. This matrix is the acceptance
 * suite for the Admin/Ops/Finance model.
 */
class RoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        Passport::actingAs($user);

        return $user;
    }

    public function test_finance_cannot_operate_the_port_call_board(): void
    {
        $this->loginAs('Finance');

        $this->postJson('/api/v1/port-calls', ['vesselName' => 'MV X'])->assertForbidden();
    }

    public function test_ops_cannot_write_invoices(): void
    {
        $this->loginAs('Ops');

        // 403 from the role gate, before any body validation runs.
        $this->postJson('/api/v1/invoices', [])->assertForbidden();
    }

    public function test_both_teams_can_read_the_board_and_invoices(): void
    {
        foreach (['Ops', 'Finance'] as $role) {
            $this->loginAs($role);
            $this->getJson('/api/v1/port-calls')->assertOk();
            $this->getJson('/api/v1/invoices')->assertOk();
            $this->getJson('/api/v1/clients')->assertOk();
        }
    }

    public function test_only_admin_manages_users(): void
    {
        $this->loginAs('Ops');
        $this->getJson('/api/v1/users')->assertForbidden();

        $this->loginAs('Admin');
        $this->getJson('/api/v1/users')->assertOk();
    }

    public function test_deactivating_a_user_revokes_their_tokens(): void
    {
        $admin = $this->loginAs('Admin');
        $target = User::factory()->create(['role' => 'Ops', 'is_active' => true]);

        // Give the target a live token, then have the admin deactivate them.
        Passport::actingAs($target);
        $this->getJson('/api/v1/port-calls')->assertOk();

        Passport::actingAs($admin);
        $this->putJson("/api/v1/users/{$target->id}", [
            'name' => $target->name,
            'email' => $target->email,
            'role' => 'Ops',
            'isActive' => false,
        ])->assertOk();

        $this->assertSame(0, $target->tokens()->where('revoked', false)->count());
    }
}
