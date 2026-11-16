<?php

namespace Tests\Feature;

use App\Services\PermissionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * B6 splits status moves off `invoices.manage` into `invoices.issue` and `invoices.revise`. A saved matrix (the Roles screen)
 * seeds both from what `invoices.manage` held: splitting a capability must not silently take status moves from a role an
 * administrator regranted.
 */
final class InvoiceCapabilitySplitTest extends TestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

    private const MIGRATION = '2026_11_03_120002_split_invoice_capabilities.php';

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

    public function test_a_regrant_of_manage_carries_over_to_both_new_capabilities(): void
    {
        $this->save(['invoices.manage' => ['Admin', 'Finance', 'Ops'], 'clients.manage' => ['Admin']]);

        $this->migration()->up();

        $saved = $this->saved();
        $this->assertSame(['Admin', 'Finance', 'Ops'], $saved['invoices.issue']);
        $this->assertSame(['Admin', 'Finance', 'Ops'], $saved['invoices.revise']);
        $this->assertSame(['Admin'], $saved['clients.manage']);
        $this->assertSame(['Admin', 'Finance', 'Ops'], $saved['invoices.manage']);
    }

    public function test_a_role_regranted_manage_can_really_issue_after_the_split(): void
    {
        $this->billingSetup();
        $this->save(['invoices.manage' => ['Admin', 'Finance', 'Ops']]);
        $this->migration()->up();
        app(PermissionRegistry::class)->flush();

        $this->actAs('Ops');
        $jo = $this->jobOrderFor(null);
        $id = $this->postDraft($jo, [$this->billLine($this->readyItem($jo, '10.00'))])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/invoices/{$id}/issue")->assertOk()->assertJsonPath('data.status', 'sent');
        $this->postJson("/api/v1/invoices/{$id}/revise", ['reason' => 'Regranted'])->assertCreated();
    }

    public function test_a_role_taken_off_manage_stays_off_both(): void
    {
        $this->save(['invoices.manage' => ['Admin']]);
        $this->migration()->up();
        app(PermissionRegistry::class)->flush();

        $this->assertFalse(app(PermissionRegistry::class)->allows('Finance', 'invoices.issue'));
        $this->assertFalse(app(PermissionRegistry::class)->allows('Finance', 'invoices.revise'));
    }

    public function test_keys_already_saved_are_left_alone(): void
    {
        $this->save(['invoices.manage' => ['Admin', 'Ops'], 'invoices.issue' => ['Admin']]);

        $this->migration()->up();

        $this->assertSame(['Admin'], $this->saved()['invoices.issue']);
        $this->assertSame(['Admin', 'Ops'], $this->saved()['invoices.revise']);
    }

    public function test_nothing_saved_means_nothing_written(): void
    {
        $this->migration()->up();

        $this->assertNull(DB::table('app_settings')->where('key', 'role_permissions')->first());
    }

    public function test_a_save_without_manage_is_left_alone(): void
    {
        $saved = ['clients.manage' => ['Admin', 'Ops']];
        $this->save($saved);

        $this->migration()->up();

        $this->assertSame($saved, $this->saved());
    }

    public function test_down_removes_both_keys(): void
    {
        $this->save(['invoices.manage' => ['Admin', 'Ops']]);
        $this->migration()->up();

        $this->migration()->down();

        $this->assertSame(['invoices.manage' => ['Admin', 'Ops']], $this->saved());
    }

    public function test_down_with_nothing_saved_writes_nothing(): void
    {
        $this->migration()->down();

        $this->assertNull(DB::table('app_settings')->where('key', 'role_permissions')->first());
    }

    public function test_the_defaults(): void
    {
        $registry = app(PermissionRegistry::class);

        foreach (['invoices.issue', 'invoices.revise'] as $capability) {
            $this->assertTrue($registry->allows('Admin', $capability));
            $this->assertTrue($registry->allows('Finance', $capability));
            $this->assertFalse($registry->allows('Ops', $capability));
            $this->assertFalse($registry->allows('PR', $capability));
        }

        $this->assertTrue($registry->allows('Admin', 'settings.billing'));
        foreach (['Ops', 'Finance', 'PR'] as $role) {
            $this->assertFalse($registry->allows($role, 'settings.billing'));
        }

        $this->assertFalse($registry->allows('Finance', 'invoices.delete'));
        $this->assertTrue($registry->allows('Finance', 'invoices.manage'));
    }

    public function test_settings_billing_can_be_regranted_it_is_not_locked(): void
    {
        $this->actAs('Admin');

        $described = collect(app(PermissionRegistry::class)->describe()['capabilities'])->keyBy('key');

        $this->assertFalse($described['settings.billing']['locked']);
        $this->assertSame('Administration', $described['settings.billing']['group']);
        $this->assertSame('Finance', $described['invoices.issue']['group']);
        $this->assertSame('Create and edit draft invoices', $described['invoices.manage']['label']);
        $this->assertSame('Delete draft invoices', $described['invoices.delete']['label']);
        $this->assertSame('Upload and delete job sheet attachments', $described['attachments.manage']['label']);
    }
}
