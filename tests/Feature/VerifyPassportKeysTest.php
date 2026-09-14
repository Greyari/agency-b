<?php

namespace Tests\Feature;

use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * passport:verify-keys is the entrypoint's gate against a container that boots green and then
 * fails every login.
 */
class VerifyPassportKeysTest extends TestCase
{
    public function test_it_refuses_when_only_one_key_is_supplied(): void
    {
        config([
            'passport.private_key' => "-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----",
            'passport.public_key' => null,
        ]);

        $this->artisan('passport:verify-keys')->assertFailed();
    }

    public function test_it_refuses_keys_that_do_not_parse(): void
    {
        config(['passport.private_key' => 'not a key', 'passport.public_key' => 'not a key either']);

        $this->artisan('passport:verify-keys')->assertFailed();
    }

    public function test_it_accepts_a_matching_key_pair_supplied_through_the_environment(): void
    {
        if (! is_file(Passport::keyPath('oauth-private.key'))) {
            $this->markTestSkipped('No Passport key pair on disk; run php artisan passport:keys.');
        }

        // Through config, the way Azure supplies the keys. Pointing the command at the files
        // instead would also test their ownership: on a CI runner a www-data user exists and
        // cannot read the runner's mode-600 keys, which the command rightly refuses.
        config([
            'passport.private_key' => file_get_contents(Passport::keyPath('oauth-private.key')),
            'passport.public_key' => file_get_contents(Passport::keyPath('oauth-public.key')),
        ]);

        $this->artisan('passport:verify-keys')->assertSuccessful();
    }
}
