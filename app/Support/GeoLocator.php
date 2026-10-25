<?php

namespace App\Support;

use GeoIp2\Database\Reader;
use Throwable;

/**
 * Approximate place of an address, strictly offline.
 *
 * - Private, loopback and link-local addresses → 'internal' (the SPA shows "Internal network").
 * - A public address is looked up ONLY in a local MaxMind GeoLite2/GeoIP2 City database, and only when both the
 *   `geoip2/geoip2` package is installed and GEOIP_DATABASE_PATH points at a readable .mmdb file. Neither is
 *   shipped: an address is never sent to an external service (owner rule), so without a database the answer is null
 *   and the SPA shows "Unknown".
 */
final class GeoLocator
{
    public static function locate(?string $ip): ?string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        if (self::isInternal($ip)) {
            return 'internal';
        }

        return self::lookup($ip);
    }

    private static function isInternal(string $ip): bool
    {
        // FILTER_FLAG_NO_PRIV_RANGE + NO_RES_RANGE reject 10/8, 172.16/12, 192.168/16, 127/8, 169.254/16, ::1, fc00::/7, fe80::/10.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private static function lookup(string $ip): ?string
    {
        $database = (string) config('agency.geoip.database');

        if ($database === '' || ! is_readable($database) || ! class_exists(Reader::class)) {
            return null;
        }

        try {
            $record = (new Reader($database))->city($ip);
            $parts = array_filter([$record->city->name, $record->country->name]);

            return $parts === [] ? null : implode(', ', $parts);
        } catch (Throwable) {
            // Address not in the database, or a corrupt file: unknown beats a failed login.
            return null;
        }
    }
}
