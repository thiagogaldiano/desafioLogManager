FROM composer:2 AS composer

FROM php:8.3-cli-bookworm AS base
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && docker-php-ext-install pdo_mysql sockets pcntl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer/cache

FROM base AS app-runtime
RUN pecl install redis-6.3.0 </dev/null \
    && docker-php-ext-enable redis \
    && rm -rf /tmp/pear

FROM app-runtime AS app
ARG SERVICE
WORKDIR /app
COPY services/${SERVICE}/composer.json services/${SERVICE}/composer.lock ./
RUN --mount=type=cache,target=/tmp/composer/cache composer install --no-interaction --prefer-dist --no-progress --no-autoloader
COPY services/${SERVICE}/ .
RUN touch .env && composer dump-autoload --no-interaction
COPY fixtures/ /fixtures/
COPY contracts/ /contracts/

FROM base AS gateway
WORKDIR /simulator
COPY docker/gateway/ .
CMD ["php", "-S", "0.0.0.0:8080", "router.php"]

FROM node:22-alpine AS dashboard-build
WORKDIR /frontend
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN npm run build

FROM app AS order-ui
COPY --from=dashboard-build /frontend/dist/ /app/public/dashboard/
