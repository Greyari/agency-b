<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

final class ClientBillingFieldsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Passport::actingAs(User::factory()->create(['role' => 'Ops', 'is_active' => true]));
    }

    public function test_a_client_carries_a_default_currency_and_payment_terms(): void
    {
        $id = $this->postJson('/api/v1/clients', ['name' => 'Terms Principal', 'defaultCurrency' => 'SGD', 'paymentTermsDays' => 30])
            ->assertCreated()->json('data.id');
        $this->assertDatabaseHas('clients', ['id' => $id, 'default_currency' => 'SGD', 'payment_terms_days' => 30]);

        // A form that does not send them (an older SPA bundle) keeps them.
        $this->putJson("/api/v1/clients/{$id}", ['name' => 'Terms Principal Ltd'])->assertOk();
        $this->assertDatabaseHas('clients', ['id' => $id, 'default_currency' => 'SGD', 'payment_terms_days' => 30]);

        $this->putJson("/api/v1/clients/{$id}", ['name' => 'Terms Principal Ltd', 'paymentTermsDays' => null])
            ->assertOk()->assertJsonPath('data.payment_terms_days', null);
        $this->assertDatabaseHas('clients', ['id' => $id, 'default_currency' => 'SGD', 'payment_terms_days' => null]);
    }

    public function test_a_new_client_defaults_to_usd_without_terms(): void
    {
        $id = $this->postJson('/api/v1/clients', ['name' => 'Plain Principal'])->assertCreated()->json('data.id');

        $this->assertDatabaseHas('clients', ['id' => $id, 'default_currency' => 'USD', 'payment_terms_days' => null]);
    }

    public function test_billing_fields_are_validated(): void
    {
        $this->postJson('/api/v1/clients', ['name' => 'Euro Principal', 'defaultCurrency' => 'EUR'])
            ->assertUnprocessable()->assertJsonValidationErrors(['default_currency']);
        $this->postJson('/api/v1/clients', ['name' => 'Negative Principal', 'paymentTermsDays' => -1])
            ->assertUnprocessable()->assertJsonValidationErrors(['payment_terms_days']);
        $this->postJson('/api/v1/clients', ['name' => 'Patient Principal', 'paymentTermsDays' => 400])
            ->assertUnprocessable()->assertJsonValidationErrors(['payment_terms_days']);
    }
}
