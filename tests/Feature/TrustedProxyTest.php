<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The forwarded headers behind App Service and the Static Web Apps linked backend. The login
 * throttle needs the real client address or it becomes one bucket for every user, and
 * X-Forwarded-Proto decides whether server-built URLs come out https.
 *
 * The suite runs with TRUSTED_PROXIES=* (phpunit.xml), matching Azure, where the app cannot
 * be reached except through the proxy.
 */
class TrustedProxyTest extends TestCase
{
    public function test_client_ip_comes_from_the_forwarded_header(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->get('/up', ['X-Forwarded-For' => '203.0.113.7'])
            ->assertOk();

        $this->assertSame('203.0.113.7', request()->ip());
    }

    public function test_forwarded_proto_and_host_shape_server_built_urls(): void
    {
        $this->get('/up', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'agency.example.com'])
            ->assertOk();

        $this->assertTrue(request()->isSecure());
        $this->assertStringStartsWith('https://agency.example.com/', url('/api/v1/health'));
    }
}
