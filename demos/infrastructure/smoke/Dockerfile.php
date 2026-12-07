# syntax=docker/dockerfile:1
FROM composer:2@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac AS composer-bin
FROM php:8.3-fpm-bookworm@sha256:ad13a726ec26a35fef5a1a0e0002ebf37dae4f2a9c51f9744ebc046581e1f7c3 AS deps
RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY infrastructure/smoke/composer.json infrastructure/smoke/composer.lock ./
ARG SHOWCASE_CORE_VERSION
COPY .artifacts/execkernel-${SHOWCASE_CORE_VERSION}.zip /dist/
ARG SHOWCASE_CORE_SHA256
RUN test "${#SHOWCASE_CORE_SHA256}" -eq 64 && echo "${SHOWCASE_CORE_SHA256}  /dist/execkernel-${SHOWCASE_CORE_VERSION}.zip" | sha256sum -c - &&\
    COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-plugins --no-scripts --prefer-dist --optimize-autoloader && \
    composer check-platform-reqs --no-dev
FROM php:8.3-fpm-bookworm@sha256:ad13a726ec26a35fef5a1a0e0002ebf37dae4f2a9c51f9744ebc046581e1f7c3
WORKDIR /app
COPY --from=deps /app/vendor ./vendor
COPY infrastructure/smoke/local.php ./
COPY infrastructure/smoke/graphs ./graphs
USER www-data
CMD ["php", "/app/local.php"]
