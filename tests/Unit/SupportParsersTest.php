<?php

namespace Tests\Unit;

use App\Support\GeoLocator;
use App\Support\UserAgentParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupportParsersTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function userAgents(): array
    {
        return [
            'chrome on windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36', 'Chrome 130', 'Windows'],
            'edge on windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 Edg/130.0.2849.46', 'Edge 130', 'Windows'],
            'firefox on linux' => ['Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:131.0) Gecko/20100101 Firefox/131.0', 'Firefox 131', 'Linux'],
            'safari on mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Safari/605.1.15', 'Safari 17', 'macOS'],
            'safari on iphone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Mobile/15E148 Safari/604.1', 'Safari 17', 'iOS'],
            'chrome on android' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36', 'Chrome 130', 'Android'],
            'headless chrome' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/130.0.6723.31 Safari/537.36', 'Chrome 130', 'Windows'],
            'opera' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 OPR/115.0.0.0', 'Opera 115', 'Windows'],
            'curl' => ['curl/8.5.0', 'curl 8', 'Unknown'],
            'empty' => ['', 'Unknown', 'Unknown'],
        ];
    }

    #[DataProvider('userAgents')]
    public function test_it_names_the_browser_and_the_platform(string $ua, string $browser, string $platform): void
    {
        $parsed = UserAgentParser::parse($ua);

        $this->assertSame($browser, $parsed['browser']);
        $this->assertSame($platform, $parsed['platform']);
    }

    /** @return array<string, array{0: ?string, 1: ?string}> */
    public static function addresses(): array
    {
        return [
            'loopback' => ['127.0.0.1', 'internal'],
            'rfc1918 10/8' => ['10.1.2.3', 'internal'],
            'rfc1918 172.16/12' => ['172.20.0.5', 'internal'],
            'rfc1918 192.168/16' => ['192.168.1.20', 'internal'],
            'link local' => ['169.254.10.10', 'internal'],
            'ipv6 loopback' => ['::1', 'internal'],
            'ipv6 unique local' => ['fd12:3456:789a::1', 'internal'],
            'public address, no geoip database' => ['8.8.8.8', null],
            'public ipv6, no geoip database' => ['2001:4860:4860::8888', null],
            'garbage' => ['not-an-ip', null],
            'null' => [null, null],
        ];
    }

    #[DataProvider('addresses')]
    public function test_location_is_internal_for_private_ranges_and_unknown_without_a_database(?string $ip, ?string $expected): void
    {
        $this->assertSame($expected, GeoLocator::locate($ip));
    }
}
