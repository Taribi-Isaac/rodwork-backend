#!/bin/bash
# Production deploy steps run on Lightsail as the `deploy` user (via GitHub Actions SSH).
# Invoked from .github/workflows/backend-deploy.yml after git pull + composer install.
set -euo pipefail

cd /var/www/backend

php artisan migrate --force

# Idempotent permission catalogue (e.g. settings.manage) + Super Admin grants
php artisan db:seed --class=PermissionSeeder --force

# Clear then rebuild caches so newly published config (e.g. cors.php) takes effect.
php artisan config:clear
php artisan config:cache
php artisan route:clear
php artisan route:cache
php artisan view:clear
php artisan view:cache || true

php artisan optimize

php artisan queue:restart || true

# Limited sudo — see DEPLOY_USER_SETUP.md (php8.4-fpm only)
sudo systemctl reload php8.4-fpm
