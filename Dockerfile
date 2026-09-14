# syntax=docker/dockerfile:1
# INIT-ASL backend image: nginx + php-fpm under supervisor, one container per app.
# Pipeline: developer -> Ubuntu test server (docker compose) -> Azure App Service.

# ---- stage 1: composer dependencies ---------------------------------------------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-scripts --no-autoloader --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts --ignore-platform-reqs

# ---- stage 2: runtime -------------------------------------------------------------
FROM php:8.4-fpm-alpine

RUN apk add --no-cache nginx supervisor postgresql-dev icu-dev libzip-dev libpng-dev \
 && docker-php-ext-configure intl \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql intl zip opcache bcmath pcntl gd \
 && rm -rf /var/cache/apk/*

COPY docker/php.ini          /usr/local/etc/php/conf.d/99-app.ini
COPY docker/nginx.conf       /etc/nginx/http.d/default.conf
COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/entrypoint.sh    /entrypoint.sh
RUN chmod +x /entrypoint.sh

WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app /var/www/html

RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache

# Fail the build if a Passport signing key reaches the image. .dockerignore is the control;
# this proves it still works after someone edits that file. Whoever can pull an image with
# oauth-private.key inside can sign an access token for any user.
RUN if [ -e storage/oauth-private.key ] || [ -e storage/oauth-public.key ]; then \
      echo "FATAL: storage/*.key is in the build context; check .dockerignore" >&2; \
      exit 1; \
    fi

# The commit this image was built from. GET /api/v1/health returns it, which is how the deploy
# workflow tells the new container from the one it replaces. Declared last so a new commit only
# invalidates this layer.
ARG APP_BUILD_SHA=unknown
ENV APP_BUILD_SHA=${APP_BUILD_SHA}

EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=25s \
  CMD wget -qO- http://127.0.0.1:8080/up || exit 1

ENTRYPOINT ["/entrypoint.sh"]
