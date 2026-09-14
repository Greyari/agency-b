<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Passport\Passport;

/**
 * Boot gate for the Passport signing keys (ported from Safety Training).
 *
 * docker/entrypoint.sh runs this after `config:cache` and before supervisord. The failure it
 * catches is invisible otherwise: /up touches neither Passport nor the database, so a container
 * without a usable signing key passes every health probe while every POST /api/v1/auth/login
 * answers 500. Failing here exits the container under `set -e` instead.
 *
 * Keys arrive as PASSPORT_PRIVATE_KEY / PASSPORT_PUBLIC_KEY (Key Vault references on Azure).
 * Passport falls back to storage/oauth-*.key when those are empty, so both sources are
 * checked, including whether www-data, the user php-fpm runs as, can read the files.
 */
class VerifyPassportKeys extends Command
{
    protected $signature = 'passport:verify-keys';

    protected $description = 'Verify that the Passport signing keys resolve and form a matching pair';

    public function handle(): int
    {
        // Mirrors PassportServiceProvider::makeCryptKey(): a single-line app setting may carry
        // a literal \n where the PEM has newlines.
        $private = str_replace('\\n', "\n", (string) config('passport.private_key'));
        $public = str_replace('\\n', "\n", (string) config('passport.public_key'));

        if (($private === '') !== ($public === '')) {
            $this->error('Only one of PASSPORT_PRIVATE_KEY / PASSPORT_PUBLIC_KEY is set.');
            $this->line('Passport would silently fall back to storage/oauth-*.key. Set both or neither.');

            return self::FAILURE;
        }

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

    /**
     * Whether www-data can read the file. Checked by mode and owner rather than by opening it,
     * because this command runs as root in the entrypoint and root reads what www-data cannot.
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
     * A short, non-secret marker of which key pair is live, safe to print in logs.
     */
    private function fingerprint(mixed $publicKey): string
    {
        $details = openssl_pkey_get_details($publicKey);

        $normalised = is_array($details) && isset($details['key']) ? (string) $details['key'] : 'unknown';

        return substr(hash('sha256', $normalised), 0, 16);
    }
}
