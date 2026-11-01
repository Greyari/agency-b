<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AppSettings;
use App\Services\PermissionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

final class JobOrderCapabilityRenameTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_10_29_100003_rename_job_order_capabilities.php';

    /** The defaults as a pre-B3 save stored them, with PR regranted on portcalls.manage by an administrator. */
    private const LEGACY = [
        'clients.manage' => ['Admin', 'Ops'], 'clients.delete' => ['Admin'],
        'portcalls.manage' => ['Admin', 'Ops', 'PR'], 'portcalls.delete' => ['Admin'],
        'requests.create' => ['Admin', 'Ops', 'PR'], 'vessels.create' => ['Admin', 'Ops'], 'vessels.manage' => ['Admin'],
        'invoices.manage' => ['Admin', 'Finance'], 'invoices.delete' => ['Admin'], 'attachments.manage' => ['Admin', 'Ops', 'Finance', 'PR'],
        'reports.view' => ['Admin', 'Finance'], 'categories.manage' => ['Admin'],
        'users.manage' => ['Admin'], 'audit.view' => ['Admin'], 'roles.manage' => ['Admin'],
    ];

    private function save(array $matrix): void
    {
        DB::table('app_settings')->insert(['key' => 'role_permissions', 'value' => json_encode($matrix), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function saved(): array
    {
        return json_decode((string) DB::table('app_settings')->where('key', 'role_permissions')->value('value'), true);
    }

    private function migration(): object
    {
        return require database_path('migrations/'.self::MIGRATION);
    }

    public function test_a_saved_regrant_survives_the_rename_in_place(): void
    {
        $this->save(self::LEGACY);

        $this->migration()->up();

        $saved = $this->saved();
        $this->assertSame(['Admin', 'Ops', 'PR'], $saved['joborders.manage']);
        $this->assertSame(['Admin'], $saved['joborders.delete']);
        $this->assertArrayNotHasKey('portcalls.manage', $saved);
        $this->assertSame(2, array_search('joborders.manage', array_keys($saved), true), 'the key keeps its position');
    }

    public function test_the_regranted_role_keeps_its_access_after_the_rename(): void
    {
        $this->save(self::LEGACY);
        $this->migration()->up();
        app(PermissionRegistry::class)->flush();

        Passport::actingAs(User::factory()->create(['role' => 'PR', 'is_active' => true]));

        $this->assertContains('joborders.manage', $this->getJson('/api/v1/auth/me')->assertOk()->json('permissions'));
        $this->postJson('/api/v1/job-orders', ['vesselName' => 'MV REGRANT'])->assertCreated();
    }

    public function test_nothing_saved_means_nothing_to_rename(): void
    {
        $this->migration()->up();

        $this->assertNull(DB::table('app_settings')->where('key', 'role_permissions')->first());
    }

    public function test_down_restores_the_old_keys_in_order(): void
    {
        $this->save(self::LEGACY);
        $migration = $this->migration();

        $migration->up();
        $migration->down();

        $this->assertSame(self::LEGACY, $this->saved());
    }

    public function test_a_deploy_that_changes_the_capability_set_never_reads_a_stale_cached_matrix(): void
    {
        app(PermissionRegistry::class)->matrix(); // cached under today's capability set

        config(['permissions.capabilities' => config('permissions.capabilities') + [
            'future.thing' => ['group' => 'Operations', 'label' => 'Future', 'roles' => ['Admin', 'Ops']],
        ]]);
        $afterDeploy = new PermissionRegistry(app(AppSettings::class));

        $this->assertSame(['Admin', 'Ops'], $afterDeploy->matrix()['future.thing']);
        $this->assertContains('future.thing', array_column($afterDeploy->describe()['capabilities'], 'key'));
    }

    /** Same keys, one default changed (B4–B6 change defaults too): the new default must take effect at once. */
    public function test_a_deploy_that_changes_a_default_grant_never_reads_a_stale_cached_matrix(): void
    {
        app(PermissionRegistry::class)->matrix(); // cached under today's definitions

        $capabilities = config('permissions.capabilities');
        $capabilities['reports.view']['roles'][] = 'Ops';
        config(['permissions.capabilities' => $capabilities]);
        $afterDeploy = new PermissionRegistry(app(AppSettings::class));

        $this->assertSame(['Admin', 'Finance', 'Ops'], $afterDeploy->matrix()['reports.view']);
    }
}
