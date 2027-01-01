ARG PHP_VERSION=8.5
FROM php:${PHP_VERSION}-cli-alpine

COPY --from=ghcr.io/php/pie:1-bin /pie /usr/local/bin/pie
COPY --from=ghcr.io/roadrunner-server/roadrunner:3.5.1 /usr/bin/rr /usr/local/bin/rr

# pcov 1.0.12 does not compile on PHP 8.6.
RUN apk add --no-cache libpq oniguruma \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers oniguruma-dev postgresql-dev \
    && docker-php-ext-install pcntl pdo_mysql pdo_pgsql sockets \
    && { php -m | grep -qx mbstring || docker-php-ext-install mbstring; } \
    && { [ "$(php -r 'echo PHP_VERSION_ID < 80600;')" != 1 ] || pie install pecl/pcov; } \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_CACHE_DIR=/app/.cache/composer
WORKDIR /app
