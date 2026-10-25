#!/bin/sh
set -e
cd /var/www/html

# Package manifest and env-dependent caches happen at container start: composer ran with
# --no-scripts at build time, so discovery never ran there, and App Service settings only
# exist at runtime.
php artisan package:discover || true
php artisan config:cache
php artisan route:cache || true
php artisan storage:link || true

# Passport signing keys must resolve BEFORE anything serves traffic. Without this gate the
# failure is silent: /up keeps answering 200 while every login returns 500. Failing here exits
# the container under `set -e`, which is what makes a bad deploy visible.
php artisan passport:verify-keys

# Migrations run from here, not from CI: the database is not reachable from GitHub's runners.
# Safe only while the app runs a single instance (Laravel does not lock the migrations table).
if [ "${RUN_MIGRATIONS:-0}" = "1" ]; then
    php artisan migrate --force
fi

# One-off import of the real PT. AST invoices from Blob agency-invoices/imports/ (see
# DEPLOYMENT.md, "Impor data invoice"). Runs only while IMPORT_CONFIRM is set; remove the
# setting once the data is in. Never stops the app from starting: a failure, a timeout or a
# wrong IMPORT_CONFIRM is logged with [IMPORT-ERROR] and boot carries on. Deliberate
# deviation from D9 (no automatic seeding), approved by the owner 2026-10-25.
if [ -n "${IMPORT_CONFIRM:-}" ]; then
    timeout 60 php artisan agency:import-sample-data --confirm="$IMPORT_CONFIRM" \
        || echo "[IMPORT-ERROR] agency:import-sample-data failed or timed out (exit $?); the app starts anyway."
fi

# The password-grant client, with the id and secret taken from the environment. Without a
# matching oauth_clients row /up stays green and every login fails. Idempotent.
if [ -n "${PASSPORT_PASSWORD_CLIENT_ID:-}" ]; then
    php artisan agency:ensure-passport-client
fi

# Operator accounts. The seeder is create-only, so a re-run never touches an existing
# account, but there is no reason to leave this on after the first boot.
if [ "${RUN_SEED:-0}" = "1" ]; then
    php artisan db:seed --force
fi

exec /usr/bin/supervisord -c /etc/supervisord.conf
