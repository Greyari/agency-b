<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PermissionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * B5 renames `requests.create` to `jobitems.create`. The Roles screen saves the whole matrix, keyed by capability, in
 * app_settings: a key left under its old name is silently dropped (PermissionRegistry::build() falls back to the
 * config default), taking an administrator's regrant with it.
 */
final class RequestCapabilityRenameTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_11_03_110001_rename_request_capability.php';

    /** The defaults as a B4 save stored them, with Finance regranted on requests.create by an administrator. */
    private const LEGACY = [
        'clients.manage' => ['Admin', 'Ops'], 'clients.delete' => ['Admin'],
        'joborders.manage' => ['Admin', 'Ops'], 'joborders.delete' => ['Admin'],
        'requests.create' => ['Admin', 'Ops', 'PR', 'Finance'], 'vessels.create' => ['Admin', 'Ops'], 'vessels.manage' => ['Admin'],
        'invoices.manage' => ['Admin', 'Finance'], 'invoices.delete' => ['Admin'], 'attachments.manage' => ['Admin', 'Ops', 'Finance', 'PR'],
        'reports.view' => ['Admin', 'Finance'], 'costs.view' => ['Admin', 'Finance'], 'categories.manage' => ['Admin'], 'catalog.manage' => ['Admin', 'Finance'],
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
        $this->assertSame(['Admin', 'Ops', 'PR', 'Finance'], $saved['jobitems.create']);
        $this->assertArrayNotHasKey('requests.create', $saved);
        $this->assertSame(4, array_search('jobitems.create', array_keys($saved), true), 'the key keeps its position');
        $this->assertSame(['Admin', 'Finance'], $saved['catalog.manage'], 'other keys are untouched');
    }

    public function test_the_regranted_role_keeps_its_access_after_the_rename(): void
    {
        $this->save(self::LEGACY);
        $this->migration()->up();
        app(PermissionRegistry::class)->flush();

        Passport::actingAs(User::factory()->create(['role' => 'Finance', 'is_active' => true]));

        $this->assertContains('jobitems.create', $this->getJson('/api/v1/auth/me')->assertOk()->json('permissions'));
        // jobitems.price was never saved, so it takes its default.
        $this->assertContains('jobitems.price', $this->getJson('/api/v1/auth/me')->json('permissions'));
    }

    public function test_nothing_saved_means_nothing_to_rename(): void
    {
        $this->migration()->up();

        $this->assertNull(DB::table('app_settings')->where('key', 'role_permissions')->first());
    }

    public function test_a_save_that_already_has_the_new_key_is_left_alone(): void
    {
        $saved = ['clients.manage' => ['Admin', 'Ops'], 'jobitems.create' => ['Admin', 'PR']];
        $this->save($saved);

        $this->migration()->up();

        $this->assertSame($saved, $this->saved());
    }

    public function test_both_spellings_saved_keep_the_new_one(): void
    {
        $this->save(['requests.create' => ['Admin', 'Ops', 'PR'], 'jobitems.create' => ['Admin', 'PR']]);

        $this->migration()->up();

        $this->assertSame(['jobitems.create' => ['Admin', 'PR']], $this->saved());
    }

    public function test_down_restores_the_old_key_in_order(): void
    {
        $this->save(self::LEGACY);
        $migration = $this->migration();

        $migration->up();
        $migration->down();

        $this->assertSame(self::LEGACY, $this->saved());
    }
}
