<?php

namespace Tests\Feature;

use App\Services\PermissionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsInvoices;
use Tests\TestCase;

/**
 * ============================================================================
 * Class InvoiceCapabilitySplitTest
 * ============================================================================
 * Deskripsi: Memverifikasi pemisahan kapabilitas faktur (`invoices.manage`,
 * `invoices.issue`, `invoices.revise`, `invoices.delete`) serta `settings.billing`
 * di `PermissionRegistry` dan persistensi di `app_settings`.
 * ============================================================================
 */
final class InvoiceCapabilitySplitTest extends TestCase
{
    use BuildsInvoices;
    use RefreshDatabase;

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

    public function test_split_invoice_capabilities_can_be_configured_independently_in_app_settings(): void
    {
        $this->billingSetup();

        DB::table('app_settings')->insert([
            'key' => 'role_permissions',
            'value' => json_encode([
                'invoices.manage' => ['Admin', 'Finance', 'Ops'],
                'invoices.issue' => ['Admin', 'Ops'],
                'invoices.revise' => ['Admin', 'Ops'],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(PermissionRegistry::class)->flush();

        $this->assertFalse(app(PermissionRegistry::class)->allows('Finance', 'invoices.issue'));
        $this->assertTrue(app(PermissionRegistry::class)->allows('Ops', 'invoices.issue'));

        $this->actAs('Ops');
        $jo = $this->jobOrderFor(null);
        $id = $this->postDraft($jo, [$this->billLine($this->readyItem($jo, '10.00'))])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/invoices/{$id}/issue")->assertOk()->assertJsonPath('data.status', 'sent');
        $this->postJson("/api/v1/invoices/{$id}/revise", ['reason' => 'Regranted'])->assertCreated();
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
