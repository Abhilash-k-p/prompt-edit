#!/bin/sh
set -e

# Runs on every container start, after the host has injected env vars.
# Migrate the database, then cache config/routes/views for production performance.
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Hand off to FrankenPHP (binds to $PORT via the Caddyfile).
exec frankenphp run --config /etc/frankenphp/Caddyfile
