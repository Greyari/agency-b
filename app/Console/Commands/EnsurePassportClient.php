<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Ensures the Passport password-grant client exists with the id and secret the environment
 * already defines (ported from Safety Training).
 *
 * Why not `passport:client --password`: it invents the id and secret and prints them to stdout.
 * On Azure stdout is the Log stream anyone with portal access can read, and the invented values
 * would still have to be copied into Application Settings by hand, so a first boot could never
 * produce an app that accepts a login. AuthController reads PASSPORT_PASSWORD_CLIENT_ID /
 * _SECRET from config, so the values must be known up front.
 *
 * Idempotent: an existing row is brought in line, other clients are never touched.
 */
class EnsurePassportClient extends Command
{
    protected $signature = 'agency:ensure-passport-client';

    protected $description = 'Create or align the Passport password-grant client from PASSPORT_PASSWORD_CLIENT_ID and _SECRET';

    public function handle(): int
    {
        $id = (string) config('services.passport.password_client_id');
        $secret = (string) config('services.passport.password_client_secret');

        if ($id === '' || $secret === '') {
            $this->error('PASSPORT_PASSWORD_CLIENT_ID / PASSPORT_PASSWORD_CLIENT_SECRET is empty.');

            return self::FAILURE;
        }

        // oauth_clients.id is a uuid column, and PostgreSQL rejects anything else with a type
        // error that does not name the column.
        if (! Str::isUuid($id)) {
            $this->error('PASSPORT_PASSWORD_CLIENT_ID must be a UUID.');

            return self::FAILURE;
        }

        $now = now();

        $attributes = [
            'name' => config('app.name').' Password Grant Client',
            'provider' => 'users',
            'redirect_uris' => json_encode([]),
            'grant_types' => json_encode(['password', 'refresh_token']),
            'revoked' => false,
            'updated_at' => $now,
        ];

        $existing = DB::table('oauth_clients')->where('id', $id)->first();

        if ($existing === null) {
            DB::table('oauth_clients')->insert($attributes + [
                'id' => $id,
                // Passport 13 stores client secrets hashed and checks them with Hash::check.
                // The query builder bypasses the model cast that would hash it, so hash here. A
                // plaintext secret makes every login fail with "This password does not use the
                // Bcrypt algorithm" — an error that blames the user's password.
                'secret' => Hash::make($secret),
                'created_at' => $now,
            ]);
            $this->info('Password-grant client created.');

            return self::SUCCESS;
        }

        // Rewrite the secret only when the stored one does not match: bcrypt is salted, so a
        // rewrite on every boot would change the stored value for no reason.
        //
        // isHashed() FIRST: Hash::check() throws, rather than returning false, when the stored
        // value is not a bcrypt hash. A legacy plaintext row is exactly what this command exists
        // to repair, and check() on it would kill the container under `set -e`.
        $stored = (string) $existing->secret;

        if (! Hash::isHashed($stored) || ! Hash::check($secret, $stored)) {
            $attributes['secret'] = Hash::make($secret);
        }

        DB::table('oauth_clients')->where('id', $id)->update($attributes);
        $this->info('Password-grant client already existed; aligned.');

        return self::SUCCESS;
    }
}
