<?php

namespace App\Support;

use GeoIp2\Database\Reader;
use Throwable;

/**
 * ============================================================================
 * Class GeoLocator
 * ============================================================================
 * Deskripsi: Resolusi perkiraan lokasi alamat IP untuk daftar sesi aktif secara
 *            100% offline (tanpa panggilan API eksternal).
 *
 * ALUR KERJA (OFFLINE GEOIP FLOW):
 * 1. Alamat IP tidak valid mengembalikan `null`.
 * 2. Alamat private, loopback, atau link-local mengembalikan `'internal'`.
 * 3. Alamat publik dicari hanya pada database lokal MaxMind `.mmdb` bila
 *    paket `geoip2/geoip2` dan `GEOIP_DATABASE_PATH` tersedia; selain itu `null`.
 * ============================================================================
 */
final class GeoLocator
{
    // ============================================================================
    // 1. RESOLUSI LOKASI PUBLIK (PUBLIC API)
    // ============================================================================

    /**
     * Menentukan label lokasi offline dari alamat IP klien.
     *
     * @param  string|null  $ip  Alamat IPv4/IPv6 klien
     * @return string|null `'internal'`, `'City, Country'`, atau `null`
     */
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

    // ============================================================================
    // 2. HELPER DETEKSI JARINGAN & MMDB (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memeriksa apakah IP termasuk rentang private, loopback, atau reserved.
     *
     * @param  string  $ip  Alamat IP valid
     * @return bool True jika alamat internal/private
     */
    private static function isInternal(string $ip): bool
    {
        // FILTER_FLAG_NO_PRIV_RANGE + NO_RES_RANGE reject 10/8, 172.16/12, 192.168/16, 127/8, 169.254/16, ::1, fc00::/7, fe80::/10.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * Mencari nama kota dan negara dari berkas `.mmdb` lokal tanpa jaringan eksternal.
     *
     * @param  string  $ip  Alamat IP publik valid
     * @return string|null Nama kota/negara atau `null` bila database tidak tersedia
     */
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
