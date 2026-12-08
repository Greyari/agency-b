<?php

namespace App\Support;

/**
 * ============================================================================
 * Class UserAgentParser
 * ============================================================================
 * Deskripsi: Parser User-Agent ringan tanpa dependensi eksternal untuk
 *            menampilkan browser + versi mayor serta sistem operasi pada
 *            layar daftar sesi aktif pengguna.
 *
 * ALUR KERJA (USER-AGENT PARSING):
 * 1. `browser()`  : Menguji token lebih spesifik terlebih dahulu (Edge -> Opera ->
 *    Firefox -> Chrome -> Safari -> curl) karena UA Edge/Chrome saling tumpang tindih.
 * 2. `platform()` : Menguji iOS sebelum macOS dan Android sebelum Linux.
 * ============================================================================
 */
final class UserAgentParser
{
    // ============================================================================
    // 1. PARSER PUBLIK (PUBLIC API)
    // ============================================================================

    /**
     * Mengurai string User-Agent menjadi nama browser dan platform OS.
     *
     * @param  string|null  $userAgent  Header User-Agent HTTP
     * @return array{browser: string, platform: string} Pasangan label browser dan OS
     */
    public static function parse(?string $userAgent): array
    {
        $ua = (string) $userAgent;

        return ['browser' => self::browser($ua), 'platform' => self::platform($ua)];
    }

    // ============================================================================
    // 2. HELPER DETEKSI BROWSER & PLATFORM (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Mendeteksi nama browser dan versi mayor berdasarkan prioritas spesifisitas.
     *
     * @param  string  $ua  String User-Agent
     * @return string Nama browser + versi (atau `'Unknown'`)
     */
    private static function browser(string $ua): string
    {
        // [token that identifies it, regex capturing the version]
        $known = [
            ['Edge', '/\bEdg(?:e|A|iOS)?\/(\d+)/'],
            ['Opera', '/\b(?:OPR|Opera)\/(\d+)/'],
            ['Firefox', '/\b(?:Firefox|FxiOS)\/(\d+)/'],
            // Headless Chrome (automated tests, some monitoring) says HeadlessChrome/130: still Chrome.
            ['Chrome', '/(?:\b|Headless)(?:Chrome|CriOS)\/(\d+)/'],
            ['Safari', '/\bVersion\/(\d+)[\d.]*.*Safari\//'],
            ['curl', '/^curl\/(\d+)/'],
        ];

        foreach ($known as [$name, $pattern]) {
            if (preg_match($pattern, $ua, $m)) {
                return $name.' '.$m[1];
            }
        }

        return 'Unknown';
    }

    /**
     * Mendeteksi sistem operasi dari string User-Agent.
     *
     * @param  string  $ua  String User-Agent
     * @return string Nama OS (`iOS`, `Android`, `Windows`, `macOS`, `ChromeOS`, `Linux`, `Unknown`)
     */
    private static function platform(string $ua): string
    {
        // iOS before macOS: an iPhone UA contains "like Mac OS X". Android before Linux.
        return match (true) {
            (bool) preg_match('/iPhone|iPad|iPod/', $ua) => 'iOS',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Macintosh'), str_contains($ua, 'Mac OS X') => 'macOS',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Linux'), str_contains($ua, 'X11') => 'Linux',
            default => 'Unknown',
        };
    }
}
