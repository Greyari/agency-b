<?php

namespace Tests\Feature;

use App\Services\PermissionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ============================================================================
 * Class RequestCapabilityRenameTest
 * ============================================================================
 * Deskripsi: Memverifikasi bahwa kapabilitas item lembar kerja menggunakan
 * kunci kanonik `jobitems.create` dan `jobitems.price` tanpa kunci usang
 * `requests.create`.
 * ============================================================================
 */
final class RequestCapabilityRenameTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_item_capabilities_replace_legacy_request_capability(): void
    {
        $registry = app(PermissionRegistry::class);
        $described = collect($registry->describe()['capabilities'])->keyBy('key');

        $this->assertTrue($described->has('jobitems.create'));
        $this->assertTrue($described->has('jobitems.price'));
        $this->assertFalse($described->has('requests.create'));

        $this->assertTrue($registry->allows('Admin', 'jobitems.create'));
        $this->assertTrue($registry->allows('Ops', 'jobitems.create'));
        $this->assertTrue($registry->allows('PR', 'jobitems.create'));
        $this->assertFalse($registry->allows('Finance', 'jobitems.create'));

        $this->assertTrue($registry->allows('Admin', 'jobitems.price'));
        $this->assertTrue($registry->allows('Finance', 'jobitems.price'));
        $this->assertFalse($registry->allows('Ops', 'jobitems.price'));
        $this->assertFalse($registry->allows('PR', 'jobitems.price'));
    }
}
