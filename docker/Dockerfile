ARG PHP_VERSION=8.5
FROM php:${PHP_VERSION}-cli-alpine AS base

COPY --from=ghcr.io/roadrunner-server/roadrunner:3.5.1 /usr/bin/rr /usr/local/bin/rr

RUN apk add --no-cache libpq oniguruma \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers oniguruma-dev postgresql-dev \
    && docker-php-ext-install pcntl pdo_mysql pdo_pgsql sockets \
    && { php -m | grep -qx mbstring || docker-php-ext-install mbstring; } \
    && apk del .build-deps

WORKDIR /app

# The tools. The sources are mounted.
FROM base AS dev

COPY --from=ghcr.io/php/pie:1-bin /pie /usr/local/bin/pie

# pcov 1.0.12 does not compile on PHP 8.6.
RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS \
    && { [ "$(php -r 'echo PHP_VERSION_ID < 80600;')" != 1 ] || pie install pecl/pcov; } \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_CACHE_DIR=/app/.cache/composer

FROM base AS application

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-autoloader --no-interaction --no-progress

COPY . .
# Without the file Symfony would look for an .env. Another APP_ENV than this one does not start.
# Every command needs a database to be named, and this one connects to none.
RUN echo "<?php return ['APP_ENV' => 'prod'];" > .env.local.php \
    && composer dump-autoload --no-dev --classmap-authoritative \
    && DATABASE_URL=sqlite:///:memory: bin/console cache:clear \
    && chmod -R go-w .

FROM base AS production

COPY --from=application /app /app

# A volume for the files of the store that is mounted here belongs to the user below.
RUN install -d -o 10001 -g 10001 /files

USER 10001:10001
EXPOSE 8000
CMD ["rr", "serve"]
