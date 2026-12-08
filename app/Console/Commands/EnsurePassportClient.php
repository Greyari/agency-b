<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * ============================================================================
 * Class EnsurePassportClient
 * ============================================================================
 * Deskripsi: Perintah Artisan idempoten (`agency:ensure-passport-client`) untuk
 *            memastikan OAuth2 password-grant client Passport terdaftar dengan ID
 *            UUID dan secret terhash bcrypt sesuai environment (`PASSPORT_PASSWORD_CLIENT_*`).
 *
 * ALUR KERJA (BOOT PROVISIONING FLOW):
 * 1. Validasi `PASSPORT_PASSWORD_CLIENT_ID` (wajib UUID) dan `_SECRET` tidak kosong.
 * 2. Jika belum ada baris pada `oauth_clients`, sisipkan client baru dengan secret ter-hash.
 * 3. Jika sudah ada, perbarui atribut dan hash ulang secret hanya bila belum berformat bcrypt
 *    atau tidak cocok (menghindari penulisan ulang berulang setiap boot).
 * ============================================================================
 */
class EnsurePassportClient extends Command
{
    // ============================================================================
    // 1. KONFIGURASI SIGNATURE (SIGNATURE)
    // ============================================================================

    /** @var string */
    protected $signature = 'agency:ensure-passport-client';

    /** @var string */
    protected $description = 'Create or align the Passport password-grant client from PASSPORT_PASSWORD_CLIENT_ID and _SECRET';

    // ============================================================================
    // 2. EKSEKUSI PERINTAH (COMMAND HANDLER)
    // ============================================================================

    /**
     * Membuat atau menyelaraskan password-grant client Passport di tabel `oauth_clients`.
     *
     * @return int Kode keluar Artisan (`SUCCESS` atau `FAILURE`)
     */
    public function handle(): int
    {
        // [Tahap 1] Baca dan validasi kredensial client dari konfigurasi environment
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

        // [Tahap 2] Susun atribut standar password-grant + refresh_token client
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

        // [Tahap 3] Insert baru jika belum ada (secret wajib di-hash karena Passport 13 mengecek via Hash::check)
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

        // [Tahap 4] Selaraskan client lama; cek Hash::isHashed() terlebih dahulu sebelum Hash::check()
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
