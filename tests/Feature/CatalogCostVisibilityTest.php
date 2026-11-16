<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

/**
 * `costs.view` decides who sees the fee a cost-plus item adds. Without it the key is absent from the JSON (not
 * null): the SPA hiding a column is not access control.
 */
final class CatalogCostVisibilityTest extends TestCase
{
    use BuildsCatalog;
    use RefreshDatabase;

    private ServiceItem $item;

    private ServiceItemPrice $feePrice;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->client('Fee Principal');
        $this->item = $this->costPlusItem(['default_fee_pct' => '12.50']);
        $this->feePrice = $this->price($this->item, ['fee_pct' => '18.00']);
    }

    private function quoteUrl(): string
    {
        $jobOrder = $this->jobOrderFor($this->client);

        return "/api/v1/service-items/{$this->item->id}/price-quote?job_order_id={$jobOrder->id}&service_date=2026-06-15";
    }

    /** @return array<string, array{0: string}> */
    public static function rolesWithoutCostAccess(): array
    {
        return ['Ops' => ['Ops'], 'PR' => ['PR']];
    }

    /** @return array<string, array{0: string}> */
    public static function rolesWithCostAccess(): array
    {
        return ['Finance' => ['Finance'], 'Admin' => ['Admin']];
    }

    #[DataProvider('rolesWithoutCostAccess')]
    public function test_roles_without_costs_view_get_no_fee_key_anywhere(string $role): void
    {
        $this->actAs($role);

        $this->getJson('/api/v1/service-items')->assertOk()
            ->assertJsonPath('data.0.id', $this->item->id)
            ->assertJsonMissingPath('data.0.default_fee_pct');
        $this->getJson('/api/v1/service-items?perPage=10')->assertOk()
            ->assertJsonPath('data.0.id', $this->item->id)
            ->assertJsonMissingPath('data.0.default_fee_pct');
        $this->getJson("/api/v1/service-items?ids[]={$this->item->id}")->assertOk()->assertJsonMissingPath('data.0.default_fee_pct');

        $this->getJson("/api/v1/service-items/{$this->item->id}/prices")->assertOk()
            ->assertJsonPath('data.0.id', $this->feePrice->id)
            ->assertJsonMissingPath('data.0.fee_pct');

        $this->getJson($this->quoteUrl())->assertOk()
            ->assertJsonPath('data.source', 'general_price')
            ->assertJsonMissingPath('data.fee_pct');
    }

    #[DataProvider('rolesWithCostAccess')]
    public function test_roles_with_costs_view_see_the_fees(string $role): void
    {
        $this->actAs($role);

        $this->getJson('/api/v1/service-items')->assertOk()->assertJsonPath('data.0.default_fee_pct', '12.50');
        $this->getJson('/api/v1/service-items?perPage=10')->assertOk()->assertJsonPath('data.0.default_fee_pct', '12.50');
        $this->getJson("/api/v1/service-items/{$this->item->id}/prices")->assertOk()->assertJsonPath('data.0.fee_pct', '18.00');
        $this->getJson($this->quoteUrl())->assertOk()->assertJsonPath('data.fee_pct', '18.00');
    }

    public function test_the_fixed_unit_price_is_not_a_cost_and_stays_visible_to_everyone(): void
    {
        $fixed = $this->item(['name' => 'Fixed one']);
        $price = $this->price($fixed, ['unit_price' => '90.00']);
        $this->actAs('Ops');

        $this->getJson("/api/v1/service-items/{$fixed->id}/prices")->assertOk()->assertJsonPath('data.0.unit_price', '90.00')->assertJsonMissingPath('data.0.fee_pct');
        $jobOrder = $this->jobOrderFor($this->client);
        $this->getJson("/api/v1/service-items/{$fixed->id}/price-quote?job_order_id={$jobOrder->id}&service_date=2026-06-15")
            ->assertOk()->assertJsonPath('data.unit_price', '90.00')->assertJsonMissingPath('data.fee_pct');
        $this->assertSame('90.00', $price->fresh()->unit_price, 'leaving costs out of an answer must not touch the stored row');
    }

    public function test_a_role_regranted_catalog_manage_still_does_not_see_the_fee_in_what_it_writes(): void
    {
        // An administrator may hand catalog.manage to Ops on the Roles screen; that does not hand over costs.view.
        $this->actAs('Admin');
        $matrix = collect($this->getJson('/api/v1/admin/permissions')->assertOk()->json('capabilities'))->mapWithKeys(fn ($c) => [$c['key'] => $c['roles']])->all();
        $matrix['catalog.manage'][] = 'Ops';
        $this->putJson('/api/v1/admin/permissions', ['permissions' => $matrix])->assertOk();

        $this->actAs('Ops');

        $this->putJson("/api/v1/service-items/{$this->item->id}", ['name' => 'Renamed by Ops'])
            ->assertOk()->assertJsonPath('data.name', 'Renamed by Ops')->assertJsonMissingPath('data.default_fee_pct');
        $this->postJson('/api/v1/service-items', [
            'categoryId' => $this->item->category_id, 'code' => 'OPS-CP', 'name' => 'Ops created', 'pricingType' => 'cost_plus_percent', 'defaultFeePct' => 5,
        ])->assertCreated()->assertJsonMissingPath('data.default_fee_pct');
        $this->postJson("/api/v1/service-items/{$this->item->id}/prices", ['currency' => 'SGD', 'validFrom' => '2026-01-01', 'feePct' => 9])
            ->assertCreated()->assertJsonMissingPath('data.fee_pct');
        $this->putJson("/api/v1/service-item-prices/{$this->feePrice->id}", ['notes' => 'x'])->assertOk()->assertJsonMissingPath('data.fee_pct');

        $this->assertSame('5.00', ServiceItem::where('code', 'OPS-CP')->value('default_fee_pct'), 'the value is stored, only the answer leaves it out');
    }

    public function test_me_lists_the_catalog_capabilities_for_finance_and_not_for_ops(): void
    {
        $this->actAs('Finance');
        $finance = $this->getJson('/api/v1/auth/me')->assertOk()->json('permissions');
        $this->assertContains('catalog.manage', $finance);
        $this->assertContains('costs.view', $finance);

        foreach (['Ops', 'PR'] as $role) {
            $this->actAs($role);
            $permissions = $this->getJson('/api/v1/auth/me')->assertOk()->json('permissions');
            $this->assertNotContains('catalog.manage', $permissions, $role);
            $this->assertNotContains('costs.view', $permissions, $role);
        }

        $this->actAs('Admin');
        $admin = $this->getJson('/api/v1/auth/me')->assertOk()->json('permissions');
        $this->assertContains('catalog.manage', $admin);
        $this->assertContains('costs.view', $admin);
    }
}
