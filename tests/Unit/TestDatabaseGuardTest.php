<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The base test case must refuse the demo and production database names before RefreshDatabase gets to them: in
 * the environment BEFORE the application boots, and in the connection the booted application would use before any
 * trait runs. RefreshDatabase runs migrate:fresh in setUpTraits(), right after the application boots, so a check
 * after parent::setUp() would come too late;
 * the last test pins that order with a probe that really uses RefreshDatabase.
 */
final class TestDatabaseGuardTest extends TestCase
{
    /** @return array<string, array{0: array<string, string>}> */
    public static function environments(): array
    {
        return [
            'the demo database' => [['DB_DATABASE' => 'agency']],
            'production' => [['DB_DATABASE' => 'db_agency']],
            'a database URL' => [['DB_URL' => 'pgsql://probe.invalid/agency_test']],
        ];
    }

    /** @param  array<string, string>  $environment */
    #[DataProvider('environments')]
    public function test_the_base_test_case_refuses_a_protected_environment_before_booting(array $environment): void
    {
        $before = [];

        foreach ($environment as $name => $value) {
            $before[$name] = getenv($name);
            putenv("{$name}={$value}");
        }

        try {
            $probe = new class('probe') extends \Tests\TestCase
            {
                public function boot(): void
                {
                    $this->setUp();
                }
            };
            $probe->boot();
            $this->fail('The guard let the protected environment through.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('Refusing to run the test suite', $e->getMessage());
        } finally {
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function effectiveConnections(): array
    {
        // A .invalid host never resolves: nothing here can reach a server, even if the guard let it through.
        $pgsql = ['driver' => 'pgsql', 'host' => 'probe.invalid', 'database' => 'agency_test', 'url' => null];

        return [
            'the demo database' => [['database' => 'agency'] + $pgsql],
            'production as a file path' => [['driver' => 'sqlite', 'database' => '/srv/agency/db_agency'] + $pgsql],
            'a database URL' => [['url' => 'pgsql://probe.invalid/agency_test'] + $pgsql],
            'PostgreSQL without a database name' => [['database' => ''] + $pgsql],
        ];
    }

    /**
     * The environment is not always what the application uses: without this repo's phpunit.xml, .env fills DB_*
     * while the application boots, and a cached config ignores the environment altogether. So the guard must also
     * refuse the connection the booted application would really use, before RefreshDatabase gets to it.
     *
     * @param  array<string, mixed>  $connection
     */
    #[DataProvider('effectiveConnections')]
    public function test_the_base_test_case_refuses_the_connection_the_booted_application_would_use(array $connection): void
    {
        $probe = new class('probe') extends \Tests\TestCase
        {
            /** @var array<string, mixed> */
            public array $connection = [];

            public function createApplication()
            {
                $app = parent::createApplication();
                $app['config']->set(['database.default' => 'probe', 'database.connections.probe' => $this->connection]);

                return $app;
            }

            public function boot(): void
            {
                $this->setUp();
            }

            public function shutdown(): void
            {
                $this->tearDown();
            }
        };
        $probe->connection = $connection;

        try {
            $probe->boot();
            $this->fail('The guard let the effective connection through.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('Refusing to run the test suite', $e->getMessage());
        } finally {
            $probe->shutdown();
        }
    }

    /**
     * Where the guard runs matters as much as what it checks: RefreshDatabase runs migrate:fresh in setUpTraits(),
     * right after the application boots, so a guard that moved to setUp() after parent::setUp() would refuse it only
     * after wiping it, with every other test here still green. This probe really uses RefreshDatabase against a
     * SQLite file named like the demo database, so the proof is that nothing was written to it.
     */
    public function test_the_guard_refuses_before_refresh_database_touches_the_connection(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'agency-guard-'.bin2hex(random_bytes(6));
        $file = $directory.DIRECTORY_SEPARATOR.'agency';
        mkdir($directory);

        $probe = new class('probe') extends \Tests\TestCase
        {
            use RefreshDatabase;

            public string $file = '';

            public function createApplication()
            {
                $app = parent::createApplication();
                $app['config']->set([
                    'database.default' => 'probe',
                    'database.connections.probe' => ['driver' => 'sqlite', 'database' => $this->file, 'url' => null, 'prefix' => '', 'foreign_key_constraints' => true],
                ]);

                return $app;
            }

            public function boot(): void
            {
                $this->setUp();
            }

            public function shutdown(): void
            {
                $this->tearDown();
            }
        };
        $probe->file = $file;

        try {
            try {
                $probe->boot();
                $this->fail('The guard let the connection through before RefreshDatabase.');
            } catch (AssertionFailedError $e) {
                $this->assertStringContainsString('Refusing to run the test suite', $e->getMessage());
            } finally {
                $probe->shutdown();
            }

            // Release the PDO handle first: Windows will not let a cleanup delete an open file.
            gc_collect_cycles();
            clearstatcache();
            $this->assertTrue(
                ! file_exists($file) || filesize($file) === 0,
                'RefreshDatabase ran against the protected database before the guard refused it ('.(file_exists($file) ? filesize($file) : 0).' bytes written).',
            );
        } finally {
            foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
                @unlink($path);
            }
            @rmdir($directory);
        }
    }
}
