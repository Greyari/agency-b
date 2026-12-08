<?php

namespace Tests\Feature;

use App\Services\AppSettings;
use App\Services\PermissionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ============================================================================
 * Class JobOrderCapabilityRenameTest
 * ============================================================================
 * Deskripsi: Memverifikasi bahwa kapabilitas job order menggunakan kunci
 * kanonik `joborders.*` (tanpa kunci usang `portcalls.*`) serta cache
 * `PermissionRegistry` otomatis invalidasi saat definisi berubah.
 * ============================================================================
 */
final class JobOrderCapabilityRenameTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_order_capabilities_use_canonical_keys_without_legacy_portcall_keys(): void
    {
        $described = collect(app(PermissionRegistry::class)->describe()['capabilities'])->keyBy('key');

        $this->assertTrue($described->has('joborders.manage'));
        $this->assertTrue($described->has('joborders.delete'));
        $this->assertFalse($described->has('portcalls.manage'));
        $this->assertFalse($described->has('portcalls.delete'));
    }

    public function test_a_deploy_that_changes_the_capability_set_never_reads_a_stale_cached_matrix(): void
    {
        app(PermissionRegistry::class)->matrix();

        config(['permissions.capabilities' => config('permissions.capabilities') + [
            'future.thing' => ['group' => 'Operations', 'label' => 'Future', 'roles' => ['Admin', 'Ops']],
        ]]);
        $afterDeploy = new PermissionRegistry(app(AppSettings::class));

        $this->assertSame(['Admin', 'Ops'], $afterDeploy->matrix()['future.thing']);
        $this->assertContains('future.thing', array_column($afterDeploy->describe()['capabilities'], 'key'));
    }

    public function test_a_deploy_that_changes_a_default_grant_never_reads_a_stale_cached_matrix(): void
    {
        app(PermissionRegistry::class)->matrix();

        $capabilities = config('permissions.capabilities');
        $capabilities['reports.view']['roles'][] = 'Ops';
        config(['permissions.capabilities' => $capabilities]);
        $afterDeploy = new PermissionRegistry(app(AppSettings::class));

        $this->assertSame(['Admin', 'Finance', 'Ops'], $afterDeploy->matrix()['reports.view']);
    }
}
