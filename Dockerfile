# syntax=docker/dockerfile:1

# ----------------------------------------------------------------------------
# Stage 1 — build: PHP + Composer + Node, compile deps and frontend assets.
# ----------------------------------------------------------------------------
FROM php:8.4-cli-bookworm AS build

# PHP extensions the app needs at build time (package discovery, wayfinder, vite).
COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql bcmath intl zip

# Composer + Node 24 (frontend build uses Node; shell default here is irrelevant).
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip ca-certificates curl \
    && curl -fsSL https://deb.nodesource.com/setup_24.x | bash - \
    && apt-get install -y --no-install-recommends nodejs \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

# Install PHP deps first (cached). --no-scripts avoids booting the app before code is present;
# the autoloader is still generated so `artisan` can run after the source is copied in.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --prefer-dist --no-progress

# Install JS deps (cached on lockfile).
COPY package.json package-lock.json ./
RUN npm ci

# Bring in the full source, then finalize.
COPY . .

# A throwaway APP_KEY so artisan can boot during the build (wayfinder + package discovery).
# This .env is deleted before the runtime stage — production env comes from the host.
RUN cp .env.example .env \
    && rm -f bootstrap/cache/*.php \
    && php artisan key:generate --force \
    && composer dump-autoload --optimize --classmap-authoritative --no-dev \
    && npm run build \
    && rm -f .env

# ----------------------------------------------------------------------------
# Stage 2 — runtime: FrankenPHP serving the compiled app. Small, no Node/build tools.
# ----------------------------------------------------------------------------
FROM dunglas/frankenphp:php8.4 AS runtime

RUN install-php-extensions pdo_pgsql bcmath intl zip opcache

# FrankenPHP ships with the cap_net_bind_service file capability. Platforms that run containers
# with `no-new-privileges` (e.g. Render) refuse to exec a binary carrying capabilities → EPERM
# ("Operation not permitted"). We bind to an unprivileged $PORT, so strip the capability.
RUN setcap -r /usr/local/bin/frankenphp 2>/dev/null \
    || { cp /usr/local/bin/frankenphp /tmp/frankenphp \
         && mv -f /tmp/frankenphp /usr/local/bin/frankenphp \
         && chmod +x /usr/local/bin/frankenphp; }

WORKDIR /app

# Copy the built application (vendor + public/build included), drop build-only artifacts.
COPY --from=build /app /app
RUN rm -rf /app/node_modules /app/.env /app/tests \
    && chown -R www-data:www-data /app/storage /app/bootstrap/cache

COPY docker/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint

ENV APP_ENV=production \
    APP_DEBUG=false

# Render provides $PORT; the entrypoint runs migrations + caches config, then serves.
ENTRYPOINT ["entrypoint"]
