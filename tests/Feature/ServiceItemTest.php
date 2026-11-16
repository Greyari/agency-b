<?php

namespace Tests\Feature;

use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

/** The service catalog's items: what Finance may enter, what is refused, and what the list returns. */
final class ServiceItemTest extends TestCase
{
    use BuildsCatalog;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->actAs('Finance');
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'categoryId' => $this->category()->id,
            'code' => 'GW-01',
            'name' => 'Guest worker handling',
            'pricingType' => 'fixed_unit',
            'unit' => 'per crew',
        ], $overrides);
    }

    public function test_an_item_is_created_with_a_normalised_code_and_the_list_shape(): void
    {
        $response = $this->postJson('/api/v1/service-items', $this->payload(['code' => '  gw-01.a_b ', 'name' => '  Guest worker handling  ']))
            ->assertCreated()
            ->assertJsonPath('data.code', 'GW-01.A_B')
            ->assertJsonPath('data.name', 'Guest worker handling')
            ->assertJsonPath('data.pricing_type', 'fixed_unit')
            ->assertJsonPath('data.unit', 'per crew')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.category.name', 'Agency Services')
            ->assertJsonPath('data.prices_count', 0)
            ->assertJsonPath('data.default_fee_pct', null);

        $this->assertDatabaseHas('service_items', ['id' => $response->json('data.id'), 'code' => 'GW-01.A_B', 'created_by' => $this->user->name]);
        $this->assertSame(['id', 'name'], array_keys($response->json('data.category')));
    }

    public function test_is_active_can_be_set_at_creation(): void
    {
        $this->postJson('/api/v1/service-items', $this->payload(['isActive' => false]))
            ->assertCreated()->assertJsonPath('data.is_active', false);
    }

    public function test_a_duplicate_code_is_refused_whatever_its_case(): void
    {
        $this->item(['code' => 'DUP-1']);

        $this->postJson('/api/v1/service-items', $this->payload(['code' => 'dup-1']))
            ->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->assertSame(1, ServiceItem::count());
    }

    public function test_the_required_fields_and_their_formats_are_validated(): void
    {
        $this->postJson('/api/v1/service-items', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['categoryId', 'code', 'name', 'pricingType']);

        $this->postJson('/api/v1/service-items', $this->payload(['categoryId' => 'not-a-uuid']))
            ->assertUnprocessable()->assertJsonValidationErrors(['categoryId']);
        $this->postJson('/api/v1/service-items', $this->payload(['categoryId' => '0199ffff-0000-7000-8000-000000000001']))
            ->assertUnprocessable()->assertJsonValidationErrors(['categoryId']);
        $this->postJson('/api/v1/service-items', $this->payload(['pricingType' => 'per_gt']))
            ->assertUnprocessable()->assertJsonValidationErrors(['pricingType']);
        $this->postJson('/api/v1/service-items', $this->payload(['name' => str_repeat('x', 256)]))
            ->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->postJson('/api/v1/service-items', $this->payload(['unit' => str_repeat('x', 51)]))
            ->assertUnprocessable()->assertJsonValidationErrors(['unit']);

        foreach (['-LEAD', 'HAS SPACE', 'bad/char', str_repeat('A', 51), ['A']] as $bad) {
            $this->postJson('/api/v1/service-items', $this->payload(['code' => $bad]))
                ->assertUnprocessable()->assertJsonValidationErrors(['code']);
        }
    }

    public function test_the_code_cannot_change_but_the_same_code_is_accepted(): void
    {
        $item = $this->item(['code' => 'KEEP-1', 'name' => 'Old name']);

        $this->putJson("/api/v1/service-items/{$item->id}", ['code' => 'OTHER-1'])
            ->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->assertSame('KEEP-1', $item->fresh()->code);

        $this->putJson("/api/v1/service-items/{$item->id}", ['code' => 'keep-1', 'name' => 'New name'])
            ->assertOk()->assertJsonPath('data.code', 'KEEP-1')->assertJsonPath('data.name', 'New name');
    }

    public function test_the_pricing_type_cannot_change_once_the_item_has_prices(): void
    {
        $item = $this->item();
        $this->price($item);

        $this->putJson("/api/v1/service-items/{$item->id}", ['pricingType' => 'ad_hoc'])
            ->assertUnprocessable()->assertJsonValidationErrors(['pricingType']);
        $this->assertSame('fixed_unit', $item->fresh()->pricing_type->value);

        // Sending the type it already has is not a change.
        $this->putJson("/api/v1/service-items/{$item->id}", ['pricingType' => 'fixed_unit', 'name' => 'Renamed'])->assertOk();
    }

    public function test_the_type_changes_freely_while_there_are_no_prices_and_the_fee_goes_with_it(): void
    {
        $item = $this->costPlusItem();
        $this->assertSame('12.50', $item->fresh()->default_fee_pct);

        // Moving away from cost-plus clears the fee, even though the form did not send it.
        $this->putJson("/api/v1/service-items/{$item->id}", ['pricingType' => 'fixed_unit'])
            ->assertOk()->assertJsonPath('data.pricing_type', 'fixed_unit')->assertJsonPath('data.default_fee_pct', null);
        $this->assertNull($item->fresh()->default_fee_pct);

        // And moving to cost-plus needs the fee in the same request.
        $this->putJson("/api/v1/service-items/{$item->id}", ['pricingType' => 'cost_plus_percent'])
            ->assertUnprocessable()->assertJsonValidationErrors(['defaultFeePct']);
        $this->putJson("/api/v1/service-items/{$item->id}", ['pricingType' => 'cost_plus_percent', 'defaultFeePct' => 7.5])
            ->assertOk()->assertJsonPath('data.default_fee_pct', '7.50');
    }

    public function test_the_default_fee_belongs_to_cost_plus_items_only(): void
    {
        $this->postJson('/api/v1/service-items', $this->payload(['code' => 'CP-1', 'pricingType' => 'cost_plus_percent']))
            ->assertUnprocessable()->assertJsonValidationErrors(['defaultFeePct']);
        $this->postJson('/api/v1/service-items', $this->payload(['code' => 'CP-1', 'pricingType' => 'cost_plus_percent', 'defaultFeePct' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors(['defaultFeePct']);
        $this->postJson('/api/v1/service-items', $this->payload(['code' => 'FX-1', 'defaultFeePct' => 5]))
            ->assertUnprocessable()->assertJsonValidationErrors(['defaultFeePct']);
        $this->postJson('/api/v1/service-items', $this->payload(['code' => 'AH-1', 'pricingType' => 'ad_hoc', 'defaultFeePct' => 5]))
            ->assertUnprocessable()->assertJsonValidationErrors(['defaultFeePct']);

        // Nothing, null and '' are all "no fee" for the types that take none.
        foreach ([[], ['defaultFeePct' => null], ['defaultFeePct' => '']] as $i => $none) {
            $this->postJson('/api/v1/service-items', $this->payload(['code' => "FX-OK-{$i}"] + $none))
                ->assertCreated()->assertJsonPath('data.default_fee_pct', null);
        }
        $this->postJson('/api/v1/service-items', $this->payload(['code' => 'AH-OK', 'pricingType' => 'ad_hoc', 'unit' => null]))->assertCreated();
    }

    public function test_the_default_fee_is_a_percentage_between_zero_and_999_99(): void
    {
        foreach ([-0.01, 1000, '999.995', 'abc', [5], '1e30'] as $bad) {
            $this->postJson('/api/v1/service-items', $this->payload(['code' => 'CP-BAD', 'pricingType' => 'cost_plus_percent', 'defaultFeePct' => $bad]))
                ->assertUnprocessable()->assertJsonValidationErrors(['defaultFeePct']);
        }

        foreach (['0' => 0, '999.99' => '999.99', '12.5' => 12.5] as $code => $ok) {
            $this->postJson('/api/v1/service-items', $this->payload(['code' => "CP-{$code}", 'pricingType' => 'cost_plus_percent', 'defaultFeePct' => $ok]))
                ->assertCreated();
        }
        $this->assertSame('999.99', ServiceItem::where('code', 'CP-999.99')->value('default_fee_pct'));
    }

    public function test_the_default_fee_takes_at_most_two_decimals(): void
    {
        // Within the ceiling, so only the precision rule can refuse it. PostgreSQL would round 12.345 on write and SQLite
        // would keep it, so the two environments must not be allowed to disagree.
        foreach ([12.345, '12.345', '0.001'] as $bad) {
            $this->postJson('/api/v1/service-items', $this->payload(['code' => 'DEC-BAD', 'pricingType' => 'cost_plus_percent', 'defaultFeePct' => $bad]))
                ->assertUnprocessable()->assertJsonValidationErrors(['defaultFeePct']);
        }

        $item = $this->costPlusItem(['code' => 'DEC-1']);
        $this->putJson("/api/v1/service-items/{$item->id}", ['defaultFeePct' => 12.345])->assertUnprocessable()->assertJsonValidationErrors(['defaultFeePct']);
        $this->assertSame('12.50', $item->fresh()->default_fee_pct);

        // One or two decimals, or none, are fine; so is a partial update that leaves the stored fee alone.
        $this->putJson("/api/v1/service-items/{$item->id}", ['defaultFeePct' => '12.34'])->assertOk()->assertJsonPath('data.default_fee_pct', '12.34');
        $this->putJson("/api/v1/service-items/{$item->id}", ['defaultFeePct' => 7])->assertOk()->assertJsonPath('data.default_fee_pct', '7.00');
        $this->putJson("/api/v1/service-items/{$item->id}", ['name' => 'Renamed'])->assertOk()->assertJsonPath('data.default_fee_pct', '7.00');
    }

    public function test_an_update_is_partial(): void
    {
        $item = $this->item(['code' => 'PART-1', 'name' => 'Original', 'unit' => 'per night', 'is_active' => true]);

        // Only the name is sent: everything else stays.
        $this->putJson("/api/v1/service-items/{$item->id}", ['name' => 'Renamed'])->assertOk();
        $fresh = $item->fresh();
        $this->assertSame('Renamed', $fresh->name);
        $this->assertSame('per night', $fresh->unit);
        $this->assertSame($item->category_id, $fresh->category_id);
        $this->assertSame('fixed_unit', $fresh->pricing_type->value);
        $this->assertTrue($fresh->is_active);

        // An explicit null clears an optional field...
        $this->putJson("/api/v1/service-items/{$item->id}", ['unit' => null])->assertOk()->assertJsonPath('data.unit', null);
        $this->assertNull($item->fresh()->unit);
        $this->assertSame('Renamed', $item->fresh()->name);

        // ...'' means null too...
        $item->update(['unit' => 'per document']);
        $this->putJson("/api/v1/service-items/{$item->id}", ['unit' => ''])->assertOk();
        $this->assertNull($item->fresh()->unit);

        // ...and validation still decides whether a required field may be cleared.
        $this->putJson("/api/v1/service-items/{$item->id}", ['name' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->putJson("/api/v1/service-items/{$item->id}", ['isActive' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['isActive']);

        $this->putJson("/api/v1/service-items/{$item->id}", ['isActive' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->putJson("/api/v1/service-items/{$item->id}", ['name' => 'Still renamed'])->assertOk();
        $this->assertFalse($item->fresh()->is_active);
    }

    public function test_updating_an_item_stamps_who_did_it_and_shows_the_price_count(): void
    {
        $item = $this->item();
        $this->price($item);
        $this->price($item, ['currency' => 'SGD']);

        $this->putJson("/api/v1/service-items/{$item->id}", ['name' => 'Touched'])
            ->assertOk()->assertJsonPath('data.prices_count', 2)->assertJsonPath('data.category.id', $item->category_id);
        $this->assertSame($this->user->name, $item->fresh()->updated_by);
    }

    public function test_deleting_an_item_deletes_its_prices_and_audits_each_row(): void
    {
        $item = $this->item();
        $first = $this->price($item);
        $second = $this->price($item, ['currency' => 'SGD']);
        $other = $this->item();
        $this->price($other);

        $this->deleteJson("/api/v1/service-items/{$item->id}")->assertNoContent();

        $this->assertModelMissing($item);
        $this->assertModelMissing($first);
        $this->assertModelMissing($second);
        $this->assertSame(1, ServiceItemPrice::count(), 'the other item keeps its price');

        foreach ([$first, $second] as $price) {
            $this->assertSame(1, Activity::where('event', 'deleted')->where('subject_type', $price->getMorphClass())->where('subject_id', $price->id)->count());
        }
        $this->assertSame(1, Activity::where('event', 'deleted')->where('subject_type', $item->getMorphClass())->where('subject_id', $item->id)->count());
    }

    public function test_creating_and_changing_an_item_leaves_audit_rows(): void
    {
        $id = $this->postJson('/api/v1/service-items', $this->payload(['code' => 'AUD-1']))->assertCreated()->json('data.id');
        $this->putJson("/api/v1/service-items/{$id}", ['name' => 'Audited'])->assertOk();

        $this->assertSame(1, Activity::where('subject_id', $id)->where('event', 'created')->count());
        $updated = Activity::where('subject_id', $id)->where('event', 'updated')->firstOrFail();
        $this->assertSame('data', $updated->log_name);
        $this->assertSame('Audited', $updated->attribute_changes['attributes']['name'] ?? null);
    }

    public function test_the_list_filters_by_category_active_flag_search_and_ids(): void
    {
        $visa = $this->category('Visa');
        $transport = $this->category('Transport');
        $a = $this->item(['category_id' => $visa->id, 'code' => 'VISA-ENTRY', 'name' => 'Entry permit']);
        $b = $this->item(['category_id' => $transport->id, 'code' => 'TRN-01', 'name' => 'Launch boat', 'is_active' => false]);
        $c = $this->item(['category_id' => $transport->id, 'code' => 'TRN-02', 'name' => 'Visa courier']);

        $ids = fn (string $query) => collect($this->getJson("/api/v1/service-items{$query}")->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id], $ids(''));
        $this->assertEqualsCanonicalizing([$b->id, $c->id], $ids("?categoryId={$transport->id}"));
        $this->assertEqualsCanonicalizing([$a->id, $c->id], $ids('?activeOnly=1'));
        $this->assertEqualsCanonicalizing([$a->id, $c->id], $ids('?activeOnly=true'));
        $this->assertEqualsCanonicalizing([$a->id], $ids("?activeOnly=1&categoryId={$visa->id}"));
        // Search reads both columns: the code of one, the name of another.
        $this->assertEqualsCanonicalizing([$a->id, $c->id], $ids('?search=visa'));
        $this->assertEqualsCanonicalizing([$b->id], $ids('?search=trn-01'));
        $this->assertEqualsCanonicalizing([$b->id], $ids('?search=launch'));
        // ids returns exactly those rows, active or not.
        $this->assertEqualsCanonicalizing([$b->id, $a->id], $ids("?ids[]={$b->id}&ids[]={$a->id}"));
        $this->assertEqualsCanonicalizing([$b->id, $a->id], $ids("?ids={$b->id},{$a->id}&activeOnly=1"));
    }

    public function test_the_list_is_ordered_by_name_and_each_row_carries_its_category_and_price_count(): void
    {
        $zulu = $this->item(['name' => 'Zulu']);
        $alpha = $this->item(['name' => 'Alpha']);
        $this->price($alpha);
        $this->price($alpha, ['currency' => 'IDR']);

        $rows = $this->getJson('/api/v1/service-items')->assertOk()->json('data');

        $this->assertSame([$alpha->id, $zulu->id], array_column($rows, 'id'));
        $this->assertSame(2, $rows[0]['prices_count']);
        $this->assertSame(0, $rows[1]['prices_count']);
        $this->assertSame(['id' => $alpha->category_id, 'name' => 'Agency Services'], $rows[0]['category']);
    }

    public function test_paging_keeps_the_paginator_shape_and_no_paging_keeps_the_plain_one(): void
    {
        foreach (['A', 'B', 'C'] as $name) {
            $this->item(['name' => $name]);
        }

        $plain = $this->getJson('/api/v1/service-items')->assertOk();
        $plain->assertJsonCount(3, 'data')->assertJsonMissingPath('current_page')->assertJsonMissingPath('total');

        $page = $this->getJson('/api/v1/service-items?perPage=2&page=2')->assertOk()
            ->assertJsonPath('current_page', 2)->assertJsonPath('per_page', 2)->assertJsonPath('total', 3);
        $this->assertCount(1, $page->json('data'));
        $this->assertSame('C', $page->json('data.0.name'));
    }

    public function test_malformed_filters_are_a_422_not_an_error(): void
    {
        $this->getJson('/api/v1/service-items?search[]=x')->assertUnprocessable()->assertJsonValidationErrors(['search']);
        $this->getJson('/api/v1/service-items?categoryId=abc')->assertUnprocessable()->assertJsonValidationErrors(['categoryId']);
        $this->getJson('/api/v1/service-items?categoryId[]=abc')->assertUnprocessable()->assertJsonValidationErrors(['categoryId']);
        $this->getJson('/api/v1/service-items?search='.str_repeat('x', 300))->assertUnprocessable()->assertJsonValidationErrors(['search']);
    }

    public function test_a_malformed_id_in_the_ids_filter_is_ignored(): void
    {
        $item = $this->item();

        $this->getJson("/api/v1/service-items?ids[]=abc&ids[]={$item->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/service-items?ids[]=abc')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_ops_can_read_but_not_write_the_catalog(): void
    {
        $item = $this->item();
        $this->actAs('Ops');

        $this->getJson('/api/v1/service-items')->assertOk();
        $this->postJson('/api/v1/service-items', $this->payload())->assertForbidden();
        $this->putJson("/api/v1/service-items/{$item->id}", ['name' => 'X'])->assertForbidden();
        $this->deleteJson("/api/v1/service-items/{$item->id}")->assertForbidden();
    }
}
