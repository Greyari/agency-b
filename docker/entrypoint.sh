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
