#!/usr/bin/env bash
# Deploy the current checkout in place. Run from the application root as the app user:
#   git pull --ff-only && ./deploy/deploy.sh
# Migrations run with --force and are not reversible in bulk: take a database backup first.
set -euo pipefail

cd "$(dirname "$0")/.."

composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
# The dashboard theme (resources/css/filament/dashboard) is compiled into public/build.
npm ci --no-fund --no-audit
npm run build
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan filament:optimize
php artisan queue:restart

echo "Deployed. Check: php artisan billing:health"
