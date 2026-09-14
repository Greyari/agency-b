<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * GET /api/v1/health is what the deploy workflow polls through the Static Web Apps origin.
 * It must prove the database answers, name the build, stay public, and say nothing about why
 * a database connection failed.
 */
class HealthEndpointTest extends TestCase
{
    public function test_it_reports_ok_and_the_build_without_authentication(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'build' => 'test-build']);
    }

    public function test_it_answers_503_without_details_when_the_database_is_unreachable(): void
    {
        DB::shouldReceive('select')->once()->andThrow(new RuntimeException('could not connect to server'));

        $response = $this->getJson('/api/v1/health');

        $response->assertStatus(503)
            ->assertExactJson(['status' => 'database-unavailable', 'build' => 'test-build']);

        $this->assertStringNotContainsString('could not connect', $response->getContent());
    }
}
