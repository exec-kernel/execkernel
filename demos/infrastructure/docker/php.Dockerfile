# syntax=docker/dockerfile:1
FROM composer:2@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac AS composer-bin
FROM php:8.3-fpm-bookworm@sha256:ad13a726ec26a35fef5a1a0e0002ebf37dae4f2a9c51f9744ebc046581e1f7c3 AS deps
RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
ARG SHOWCASE_CORE_VERSION
COPY .artifacts/execkernel-${SHOWCASE_CORE_VERSION}.zip /dist/
ARG SHOWCASE_CORE_SHA256
RUN test "${#SHOWCASE_CORE_SHA256}" -eq 64 && echo "${SHOWCASE_CORE_SHA256}  /dist/execkernel-${SHOWCASE_CORE_VERSION}.zip" | sha256sum -c -
COPY shared/server/php/ /shared/
WORKDIR /build/returns-center
COPY returns-center/backend/composer.json returns-center/backend/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache,sharing=locked COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader
RUN cp -a /shared ./shared && vendor/bin/phpunit shared/tests && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader && composer check-platform-reqs --no-dev
WORKDIR /build/product-configurator
COPY product-configurator/backend/composer.json product-configurator/backend/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache,sharing=locked COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader
RUN cp -a /shared ./shared && vendor/bin/phpunit shared/tests && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader && composer check-platform-reqs --no-dev
WORKDIR /build/graph-basics
COPY graph-basics/backend/composer.json graph-basics/backend/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache,sharing=locked COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader && composer check-platform-reqs --no-dev
WORKDIR /build/labels-metadata
COPY labels-metadata/backend/composer.json labels-metadata/backend/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache,sharing=locked COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader && composer check-platform-reqs --no-dev
WORKDIR /build/terminal-outputs
COPY terminal-outputs/backend/composer.json terminal-outputs/backend/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache,sharing=locked COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader && composer check-platform-reqs --no-dev
WORKDIR /build/context-conditions
COPY context-conditions/backend/composer.json context-conditions/backend/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache,sharing=locked COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader && composer check-platform-reqs --no-dev
WORKDIR /build/custom-rules
COPY custom-rules/backend/composer.json custom-rules/backend/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache,sharing=locked COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader && composer check-platform-reqs --no-dev
WORKDIR /build/chart-lab
COPY chart-lab/backend/composer.json chart-lab/backend/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache,sharing=locked COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader && composer check-platform-reqs --no-dev
WORKDIR /build/webhook-lab
COPY webhook-lab/backend/composer.json webhook-lab/backend/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache,sharing=locked COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader && composer check-platform-reqs --no-dev
WORKDIR /build/qr-pass
COPY qr-pass/backend/composer.json qr-pass/backend/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache,sharing=locked COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-plugins --no-scripts --optimize-autoloader && composer check-platform-reqs --no-dev
FROM php:8.3-fpm-bookworm@sha256:ad13a726ec26a35fef5a1a0e0002ebf37dae4f2a9c51f9744ebc046581e1f7c3
WORKDIR /app
RUN mkdir -p /var/lib/showcase/returns-center /var/lib/showcase/product-configurator /var/lib/showcase/graph-basics /var/lib/showcase/labels-metadata /var/lib/showcase/terminal-outputs /var/lib/showcase/context-conditions /var/lib/showcase/custom-rules /var/lib/showcase/chart-lab /var/lib/showcase/webhook-lab /var/lib/showcase/qr-pass && chown -R www-data:www-data /var/lib/showcase && chmod 0700 /var/lib/showcase /var/lib/showcase/*
COPY --from=deps /build/returns-center/vendor /app/returns-center/vendor
COPY returns-center/backend/public/ /app/returns-center/public/
COPY returns-center/backend/src/ /app/returns-center/src/
COPY returns-center/graphs/ /app/returns-center/graphs/
COPY returns-center/fixtures/ /app/returns-center/fixtures/
COPY shared/server/php/VisitorStore.php shared/server/php/bootstrap.php shared/server/php/InspectionPreview.php /app/returns-center/shared/
COPY --from=deps /build/product-configurator/vendor /app/product-configurator/vendor
COPY product-configurator/backend/public/ /app/product-configurator/public/
COPY product-configurator/backend/src/ /app/product-configurator/src/
COPY product-configurator/graphs/ /app/product-configurator/graphs/
COPY product-configurator/fixtures/ /app/product-configurator/fixtures/
COPY shared/server/php/VisitorStore.php shared/server/php/bootstrap.php shared/server/php/InspectionPreview.php /app/product-configurator/shared/
COPY --from=deps /build/graph-basics/vendor /app/graph-basics/vendor
COPY graph-basics/backend/public/ /app/graph-basics/public/
COPY graph-basics/backend/src/ /app/graph-basics/src/
COPY graph-basics/graphs/ /app/graph-basics/graphs/
COPY shared/server/php/VisitorStore.php /app/graph-basics/shared/
COPY --from=deps /build/labels-metadata/vendor /app/labels-metadata/vendor
COPY labels-metadata/backend/public/ /app/labels-metadata/public/
COPY labels-metadata/backend/src/ /app/labels-metadata/src/
COPY labels-metadata/graphs/ /app/labels-metadata/graphs/
COPY shared/server/php/VisitorStore.php /app/labels-metadata/shared/
COPY --from=deps /build/terminal-outputs/vendor /app/terminal-outputs/vendor
COPY terminal-outputs/backend/public/ /app/terminal-outputs/public/
COPY terminal-outputs/backend/src/ /app/terminal-outputs/src/
COPY terminal-outputs/graphs/ /app/terminal-outputs/graphs/
COPY shared/server/php/VisitorStore.php /app/terminal-outputs/shared/
COPY --from=deps /build/context-conditions/vendor /app/context-conditions/vendor
COPY context-conditions/backend/public/ /app/context-conditions/public/
COPY context-conditions/backend/src/ /app/context-conditions/src/
COPY context-conditions/graphs/ /app/context-conditions/graphs/
COPY shared/server/php/VisitorStore.php /app/context-conditions/shared/
COPY --from=deps /build/custom-rules/vendor /app/custom-rules/vendor
COPY custom-rules/backend/public/ /app/custom-rules/public/
COPY custom-rules/backend/src/ /app/custom-rules/src/
COPY custom-rules/graphs/ /app/custom-rules/graphs/
COPY shared/server/php/VisitorStore.php /app/custom-rules/shared/
COPY --from=deps /build/chart-lab/vendor /app/chart-lab/vendor
COPY chart-lab/backend/public/ /app/chart-lab/public/
COPY chart-lab/backend/src/ /app/chart-lab/src/
COPY chart-lab/graphs/ /app/chart-lab/graphs/
COPY shared/server/php/VisitorStore.php /app/chart-lab/shared/
COPY --from=deps /build/webhook-lab/vendor /app/webhook-lab/vendor
COPY webhook-lab/backend/public/ /app/webhook-lab/public/
COPY webhook-lab/backend/src/ /app/webhook-lab/src/
COPY webhook-lab/graphs/ /app/webhook-lab/graphs/
COPY shared/server/php/VisitorStore.php /app/webhook-lab/shared/
COPY --from=deps /build/qr-pass/vendor /app/qr-pass/vendor
COPY qr-pass/backend/public/ /app/qr-pass/public/
COPY qr-pass/backend/src/ /app/qr-pass/src/
COPY qr-pass/graphs/ /app/qr-pass/graphs/
COPY shared/server/php/VisitorStore.php /app/qr-pass/shared/
COPY infrastructure/smoke/graphs/smoke.json /app/preparation/smoke.json
COPY infrastructure/docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-showcase.conf
COPY infrastructure/docker/php.ini /usr/local/etc/php/conf.d/zz-showcase.ini
USER www-data
EXPOSE 9000
# Keep PCRE interpretation enabled; avoid cold JIT compilation cost in this FPM only.
# Rule validation and the real 2ms budget remain active.
CMD ["php-fpm","-F","-d","pcre.jit=0"]
