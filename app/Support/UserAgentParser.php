<?php

namespace App\Support;

/**
 * Just enough User-Agent parsing for a "where am I signed in" list: browser + major version and the OS.
 * No dependency on purpose. Order matters: Edge, Opera and Chrome all say "Chrome", Chrome and Edge both say
 * "Safari", so the more specific token is tested first.
 */
final class UserAgentParser
{
    /** @return array{browser: string, platform: string} */
    public static function parse(?string $userAgent): array
    {
        $ua = (string) $userAgent;

        return ['browser' => self::browser($ua), 'platform' => self::platform($ua)];
    }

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
