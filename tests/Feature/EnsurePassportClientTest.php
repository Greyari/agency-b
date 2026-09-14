<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * agency:ensure-passport-client runs on every container boot. Each case below is a way the
 * first real login on Azure would otherwise fail while /up stays green.
 */
class EnsurePassportClientTest extends TestCase
{
    use RefreshDatabase;

    private const ID = '0199a9d4-1c2b-7e3f-9a41-5d6e7f8a9b0c';

    private const SECRET = 'client-secret-value';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.passport.password_client_id' => self::ID,
            'services.passport.password_client_secret' => self::SECRET,
        ]);
    }

    public function test_it_creates_the_client_with_a_hashed_secret(): void
    {
        $this->artisan('agency:ensure-passport-client')->assertSuccessful();

        $row = DB::table('oauth_clients')->where('id', self::ID)->first();

        $this->assertNotNull($row);
        $this->assertTrue(Hash::isHashed($row->secret), 'The client secret was stored in plain text.');
        $this->assertTrue(Hash::check(self::SECRET, $row->secret));
        $this->assertSame(['password', 'refresh_token'], json_decode($row->grant_types, true));
        $this->assertFalse((bool) $row->revoked);
    }

    public function test_a_second_run_keeps_the_stored_hash_and_adds_no_row(): void
    {
        $this->artisan('agency:ensure-passport-client')->assertSuccessful();
        $first = DB::table('oauth_clients')->where('id', self::ID)->value('secret');

        $this->artisan('agency:ensure-passport-client')->assertSuccessful();

        $this->assertSame($first, DB::table('oauth_clients')->where('id', self::ID)->value('secret'));
        $this->assertSame(1, DB::table('oauth_clients')->count());
    }

    public function test_it_repairs_a_plaintext_secret_instead_of_throwing(): void
    {
        DB::table('oauth_clients')->insert([
            'id' => self::ID,
            'name' => 'legacy',
            'secret' => self::SECRET,
            'provider' => 'users',
            'redirect_uris' => '[]',
            'grant_types' => '["password"]',
            'revoked' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('agency:ensure-passport-client')->assertSuccessful();

        $row = DB::table('oauth_clients')->where('id', self::ID)->first();

        $this->assertTrue(Hash::check(self::SECRET, $row->secret));
        $this->assertFalse((bool) $row->revoked);
    }

    public function test_it_refuses_an_id_that_is_not_a_uuid(): void
    {
        config(['services.passport.password_client_id' => '2']);

        $this->artisan('agency:ensure-passport-client')->assertFailed();

        $this->assertSame(0, DB::table('oauth_clients')->count());
    }

    public function test_it_refuses_a_missing_secret(): void
    {
        config(['services.passport.password_client_secret' => null]);

        $this->artisan('agency:ensure-passport-client')->assertFailed();
    }
}
