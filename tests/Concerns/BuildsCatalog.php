<?php

namespace Tests\Concerns;

use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/** Rows the service-catalog tests start from, written straight to the models (no HTTP, no audit assertions). */
trait BuildsCatalog
{
    protected function actAs(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true]);
        Passport::actingAs($user);

        return $user;
    }

    protected function category(string $name = 'Agency Services'): InvoiceLineCategory
    {
        return InvoiceLineCategory::firstOrCreate(['name' => $name]);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function item(array $attributes = []): ServiceItem
    {
        return ServiceItem::create(array_merge([
            'category_id' => $this->category()->id,
            'code' => 'SVC-'.Str::upper(Str::random(6)),
            'name' => 'Service '.Str::random(5),
            'pricing_type' => 'fixed_unit',
            'unit' => 'per crew',
            'is_active' => true,
        ], $attributes));
    }

    /** @param  array<string, mixed>  $attributes */
    protected function costPlusItem(array $attributes = []): ServiceItem
    {
        return $this->item(array_merge(['pricing_type' => 'cost_plus_percent', 'unit' => null, 'default_fee_pct' => '12.50'], $attributes));
    }

    /** @param  array<string, mixed>  $attributes */
    protected function price(ServiceItem $item, array $attributes = []): ServiceItemPrice
    {
        $defaults = ['service_item_id' => $item->id, 'currency' => 'USD', 'valid_from' => '2026-01-01'];

        if ($item->pricing_type->value === 'cost_plus_percent') {
            $defaults['fee_pct'] = '10.00';
        } else {
            $defaults['unit_price'] = '100.00';
        }

        return ServiceItemPrice::create(array_merge($defaults, $attributes));
    }

    protected function client(string $name): Client
    {
        return Client::create(['name' => $name]);
    }

    /** A job order for `$client` (null = no principal on it) in `$currency`. */
    protected function jobOrderFor(?Client $client, string $currency = 'USD'): JobOrder
    {
        $vessel = AgencyVessel::firstOrCreate(['name' => 'MV CATALOG']);

        return JobOrder::create([
            'agency_vessel_id' => $vessel->id,
            'vessel_name' => $vessel->name,
            'owner_id' => $client?->id,
            'owner_name' => $client?->name,
            'status' => 'ongoing',
            'currency' => $currency,
        ]);
    }
}
