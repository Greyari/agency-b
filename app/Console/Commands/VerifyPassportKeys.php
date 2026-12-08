<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Passport\Passport;

/**
 * ============================================================================
 * Class VerifyPassportKeys
 * ============================================================================
 * Deskripsi: Boot gate (`passport:verify-keys`) untuk memverifikasi pasangan
 *            kunci penandatangan JWT Laravel Passport (baik dari environment
 *            `PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY` maupun berkas
 *            `storage/oauth-*.key` termasuk izin baca user `www-data`).
 *
 * ALUR KERJA (BOOT VERIFICATION FLOW):
 * 1. Pastikan pasangan key env diset keduanya atau dikosongkan keduanya.
 * 2. Jika env kosong, periksa eksistensi dan izin baca `www-data` atas file key.
 * 3. Parse private key & public key menggunakan OpenSSL.
 * 4. Lakukan uji sign/verify round-trip SHA-256 untuk memastikan keduanya berpasangan.
 * ============================================================================
 */
class VerifyPassportKeys extends Command
{
    // ============================================================================
    // 1. KONFIGURASI SIGNATURE (SIGNATURE)
    // ============================================================================

    /** @var string */
    protected $signature = 'passport:verify-keys';

    /** @var string */
    protected $description = 'Verify that the Passport signing keys resolve and form a matching pair';

    // ============================================================================
    // 2. EKSEKUSI PERINTAH (COMMAND HANDLER)
    // ============================================================================

    /**
     * Memverifikasi keterbacaan, validitas PEM, dan kecocokan pasangan kunci Passport.
     *
     * @return int Kode keluar Artisan (`SUCCESS` atau `FAILURE`)
     */
    public function handle(): int
    {
        // [Tahap 1] Baca kunci dari config env (konversi literal \n pada setting satu baris)
        // Mirrors PassportServiceProvider::makeCryptKey(): a single-line app setting may carry
        // a literal \n where the PEM has newlines.
        $private = str_replace('\\n', "\n", (string) config('passport.private_key'));
        $public = str_replace('\\n', "\n", (string) config('passport.public_key'));

        if (($private === '') !== ($public === '')) {
            $this->error('Only one of PASSPORT_PRIVATE_KEY / PASSPORT_PUBLIC_KEY is set.');
            $this->line('Passport would silently fall back to storage/oauth-*.key. Set both or neither.');

            return self::FAILURE;
        }

        // [Tahap 2] Fallback ke berkas storage/oauth-*.key dan cek izin baca www-data
        $source = 'env';

        if ($private === '') {
            $source = 'file';

            $privatePath = Passport::keyPath('oauth-private.key');
            $publicPath = Passport::keyPath('oauth-public.key');

            foreach ([$privatePath, $publicPath] as $path) {
                if (! is_file($path)) {
                    $this->error("Passport key not found: {$path}");
                    $this->line('Supply PASSPORT_PRIVATE_KEY and PASSPORT_PUBLIC_KEY, or run `php artisan passport:keys` for local development.');

                    return self::FAILURE;
                }

                if (! $this->readableByWebUser($path)) {
                    $this->error("Passport key exists but www-data cannot read it: {$path}");
                    $this->line('php-fpm runs as www-data; that root can read the file does not help.');

                    return self::FAILURE;
                }
            }

            $private = (string) file_get_contents($privatePath);
            $public = (string) file_get_contents($publicPath);
        }

        // [Tahap 3] Parse kedua kunci menggunakan OpenSSL
        $privateKey = openssl_pkey_get_private($private);

        if ($privateKey === false) {
            $this->error("The Passport private key does not parse (source: {$source}).");
            $this->line('In a single-line app setting, newlines must be written as \\n.');

            return self::FAILURE;
        }

        $publicKey = openssl_pkey_get_public($public);

        if ($publicKey === false) {
            $this->error("The Passport public key does not parse (source: {$source}).");

            return self::FAILURE;
        }

        // [Tahap 4] Uji sign/verify round-trip untuk membuktikan kedua kunci sepasang
        // Sign/verify round trip: two keys that each parse can still come from different pairs.
        // Tokens would then be signed and rejected on the very next request, which reads as a
        // random storm of 401s.
        $probe = 'passport-key-selftest';

        if (! openssl_sign($probe, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            $this->error('Signing with the Passport private key failed.');

            return self::FAILURE;
        }

        if (openssl_verify($probe, $signature, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            $this->error('The Passport private and public keys are not a pair.');

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Passport keys OK (source: %s, fingerprint: %s).',
            $source,
            $this->fingerprint($publicKey),
        ));

        return self::SUCCESS;
    }

    // ============================================================================
    // 3. HELPER IZIN BERKAS & FINGERPRINT (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memeriksa apakah user `www-data` dapat membaca berkas kunci berdasarkan mode dan kepemilikan,
     * karena perintah ini berjalan sebagai root di entrypoint container.
     *
     * @param  string  $path  Path absolut berkas kunci
     * @return bool True jika dapat dibaca oleh `www-data`
     */
    private function readableByWebUser(string $path): bool
    {
        if (! function_exists('posix_getpwnam')) {
            return is_readable($path);
        }

        $user = posix_getpwnam('www-data');

        if ($user === false) {
            return is_readable($path);
        }

        $stat = @stat($path);

        if ($stat === false) {
            return false;
        }

        $mode = $stat['mode'];

        if ($stat['uid'] === $user['uid']) {
            return (bool) ($mode & 0400);
        }

        if ($stat['gid'] === $user['gid']) {
            return (bool) ($mode & 0040);
        }

        return (bool) ($mode & 0004);
    }

    /**
     * Menghasilkan penanda singkat non-rahasia (16 char SHA-256) dari public key untuk log boot.
     *
     * @param  mixed  $publicKey  Resource/OpenSSLAsymmetricKey public key
     * @return string Potongan hash fingerprint
     */
    private function fingerprint(mixed $publicKey): string
    {
        $details = openssl_pkey_get_details($publicKey);

        $normalised = is_array($details) && isset($details['key']) ? (string) $details['key'] : 'unknown';

        return substr(hash('sha256', $normalised), 0, 16);
    }
}
