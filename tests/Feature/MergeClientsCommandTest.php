<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `agency:merge-clients` folds duplicate client rows into one survivor. It is
 * purely local — Agency owns its clients outright.
 */
class MergeClientsCommandTest extends TestCase
{
    use RefreshDatabase;

    private function jobOrderFor(Client $client, string $vesselName = 'MV Test'): JobOrder
    {
        $vessel = AgencyVessel::create(['name' => $vesselName]);

        return JobOrder::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => $vesselName,
            'owner_id' => $client->id,
            'owner_name' => $client->name,
        ]);
    }

    public function test_it_repoints_job_orders_and_soft_deletes_the_duplicates(): void
    {
        $survivor = Client::create(['name' => 'PT. Boskalis Indonesia']);
        $duplicate = Client::create(['name' => 'Boskalis Indonesia PT']);

        $call = $this->jobOrderFor($duplicate, 'MV Ndeavor');

        $this->artisan('agency:merge-clients', [
            'survivor' => $survivor->id,
            'merged' => [$duplicate->id],
        ])->assertSuccessful();

        $call->refresh();
        $this->assertSame($survivor->id, $call->owner_id);
        // The denormalised snapshot must follow, or lists and invoices keep
        // showing the merged-away spelling.
        $this->assertSame('PT. Boskalis Indonesia', $call->owner_name);

        $this->assertSoftDeleted('clients', ['id' => $duplicate->id]);
        $this->assertDatabaseHas('clients', ['id' => $survivor->id, 'deleted_at' => null]);
    }

    public function test_dry_run_reports_without_writing(): void
    {
        $survivor = Client::create(['name' => 'DEME Singapore']);
        $duplicate = Client::create(['name' => 'DEME S.G.']);
        $call = $this->jobOrderFor($duplicate, 'MV Bonny River');

        $this->artisan('agency:merge-clients', [
            'survivor' => $survivor->id,
            'merged' => [$duplicate->id],
            '--dry-run' => true,
        ])->assertSuccessful();

        $call->refresh();
        $this->assertSame($duplicate->id, $call->owner_id);
        $this->assertDatabaseHas('clients', ['id' => $duplicate->id, 'deleted_at' => null]);
    }

    private function pricedItem(string $code = 'MERGE-1'): ServiceItem
    {
        return ServiceItem::create([
            'category_id' => InvoiceLineCategory::firstOrCreate(['name' => 'Merge category'])->id,
            'code' => $code,
            'name' => "Item {$code}",
            'pricing_type' => 'fixed_unit',
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function priceFor(ServiceItem $item, ?Client $client, array $attributes = []): ServiceItemPrice
    {
        return ServiceItemPrice::create(array_merge([
            'service_item_id' => $item->id,
            'client_id' => $client?->id,
            'currency' => 'USD',
            'unit_price' => 100,
            'valid_from' => '2026-01-01',
            'valid_to' => '2026-06-30',
        ], $attributes));
    }

    public function test_it_moves_the_catalog_prices_of_the_merged_clients_to_the_survivor(): void
    {
        $survivor = Client::create(['name' => 'Wilhelmsen Ship Management']);
        $duplicate = Client::create(['name' => 'Wilhelmsen Ship Mgmt']);
        $item = $this->pricedItem();
        $kept = $this->priceFor($item, $survivor, ['valid_from' => '2026-01-01', 'valid_to' => '2026-06-30']);
        // Same item and currency, but a period that follows the survivor's: no collision.
        $moved = $this->priceFor($item, $duplicate, ['valid_from' => '2026-07-01', 'valid_to' => null]);
        // Another currency may share any period.
        $movedSgd = $this->priceFor($item, $duplicate, ['currency' => 'SGD', 'valid_from' => '2026-01-01']);
        $general = $this->priceFor($item, null, ['valid_from' => '2026-01-01', 'valid_to' => null]);

        $this->artisan('agency:merge-clients', ['survivor' => $survivor->id, 'merged' => [$duplicate->id]])
            ->expectsOutputToContain('Catalog prices to move: 2')
            ->assertSuccessful();

        $this->assertSame($survivor->id, $moved->fresh()->client_id);
        $this->assertSame($survivor->id, $movedSgd->fresh()->client_id);
        $this->assertSame($survivor->id, $kept->fresh()->client_id);
        $this->assertNull($general->fresh()->client_id, 'the general price is nobody\'s and stays that way');
        $this->assertSoftDeleted('clients', ['id' => $duplicate->id]);
    }

    public function test_overlapping_prices_stop_the_merge_before_anything_changes(): void
    {
        $survivor = Client::create(['name' => 'Samudera Indonesia']);
        $duplicate = Client::create(['name' => 'Samudera Indo']);
        $call = $this->jobOrderFor($duplicate);
        $item = $this->pricedItem('COLLIDE-1');
        $clean = $this->pricedItem('CLEAN-1');
        $mine = $this->priceFor($item, $survivor, ['valid_from' => '2026-01-01', 'valid_to' => '2026-06-30']);
        $theirs = $this->priceFor($item, $duplicate, ['valid_from' => '2026-06-30', 'valid_to' => null]); // shares June 30
        $cleanPrice = $this->priceFor($clean, $duplicate);

        $this->artisan('agency:merge-clients', ['survivor' => $survivor->id, 'merged' => [$duplicate->id]])
            ->expectsOutputToContain('COLLIDE-1')
            ->doesntExpectOutputToContain('CLEAN-1')
            ->assertFailed();

        // A half-done merge is worse than none: no price, job order or client moved.
        $this->assertSame($survivor->id, $mine->fresh()->client_id);
        $this->assertSame($duplicate->id, $theirs->fresh()->client_id);
        $this->assertSame($duplicate->id, $cleanPrice->fresh()->client_id);
        $this->assertSame($duplicate->id, $call->fresh()->owner_id);
        $this->assertDatabaseHas('clients', ['id' => $duplicate->id, 'deleted_at' => null]);
    }

    public function test_two_merged_clients_that_overlap_each_other_stop_the_merge_too(): void
    {
        $survivor = Client::create(['name' => 'Evergreen Marine']);
        $first = Client::create(['name' => 'Evergreen Marine Corp']);
        $second = Client::create(['name' => 'Evergreen Line']);
        $item = $this->pricedItem('PAIR-1');
        $a = $this->priceFor($item, $first, ['valid_from' => '2026-01-01', 'valid_to' => '2026-03-31']);
        $b = $this->priceFor($item, $second, ['valid_from' => '2026-03-31', 'valid_to' => null]);

        $this->artisan('agency:merge-clients', ['survivor' => $survivor->id, 'merged' => [$first->id, $second->id]])
            ->expectsOutputToContain('PAIR-1')
            ->assertFailed();

        $this->assertSame($first->id, $a->fresh()->client_id);
        $this->assertSame($second->id, $b->fresh()->client_id);
        $this->assertDatabaseHas('clients', ['id' => $first->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('clients', ['id' => $second->id, 'deleted_at' => null]);
    }

    public function test_a_collision_is_reported_by_a_dry_run_too(): void
    {
        $survivor = Client::create(['name' => 'Maersk Line']);
        $duplicate = Client::create(['name' => 'Maersk Line AS']);
        $item = $this->pricedItem('DRY-1');
        $this->priceFor($item, $survivor, ['valid_from' => '2026-01-01', 'valid_to' => null]);
        $theirs = $this->priceFor($item, $duplicate, ['valid_from' => '2026-05-01', 'valid_to' => '2026-05-31']);

        $this->artisan('agency:merge-clients', ['survivor' => $survivor->id, 'merged' => [$duplicate->id], '--dry-run' => true])
            ->expectsOutputToContain('DRY-1')
            ->assertFailed();

        $this->assertSame($duplicate->id, $theirs->fresh()->client_id);
    }

    public function test_a_dry_run_counts_the_prices_without_moving_them(): void
    {
        $survivor = Client::create(['name' => 'PSA Marine']);
        $duplicate = Client::create(['name' => 'PSA Marine Pte']);
        $price = $this->priceFor($this->pricedItem('DRY-2'), $duplicate);

        $this->artisan('agency:merge-clients', ['survivor' => $survivor->id, 'merged' => [$duplicate->id], '--dry-run' => true])
            ->expectsOutputToContain('Catalog prices to move: 1')
            ->assertSuccessful();

        $this->assertSame($duplicate->id, $price->fresh()->client_id);
    }

    public function test_prices_of_different_currencies_or_items_do_not_collide(): void
    {
        $survivor = Client::create(['name' => 'Hapag-Lloyd']);
        $duplicate = Client::create(['name' => 'Hapag Lloyd AG']);
        $one = $this->pricedItem('SPLIT-1');
        $two = $this->pricedItem('SPLIT-2');
        $this->priceFor($one, $survivor);
        $this->priceFor($one, $duplicate, ['currency' => 'SGD']);
        $this->priceFor($two, $duplicate);

        $this->artisan('agency:merge-clients', ['survivor' => $survivor->id, 'merged' => [$duplicate->id]])->assertSuccessful();

        $this->assertSame(3, ServiceItemPrice::where('client_id', $survivor->id)->count());
    }

    public function test_it_refuses_a_partial_merge_when_an_id_is_unknown(): void
    {
        $survivor = Client::create(['name' => 'Jurong Port']);
        $duplicate = Client::create(['name' => 'Jurong Port Pte']);
        $call = $this->jobOrderFor($duplicate, 'MV Rotterdam');

        $this->artisan('agency:merge-clients', [
            'survivor' => $survivor->id,
            'merged' => [$duplicate->id, '00000000-0000-7000-8000-000000000000'],
        ])->assertFailed();

        // Nothing may be written when one id is bogus — a half-done merge is
        // worse than none, because the operator believes it finished.
        $call->refresh();
        $this->assertSame($duplicate->id, $call->owner_id);
        $this->assertDatabaseHas('clients', ['id' => $duplicate->id, 'deleted_at' => null]);
    }
}
