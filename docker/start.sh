#!/bin/sh
# Starts AutoBattery inside Docker: waits for the database servers, creates the five databases if needed,
# sets up the tables, then serves the app. Run by the "app" service in compose.yaml.
set -e
cd /app
[ -f vendor/autoload.php ] || composer install --no-interaction --prefer-dist
[ -f .env ] || cp .env.example .env
grep -q '^APP_KEY=base64' .env || php artisan key:generate --force
php docker/prepare-databases.php
php artisan autobattery:install --no-interaction
php artisan filament:assets >/dev/null 2>&1 || true
exec php artisan serve --host=0.0.0.0 --port=8000 --no-reload
