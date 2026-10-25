<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;

/**
 * Real sign-ins for tests that care about tokens and sessions: the login endpoint mints Passport tokens through
 * the password grant, exactly as in production. (Passport::actingAs() fakes a token and creates no session.)
 *
 * Needs oauth-private/public keys in storage/ (CI runs `passport:keys`).
 */
trait SignsInThroughPassport
{
    protected const TEST_PASSWORD = 'Str0ngPassw0rd!';

    protected function preparePassportClient(): void
    {
        config([
            'services.passport.password_client_id' => '0199aaaa-0000-7000-8000-0000000000aa',
            'services.passport.password_client_secret' => 'test-client-secret',
        ]);

        Artisan::call('agency:ensure-passport-client');
    }

    protected function makeUser(string $role = 'Ops', array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'is_active' => true,
            'password' => self::TEST_PASSWORD,
        ], $attributes));
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $server
     */
    protected function signIn(User|string $user, array $headers = [], array $server = [], string $password = self::TEST_PASSWORD): TestResponse
    {
        $email = $user instanceof User ? $user->email : $user;

        return $this->withHeaders($headers)->withServerVariables($server)
            ->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
    }

    /** @return array{accessToken: string, refreshToken: string} */
    protected function tokensFor(User $user, array $headers = [], array $server = []): array
    {
        $body = $this->signIn($user, $headers, $server)->assertOk()->json();

        return ['accessToken' => $body['accessToken'], 'refreshToken' => $body['refreshToken']];
    }

    /** A request carrying a specific bearer token, with no leftover authenticated user from earlier calls. */
    protected function asToken(string $accessToken): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$accessToken]);
    }
}
