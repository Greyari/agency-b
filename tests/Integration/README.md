# Integration suite (PostgreSQL only)

Proves what SQLite cannot: row locks, PostgreSQL constraint names, type errors SQLite forgives.
Not part of the default run (`phpunit.xml` → `defaultTestSuite`). Never point it at `agency` or
`db_agency`: the suite wipes its database. `tests/TestCase.php` refuses both names, a database URL
and a non-SQLite connection without a database name, in the environment before the application
boots and again in the connection the booted application would use (a config cache ignores the
environment; without `phpunit.xml`, `.env` fills any DB_* the environment leaves unset), before
RefreshDatabase runs.

    docker exec postgres-lokal psql -U postgres -c "CREATE DATABASE agency_b3_test"
    DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=agency_b3_test \
      DB_USERNAME=postgres DB_PASSWORD=... DB_URL= INTEGRATION_REQUIRE_PG=1 composer test:integration

CI runs it against a `postgres:18` service (`.github/workflows/quality.yml`, job `integration`).
