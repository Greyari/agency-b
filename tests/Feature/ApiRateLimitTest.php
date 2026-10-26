<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ApiRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_default_is_sixty_a_minute(): void
    {
        $this->assertSame(60, config('agency.api_rate_limit_per_minute'));
    }

    public function test_the_configured_limit_is_enforced_per_user_and_answers_429(): void
    {
        config(['agency.api_rate_limit_per_minute' => 3]);
        RateLimiter::clear('api');
        $first = User::factory()->create(['role' => 'Admin']);
        $second = User::factory()->create(['role' => 'Admin']);

        Passport::actingAs($first);
        foreach (range(1, 3) as $_) {
            $this->getJson('/api/v1/auth/me')->assertOk();
        }
        $this->getJson('/api/v1/auth/me')->assertStatus(429);

        // The bucket belongs to the user, not to the address: someone else is not locked out.
        Passport::actingAs($second);
        $this->getJson('/api/v1/auth/me')->assertOk();
    }
}
