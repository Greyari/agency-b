<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /** Databases the suite must never migrate:fresh: the demo copy on postgres-lokal and production. */
    private const PROTECTED_DATABASES = ['agency', 'db_agency'];

    protected function setUp(): void
    {
        // Before parent::setUp(): RefreshDatabase wipes the database in setUpTraits(), right after the application
        // boots. This stops a protected name in the environment before anything boots; refreshApplication(), the last
        // point before setUpTraits(), checks what is really used.
        $database = (string) getenv('DB_DATABASE');

        if (in_array($database, self::PROTECTED_DATABASES, true) || (string) getenv('DB_URL') !== '') {
            $this->fail("Refusing to run the test suite against DB_DATABASE={$database} or a DB_URL: it would be wiped.");
        }

        parent::setUp();

        // Agency is self-contained: no test should reach the network.
        Http::preventStrayRequests();
    }

    /**
     * The environment is not always what the application uses: without this repo's phpunit.xml, .env fills DB_*
     * while the application boots, and a cached config ignores the environment altogether. So the connection the
     * booted application would use is checked too, here, before setUpTraits() hands it to RefreshDatabase.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $name = $this->app['config']->get('database.default');
        $connection = (array) $this->app['config']->get("database.connections.{$name}");
        $database = (string) ($connection['database'] ?? '');

        // A URL can name any database, and an empty name makes PostgreSQL fall back to the one named after the user.
        if (in_array(basename($database), self::PROTECTED_DATABASES, true)
            || (string) ($connection['url'] ?? '') !== ''
            || ($database === '' && ($connection['driver'] ?? null) !== 'sqlite')) {
            $this->fail("Refusing to run the test suite against connection {$name} (database '{$database}', or a URL): it would be wiped. Check for a config cache or a run without phpunit.xml: either can differ from DB_* in the environment.");
        }
    }
}
